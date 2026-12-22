<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationInput;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationItem;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Labels an image with your labels or the model's, ranked best first.
 */
#[AiApiExplorer(
  id: 'image_classification_generator',
  title: new TranslatableMarkup('Image Classification Explorer'),
  description: new TranslatableMarkup("Label an image with your own categories or the model's, and see how sure the model is about each one."),
  operation_types: ['image_classification'],
)]
final class ImageClassificationGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'image-classification-results';

  /**
   * The score below which labels start hidden.
   */
  private const MIN_SCORE = 0.05;

  /**
   * The highest cut-off the slider offers.
   */
  private const MAX_MIN_SCORE = 0.5;

  /**
   * The MIME type guesser, for the stored name of a deleted file.
   */
  protected ?MimeTypeGuesserInterface $mimeTypeGuesser = NULL;

  /**
   * The entity type manager.
   */
  protected ?EntityTypeManagerInterface $entityTypeManager = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    // Storages are loaded when used: routes are built without the file module.
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->mimeTypeGuesser = $container->get('file.mime_type.guesser');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $source = $this->getSourceFromRequest();
    if ($source && !str_starts_with((string) $source['file']->getMimeType(), 'image/')) {
      $source = NULL;
    }
    $mode = ($defaults['mode'] ?? 'mine') === 'model' ? 'model' : 'mine';
    $labels = array_key_exists('labels', $defaults) ? (array) $defaults['labels'] : $this->defaultLabels();

    $form['setup']['image_title'] = ExplorerUi::sectionTitle($this->t('Image'));
    $form['setup']['image'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Image'),
      '#title_display' => 'invisible',
      '#media_type' => 'image',
      '#operation_type' => 'image_classification',
      '#default_value' => $defaults['image'] ?? ($source ? (int) $source['file']->id() : NULL),
      '#required' => TRUE,
    ];
    $form['setup']['image_source'] = [
      '#type' => 'value',
      '#value' => $source ? ['run' => $source['run']->id(), 'fid' => (int) $source['file']->id()] : NULL,
    ];

    $form['setup']['labels_head'] = ExplorerUi::sectionTitle($this->t('Labels'), [
      'count' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $mode === 'model' ? $this->t('Model') : (string) count($labels),
        '#attributes' => [
          'class' => ['aie-count'],
          'data-aie-image-classification-count' => '',
          'data-aie-model-text' => (string) $this->t('Model'),
        ],
      ],
    ]);
    $form['setup']['label_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Which labels to use'),
      '#title_display' => 'invisible',
      '#options' => [
        'model' => $this->t("Model's labels"),
        'mine' => $this->t('My labels'),
      ],
      '#default_value' => $mode,
      '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
    ];
    $form['setup']['labels'] = ExplorerUi::labelChips($this->t('Labels'), $labels, [
      '#title_display' => 'invisible',
      '#description' => $this->t("Not every model takes labels. Models that don't use their own and the result says so."),
      '#element_validate' => [[self::class, 'validateLabels']],
      '#attributes' => ['data-aie-image-classification-labels' => ''],
      '#states' => [
        'visible' => [':input[name="label_mode"]' => ['value' => 'mine']],
      ],
    ]);
    // A container, not an html_tag: that renders before #states is added.
    $form['setup']['model_labels_hint'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-image-classification__hint']],
      'text' => ['#markup' => $this->t('The model picks from its own label set and returns its best matches.')],
      '#states' => [
        'visible' => [':input[name="label_mode"]' => ['value' => 'model']],
      ],
    ];

    $form['setup']['model_title'] = ExplorerUi::sectionTitle($this->t('Model'));
    $form['setup']['provider'] = $this->providerElement('image_classification', $defaults['provider'] ?? $this->queryProvider());
    $form['setup']['min_score'] = [
      '#type' => 'range',
      '#title' => $this->t('Hide scores below'),
      '#min' => 0,
      '#max' => self::MAX_MIN_SCORE,
      '#step' => 0.01,
      '#default_value' => min(self::MAX_MIN_SCORE, max(0.0, (float) ($defaults['min_score'] ?? self::MIN_SCORE))),
      '#description' => $this->t('Only changes what you see here. Every score stays in the response.'),
      '#attributes' => ['data-aie-image-classification-min' => ''],
    ];

    $form['setup']['actions']['run'] = $this->runButton($this->t('Classify image'), self::RESULTS, $this->t('Classifying'));
    $form['setup']['actions']['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('One image per request.'),
      '#attributes' => ['class' => ['aie-image-classification__foot']],
    ];
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.image_classification';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Scores show up here, best label first.'));
    return $form;
  }

  /**
   * Requires labels when the run uses your labels.
   *
   * @param array $element
   *   The labels element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateLabels(array &$element, FormStateInterface $form_state): void {
    if ($form_state->getValue('label_mode') !== 'model' && !self::parseLabels((string) $element['#value'])) {
      $form_state->setError($element, new TranslatableMarkup("Add at least one label, or use the model's labels."));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    // The file element checked that the user may use this file.
    $fid = (int) ($form_state->getValue(['image', 'fid']) ?? 0);
    $file = $fid ? $this->entityTypeManager?->getStorage('file')->load($fid) : NULL;
    $file = $file instanceof FileInterface ? $file : NULL;
    $mode = $form_state->getValue('label_mode') === 'model' ? 'model' : 'mine';
    // Typed labels are kept in model mode too, so editing the run restores
    // them; only "My labels" sends them.
    $labels = self::parseLabels((string) $form_state->getValue('labels'));
    $send = $mode === 'mine' ? $labels : [];
    $provider_value = (array) $form_state->getValue('provider');
    $source = $form_state->getValue('image_source');

    $values = [
      'label' => $file ? $file->getFilename() : '',
      'input' => [
        'image' => $file ? (int) $file->id() : NULL,
        'filename' => $file ? $file->getFilename() : '',
        'mime' => $file ? (string) $file->getMimeType() : '',
        'mode' => $mode,
        'labels' => $labels,
        'min_score' => round((float) $form_state->getValue('min_score'), 2),
        'provider' => $provider_value,
      ],
      'files' => $file ? [$file] : [],
    ];
    if ($file && is_array($source) && (int) $source['fid'] === (int) $file->id()) {
      $values['source'] = $source['run'];
    }
    $this->executeRun($form_state, $values, function (ExplorerRunInterface $run) use ($file, $mode, $send, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'image_classification');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      if (!$file) {
        // The run card shows these messages to the user, so they are
        // translated.
        $message = (string) $this->t('Pick an image to classify.');
        throw new \RuntimeException($message);
      }
      $image = ExplorerFile::toOperationFile($file);
      if (!$image instanceof ImageFile) {
        $message = (string) $this->t('The file is not an image.');
        throw new \RuntimeException($message);
      }
      if ($image->getBinary() === '') {
        $message = (string) $this->t('The image file is empty or missing.');
        throw new \RuntimeException($message);
      }
      $size = getimagesizefromstring($image->getBinary()) ?: [NULL, NULL];

      $output = $provider->imageClassification(new ImageClassificationInput($image, $send), $model_id, ['ai_api_explorer']);
      $items = [];
      foreach ($output->getNormalized() as $item) {
        if ($item instanceof ImageClassificationItem) {
          $items[] = [
            'label' => $item->getLabel(),
            'score' => $item->getConfidenceScore(),
          ];
        }
      }
      if (!$items) {
        $message = (string) ($mode === 'model'
          ? $this->t('The provider returned no labels. This model may need labels: switch to My labels.')
          : $this->t('The provider returned no labels.'));
        throw new \RuntimeException($message);
      }
      // Best first; labels without a score go last, in the provider's order.
      usort($items, fn (array $a, array $b) => ($b['score'] ?? -INF) <=> ($a['score'] ?? -INF));
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'items' => $items,
          'width' => $size[0],
          'height' => $size[1],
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
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $input = $run->getInput();
    if (($input['mode'] ?? 'mine') === 'model') {
      return $this->t('Model labels');
    }
    return $this->formatPlural(count((array) ($input['labels'] ?? [])), 'Your label', 'Your @count labels');
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = parent::runMeta($run);
    if ($size = $this->imageSize($run)) {
      // After the model, before the duration.
      $position = $this->modelLabel($run->getProvider(), $run->getModel()) !== '' ? 1 : 0;
      array_splice($meta, $position, 0, [$size]);
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    $actions = parent::runActions($run);
    $items = $run->getOutput()['items'] ?? [];
    if ($items && $run->getStatus() !== ExplorerRunStatus::Error) {
      $json = json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
      $actions = ['copy' => ExplorerUi::copyButton($this->t('Copy the scores as JSON'), NULL, (string) $json)] + $actions;
    }
    return $actions;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $output = $run->getOutput();
    $items = array_values($output['items'] ?? []);
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-image-classification__run']],
    ];

    $file = $this->runImage($run);
    if ($file) {
      $size = $this->imageSize($run);
      $build['image'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-image-classification__image']],
        'image' => ExplorerUi::image($this->runManager()->fileUrl($file), $file->getFilename(), [
          'width' => $output['width'] ?? NULL,
          'height' => $output['height'] ?? NULL,
          'filename' => $file->getFilename(),
          'uri' => $file->getFileUri(),
          'title' => $file->getFilename(),
          'details' => array_filter([
            (string) $this->t('Size') => $size,
            (string) $this->t('Type') => (string) $file->getMimeType(),
          ]),
        ]),
      ];
    }

    $bars = [];
    $scores = [];
    $returned = [];
    foreach ($items as $index => $item) {
      $score = isset($item['score']) ? (float) $item['score'] : NULL;
      $bars[] = [
        'label' => (string) $item['label'],
        'value' => $score ?? 0.0,
        'display' => $score === NULL ? (string) $this->t('no score') : $this->formatScore($score),
        'top' => $index === 0,
      ];
      $scores[] = $score;
      $returned[] = mb_strtolower((string) $item['label']);
    }

    // Some models take no labels and answer with their own; others leave
    // some of yours out.
    $foot = [];
    $asked = ($input['mode'] ?? 'mine') === 'mine' ? (array) ($input['labels'] ?? []) : [];
    $missing = array_values(array_filter($asked, fn ($label) => !in_array(mb_strtolower((string) $label), $returned, TRUE)));
    if ($asked && count($missing) === count($asked)) {
      $foot['own'] = ['#markup' => $this->t('The model used its own labels instead of yours.')];
    }
    elseif ($missing) {
      $foot['missing'] = ['#markup' => $this->t('Not scored: @labels', ['@labels' => implode(', ', $missing)])];
    }

    $top = $items[0] ?? NULL;
    $top_score = isset($top['score']) ? (float) $top['score'] : NULL;
    $build['result'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-image-classification__result']],
      'verdict' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-image-classification__verdict']],
        '#access' => $top !== NULL,
        'label' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          // Model text: html_tag only filters its value, it does not escape.
          '#value' => Html::escape((string) ($top['label'] ?? '')),
          '#attributes' => ['class' => ['aie-image-classification__top']],
        ],
        'score' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $top_score === NULL ? $this->t('most likely') : $this->t('@score · most likely', ['@score' => $this->formatScore($top_score)]),
          '#attributes' => ['class' => ['aie-image-classification__likely']],
        ],
      ],
      'scores' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['aie-image-classification__scores'],
          'role' => 'group',
          'aria-label' => (string) $this->t('Score per label'),
          // The script hides bars below the cut-off; the bars are in the
          // same order as these scores.
          'data-aie-image-classification-scores' => Json::encode($scores),
        ],
        'bars' => ExplorerUi::bars($bars, $foot),
        'hidden' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => '',
          '#attributes' => [
            'class' => ['aie-image-classification__hidden'],
            'data-aie-image-classification-hidden' => '',
            'hidden' => 'hidden',
          ],
        ],
      ],
    ];
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $file = $this->runImage($run);
    $filename = $file ? $file->getFilename() : (string) ($input['filename'] ?? '');
    $mime = $this->imageMimeType($file, $filename, (string) ($input['mime'] ?? ''));
    $labels = ($input['mode'] ?? 'mine') === 'mine' ? array_values((array) ($input['labels'] ?? [])) : [];
    $min_score = (float) ($input['min_score'] ?? 0);

    $code = (new CodeExample())
      ->use(ImageClassificationInput::class)
      ->provider($run->getProvider(), $this->runProviderConfiguration($run))
      ->file(ImageFile::class, $filename !== '' ? $filename : 'image', $mime, 'image');
    if ($labels) {
      $code->line('$input = new ImageClassificationInput($image, @0);', $labels);
    }
    else {
      $code->comment('Without labels the model uses its own label set.')
        ->line('$input = new ImageClassificationInput($image);');
    }
    $code->line('$output = $provider->imageClassification($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Items come in the order of the provider, not sorted by score.')
      ->line('$tags = [];')
      ->line('foreach ($output->getNormalized() as $item) {');
    if ($min_score > 0) {
      $code->line('  if ($item->getConfidenceScore() >= @0) {', $min_score)
        ->line('    $tags[] = $item->getLabel();')
        ->line('  }');
    }
    else {
      $code->line('  $tags[] = $item->getLabel();');
    }
    return $code->line('}')->render();
  }

  /**
   * Returns the image a run classified, if it still exists.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return \Drupal\file\FileInterface|null
   *   The image file, or NULL.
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
   * Returns the MIME type of the image of a run, for the code example.
   *
   * The image data decides, as a file name can name another format. A
   * deleted file falls back to the type stored with the run, then to its
   * file name.
   *
   * @param \Drupal\file\FileInterface|null $file
   *   The image file, or NULL when it was deleted.
   * @param string $filename
   *   The file name.
   * @param string $stored
   *   The MIME type stored with the run.
   *
   * @return string
   *   The MIME type.
   */
  protected function imageMimeType(?FileInterface $file, string $filename, string $stored): string {
    if ($file) {
      $info = @getimagesize($file->getFileUri());
      return is_array($info) && !empty($info['mime']) ? (string) $info['mime'] : (string) $file->getMimeType();
    }
    if ($stored !== '') {
      return $stored;
    }
    return $this->mimeTypeGuesser?->guessMimeType($filename) ?? 'application/octet-stream';
  }

  /**
   * Returns the size of the image of a run, such as "1024 × 768".
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return string
   *   The size, or an empty string when it is not known.
   */
  protected function imageSize(ExplorerRunInterface $run): string {
    $output = $run->getOutput();
    $width = (int) ($output['width'] ?? 0);
    $height = (int) ($output['height'] ?? 0);
    return $width && $height ? sprintf('%d × %d', $width, $height) : '';
  }

  /**
   * Formats a score for people: two decimals.
   *
   * @param float $score
   *   The score, usually between 0 and 1.
   *
   * @return string
   *   For example "0.91".
   */
  protected function formatScore(float $score): string {
    return number_format($score, 2);
  }

  /**
   * Returns the provider and model of a link such as ?provider_id=x&model_id=y.
   *
   * @return array|null
   *   A value of the provider element, or NULL.
   */
  protected function queryProvider(): ?array {
    $query = $this->getRequest()->query;
    $provider_id = (string) $query->get('provider_id', '');
    $model_id = (string) $query->get('model_id', '');
    if ($provider_id === '' || $model_id === '') {
      return NULL;
    }
    return [
      'provider' => $provider_id,
      'model' => $model_id,
      'config' => [],
      'use_default' => FALSE,
    ];
  }

  /**
   * Splits the labels value into labels, one per line.
   *
   * @param string $value
   *   The value of the labels textarea.
   *
   * @return string[]
   *   Trimmed labels, without empty lines and repeats.
   */
  protected static function parseLabels(string $value): array {
    $labels = [];
    foreach (preg_split('/\R/u', $value) ?: [] as $line) {
      $label = trim($line);
      if ($label !== '' && !isset($labels[mb_strtolower($label)])) {
        $labels[mb_strtolower($label)] = $label;
      }
    }
    return array_values($labels);
  }

  /**
   * Returns the labels the form starts with.
   *
   * @return string[]
   *   The labels.
   */
  protected function defaultLabels(): array {
    $context = ['context' => 'Image classification label'];
    return [
      (string) $this->t('Illustration', [], $context),
      (string) $this->t('Landscape photo', [], $context),
      (string) $this->t('Product photo', [], $context),
      (string) $this->t('Portrait', [], $context),
    ];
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
    return ['image' => 'image'];
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    return self::importPlainValues($input, ['filename', 'mime', 'provider']);
  }

}
