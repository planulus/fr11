<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionInput;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionItem;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;

/**
 * Finds objects in an image and draws their boxes on it.
 */
#[AiApiExplorer(
  id: 'object_detection_generator',
  title: new TranslatableMarkup('Object Detection Explorer'),
  description: new TranslatableMarkup('Find objects in an image, see where they are and how sure the model is.'),
  operation_types: ['object_detection'],
)]
final class ObjectDetectionGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'object-detection-results';

  /**
   * The minimum confidence the boxes start with.
   */
  private const MIN_SCORE = 0.5;

  /**
   * Keys providers use for the corners of a box: left, top, right, bottom.
   */
  private const CORNER_KEYS = [
    ['xmin', 'ymin', 'xmax', 'ymax'],
    ['x_min', 'y_min', 'x_max', 'y_max'],
    ['x1', 'y1', 'x2', 'y2'],
    ['left', 'top', 'right', 'bottom'],
  ];

  /**
   * Keys providers use for a corner and the size: left, top, width, height.
   */
  private const SIZE_KEYS = [
    ['x', 'y', 'width', 'height'],
    ['x', 'y', 'w', 'h'],
    ['left', 'top', 'width', 'height'],
  ];

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $source = $this->getSourceFromRequest();

    $form['setup']['image'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Image'),
      '#media_type' => 'image',
      '#operation_type' => 'object_detection',
      '#default_value' => $defaults['fid'] ?? ($source ? $source['file']->id() : NULL),
      '#description' => $this->t('Boxes come back in pixels of this image.'),
      '#required' => TRUE,
    ];
    $form['setup']['source_run'] = [
      '#type' => 'value',
      '#value' => $source && !$defaults ? $source['run']->id() : NULL,
    ];
    $form['setup']['provider'] = $this->providerElement('object_detection', $defaults['provider'] ?? NULL);
    $min_score = (float) ($defaults['min_score'] ?? self::MIN_SCORE);
    $form['setup']['min_score'] = [
      '#type' => 'range',
      '#title' => $this->t('Minimum confidence'),
      '#min' => 0,
      '#max' => 0.95,
      '#step' => 0.05,
      '#default_value' => $min_score,
      '#description' => $this->t('Boxes under this score start hidden. They stay in the response.'),
      '#field_suffix' => Markup::create('<output class="aie-object-detection__min-value" data-aie-od-min-value>' . number_format($min_score, 2) . '</output>'),
      '#attributes' => ['data-aie-od-min' => ''],
      '#wrapper_attributes' => ['class' => ['aie-object-detection__min']],
    ];
    $form['setup']['actions']['run'] = $this->runButton($this->t('Detect objects'), self::RESULTS, $this->t('Detecting objects'));
    $form['setup']['actions']['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('One image per request.'),
      '#attributes' => ['class' => ['aie-object-detection__hint']],
    ];
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.object_detection';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Pick an image and run it. The boxes show up here on the image.'));
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    $image = (array) $form_state->getValue('image');
    $file = File::load((int) ($image['fid'] ?? 0));
    if (!$file instanceof FileInterface) {
      return;
    }
    $min_score = max(0.0, min(1.0, (float) $form_state->getValue('min_score')));
    $provider_value = (array) $form_state->getValue('provider');

    $this->executeRun($form_state, [
      'label' => $file->getFilename(),
      'input' => [
        'fid' => (int) $file->id(),
        'min_score' => $min_score,
        'provider' => $provider_value,
      ],
      'source' => $form_state->getValue('source_run'),
      'files' => [$file],
    ], function (ExplorerRunInterface $run) use ($file, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'object_detection');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $image = ExplorerFile::toOperationFile($file);
      if (!$image instanceof ImageFile) {
        // The run card shows this message to the user, so it is translated.
        $message = (string) $this->t('Pick an image file.');
        throw new \RuntimeException($message);
      }
      // The boxes are measured in pixels of the image, so the overlay needs
      // its size to place them.
      $size = @getimagesizefromstring($image->getBinary());
      $width = $size ? (int) $size[0] : 0;
      $height = $size ? (int) $size[1] : 0;

      $output = $provider->objectDetection(new ObjectDetectionInput($image), $model_id, ['ai_api_explorer']);
      $objects = [];
      foreach ($output->getNormalized() as $item) {
        if ($item instanceof ObjectDetectionItem) {
          $objects[] = $this->normalizeObject($item, $width, $height);
        }
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'width' => $width,
          'height' => $height,
          'objects' => $objects,
        ],
      ];
    });
  }

  /**
   * {@inheritdoc}
   */
  public function getResponse(array &$form, FormStateInterface $form_state): array {
    return $this->resultsResponse($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunResults(array $results, FormStateInterface $form_state, string|TranslatableMarkup|null $empty_text = NULL): array {
    $results = parent::buildRunResults($results, $form_state, $empty_text);
    if (!empty($results['head']['actions'])) {
      // One switch for every run, so runs are easy to compare in one view.
      $results['head']['actions'] = [
        'view' => ExplorerUi::viewSwitch('od-result', $this->t('Result view'), [
          'boxes' => $this->t('Boxes'),
          'table' => $this->t('Table'),
        ]),
      ] + $results['head']['actions'];
    }
    return $results;
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    if ($run->getStatus() === ExplorerRunStatus::Error) {
      return NULL;
    }
    return $this->formatPlural(count($run->getOutput()['objects'] ?? []), '1 object', '@count objects');
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = parent::runMeta($run);
    $output = $run->getOutput();
    if (!empty($output['width']) && !empty($output['height'])) {
      $meta[] = $output['width'] . ' × ' . $output['height'];
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    $objects = $run->getOutput()['objects'] ?? [];
    $actions = [];
    if ($objects && $run->getStatus() !== ExplorerRunStatus::Error) {
      $json = array_map(fn (array $object) => [
        'label' => $object['label'],
        'score' => $object['score'],
        'box' => $object['box'],
      ], $objects);
      $actions['copy'] = ExplorerUi::copyButton($this->t('Copy the boxes as JSON'), NULL, (string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    return $actions + parent::runActions($run);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $objects = $output['objects'] ?? [];
    $width = (int) ($output['width'] ?? 0);
    $height = (int) ($output['height'] ?? 0);
    $file = $this->runImage($run);
    $url = $file ? $this->runManager()->fileUrl($file) : NULL;
    $name = $file ? $file->getFilename() : (string) $run->label();

    if (!$objects) {
      return [
        'notice' => ExplorerUi::notice($this->t('No objects found'), $this->t('The model found nothing it knows in this image. Try another image or model.'), 'info'),
        'image' => $url ? ExplorerUi::image($url, $name, [
          'width' => $width ?: NULL,
          'height' => $height ?: NULL,
          'filename' => $name,
          'uri' => $file->getFileUri(),
        ]) : [],
      ];
    }

    $boxes = [];
    $labels = [];
    foreach ($objects as $object) {
      $labels[$object['label']] = $object['label'];
      if (isset($object['pixels'])) {
        $boxes[] = ['label' => $object['label'], 'score' => $object['score']] + $object['pixels'];
      }
    }
    $build['boxes'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-object-detection__pane']] + ExplorerUi::viewPane('od-result', 'boxes'),
    ];
    if ($url && $width && $height) {
      $alt = $this->formatPlural(count($boxes), '@name with 1 box: @labels', '@name with @count boxes: @labels', [
        '@name' => $name,
        '@labels' => implode(', ', $labels),
      ]);
      // The template escapes the alt text, so it gets the plain text.
      $alt = Html::decodeEntities((string) $alt);
      $build['boxes']['viewer'] = ExplorerUi::boxes($url, $width, $height, $boxes, $alt, (float) ($run->getInput()['min_score'] ?? self::MIN_SCORE));
    }
    else {
      $build['boxes']['missing'] = ExplorerUi::notice(
        $url ? $this->t('The size of this image is unknown') : $this->t('The image is no longer available'),
        $this->t('The boxes cannot be drawn. The table lists them.'),
        'info',
      );
    }
    $unknown = count($objects) - count($boxes);
    if ($unknown && $url && $width && $height) {
      $build['boxes']['unknown'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->formatPlural($unknown, '1 box is not drawn because its format is unknown. The table lists it.', '@count boxes are not drawn because their format is unknown. The table lists them.'),
        '#attributes' => ['class' => ['aie-object-detection__note']],
      ];
    }
    $build['table'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-object-detection__pane', 'aie-object-detection__table'],
        'hidden' => 'hidden',
      ] + ExplorerUi::viewPane('od-result', 'table'),
      'table' => $this->boxTable($objects),
    ];
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $file = $this->runImage($run);
    $filename = $file ? $file->getFilename() : ((string) $run->label() ?: 'image.png');
    $mime = $file ? (string) $file->getMimeType() : 'image/png';
    return (new CodeExample())
      ->use(ObjectDetectionInput::class)
      ->provider($run->getProvider(), $this->runProviderConfiguration($run))
      ->file(ImageFile::class, $filename, $mime, 'image')
      ->line('$output = $provider->objectDetection(new ObjectDetectionInput($image), @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->line('foreach ($output->getNormalized() as $object) {')
      ->line('  $label = $object->getLabel();')
      ->line('  $score = $object->getConfidenceScore();')
      ->line('  // Pixels of the image, such as xmin, ymin, xmax and ymax.')
      ->line('  $box = $object->getBox();')
      ->line('}')
      ->render();
  }

  /**
   * Turns a detected object into plain values for the run output.
   *
   * @param \Drupal\ai\OperationType\ObjectDetection\ObjectDetectionItem $item
   *   The object.
   * @param int $width
   *   The image width in pixels, or 0 when unknown.
   * @param int $height
   *   The image height in pixels, or 0 when unknown.
   *
   * @return array
   *   The label, the score, the box as the provider returned it and, when
   *   its format is known, the box in pixels (x, y, width and height).
   */
  protected function normalizeObject(ObjectDetectionItem $item, int $width, int $height): array {
    $box = array_filter($item->getBox(), fn ($value) => is_scalar($value) || $value === NULL);
    $object = [
      'label' => $item->getLabel(),
      'score' => $item->getConfidenceScore(),
      'box' => $box,
    ];
    if ($width && $height && ($pixels = $this->pixelBox($box, $width, $height))) {
      $object['pixels'] = $pixels;
    }
    return $object;
  }

  /**
   * Reads a box in the formats providers use and returns it in pixels.
   *
   * ObjectDetectionItem::getBox() documents xmin, ymin, xmax and ymax in
   * pixels. Not every provider follows it, so other corner keys, x, y, width
   * and height, and lists of four corners are read too. Boxes with every
   * value at most 1 are taken as fractions of the image.
   *
   * @param array $box
   *   The box as the provider returned it.
   * @param int $width
   *   The image width in pixels.
   * @param int $height
   *   The image height in pixels.
   *
   * @return array|null
   *   The x, y, width and height in pixels, or NULL for an unknown format.
   */
  protected function pixelBox(array $box, int $width, int $height): ?array {
    $keys = array_change_key_case(array_filter($box, 'is_numeric'));
    $read = function (array ...$names) use ($keys): ?array {
      foreach ($names as $set) {
        $values = array_map(fn (string $name) => $keys[$name] ?? NULL, $set);
        if (!in_array(NULL, $values, TRUE)) {
          return array_map('floatval', $values);
        }
      }
      return NULL;
    };
    $corners = $read(...self::CORNER_KEYS);
    if (!$corners && ($size = $read(...self::SIZE_KEYS))) {
      $corners = [$size[0], $size[1], $size[0] + $size[2], $size[1] + $size[3]];
    }
    if (!$corners && array_is_list($box) && count($box) === 4 && count($keys) === 4) {
      $corners = array_map('floatval', $box);
    }
    if (!$corners) {
      return NULL;
    }
    [$x1, $y1, $x2, $y2] = $corners;
    if (max($corners) <= 1) {
      [$x1, $x2] = [$x1 * $width, $x2 * $width];
      [$y1, $y2] = [$y1 * $height, $y2 * $height];
    }
    $x1 = max(0, min($width, $x1));
    $x2 = max(0, min($width, $x2));
    $y1 = max(0, min($height, $y1));
    $y2 = max(0, min($height, $y2));
    if ($x2 <= $x1 || $y2 <= $y1) {
      return NULL;
    }
    return [
      'x' => round($x1, 2),
      'y' => round($y1, 2),
      'width' => round($x2 - $x1, 2),
      'height' => round($y2 - $y1, 2),
    ];
  }

  /**
   * Builds the table of the boxes as the provider returned them.
   *
   * @param array $objects
   *   The objects of a run.
   *
   * @return array
   *   The table render array.
   */
  protected function boxTable(array $objects): array {
    // One column per box key when every box has the same named keys.
    $columns = NULL;
    foreach ($objects as $object) {
      $keys = array_keys($object['box']);
      $named = $keys && !array_is_list($object['box']) && count($keys) <= 6;
      $columns = $named && ($columns === NULL || $columns === $keys) ? $keys : FALSE;
      if ($columns === FALSE) {
        break;
      }
    }
    $header = [
      $this->t('Label'),
      ['data' => $this->t('Confidence'), 'class' => ['aie-object-detection__num']],
    ];
    foreach ($columns ?: [] as $column) {
      $header[] = ['data' => $column, 'class' => ['aie-object-detection__num']];
    }
    if (!$columns) {
      $header[] = $this->t('Box');
    }
    $rows = [];
    foreach ($objects as $object) {
      $row = [
        // The label is model text, which can be in any language.
        ['data' => (string) $object['label'], 'class' => ['aie-object-detection__label']],
        [
          'data' => $object['score'] === NULL ? '–' : number_format((float) $object['score'], 2),
          'class' => ['aie-object-detection__num'],
        ],
      ];
      if ($columns) {
        foreach ($columns as $column) {
          $row[] = [
            'data' => $this->formatValue($object['box'][$column] ?? NULL),
            'class' => ['aie-object-detection__num'],
          ];
        }
      }
      else {
        $row[] = (string) json_encode($object['box'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      }
      $rows[] = $row;
    }
    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#responsive' => FALSE,
      '#attributes' => ['class' => ['aie-object-detection__boxes-table']],
    ];
  }

  /**
   * Formats a box value for the table.
   */
  protected function formatValue(mixed $value): string {
    if (is_float($value)) {
      return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
    return $value === NULL ? '–' : (string) $value;
  }

  /**
   * Returns the image a run looked at.
   */
  protected function runImage(ExplorerRunInterface $run): ?FileInterface {
    foreach ($run->getFiles() as $file) {
      if (str_starts_with((string) $file->getMimeType(), 'image/')) {
        return $file;
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function supportsArchiveExport(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  protected function archiveFileKeys(): array {
    return ['fid' => 'image'];
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    return self::importPlainValues($input, ['provider']);
  }

}
