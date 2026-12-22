<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\AiProviderInterface;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;

/**
 * Turns one text into a vector, or compares several texts by meaning.
 */
#[AiApiExplorer(
  id: 'embeddings_generator',
  title: new TranslatableMarkup('Embeddings Explorer'),
  description: new TranslatableMarkup('Turn text into vectors and see how close texts are in meaning. Check search and similarity before you build on them.'),
  operation_types: ['embeddings'],
)]
final class EmbeddingsGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'embeddings-results';

  /**
   * The most texts Compare takes.
   */
  private const MAX_TEXTS = 10;

  /**
   * How many values of each vector a run keeps for the preview.
   */
  private const HEAD = 8;

  /**
   * The capability of models that embed images, see #3584853.
   *
   * AI core has no such capability yet, so the model info is read too.
   */
  private const IMAGE_CAPABILITY = 'embeddings_image';

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $texts = array_values(array_filter((array) ($defaults['texts'] ?? $this->queryTexts()), 'is_string'));
    $mode = ($defaults['mode'] ?? (count($texts) > 1 ? 'compare' : 'one')) === 'compare' ? 'compare' : 'one';
    // The provider and model of a link such as ?provider_id=x&model_id=y.
    $provider_default = $defaults['provider'] ?? $this->queryProvider();

    $form['setup']['texts_head'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-embeddings__head']],
      'title' => ExplorerUi::sectionTitle($this->t('Texts')),
      'mode' => [
        '#type' => 'radios',
        '#title' => $this->t('Mode'),
        '#title_display' => 'invisible',
        '#options' => [
          'one' => $this->t('One text'),
          'compare' => $this->t('Compare'),
        ],
        '#default_value' => $mode,
        '#attributes' => ['class' => ['aie-seg']],
      ],
    ];
    $form['setup']['texts'] = $this->buildTexts($texts, $mode, isset($defaults['image']) ? (int) $defaults['image'] : NULL);

    $facts = $this->modelFacts($form_state);
    $current = $facts[$this->selectedModelKey($provider_default)] ?? NULL;
    $form['setup']['model_title'] = ExplorerUi::sectionTitle($this->t('Model'));
    $form['setup']['provider'] = $this->providerElement('embeddings', $provider_default);
    $form['setup']['model_facts'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-embeddings__facts'],
        'data-aie-embeddings-models' => json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      ],
      'chips' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['aie-embeddings__chips'],
          'data-aie-embeddings-chips' => '',
        ],
      ],
      'hint' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The vector size has to match your vector database. Changing the model later means embedding everything again.'),
        '#attributes' => ['class' => ['aie-embeddings__hint']],
      ],
    ];
    foreach ($current['chips'] ?? [] as $index => $chip) {
      $form['setup']['model_facts']['chips'][$index] = [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => Html::escape($chip),
        '#attributes' => ['class' => ['aie-chip']],
      ];
    }
    $form['setup']['#element_validate'][] = [static::class, 'validateSetup'];

    $form['setup']['actions']['run'] = $this->runButton($this->t('Embed'), self::RESULTS, $this->t('Embedding'));
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.embeddings';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Vectors and similarity scores show up here, newest first.'));
    return $form;
  }

  /**
   * Builds the text rows: the first for One text, up to ten for Compare.
   *
   * @param string[] $texts
   *   The texts to start with.
   * @param string $mode
   *   The mode to start in, one or compare.
   * @param int|null $image
   *   The file ID of the image to start with.
   *
   * @return array
   *   The render array.
   */
  protected function buildTexts(array $texts, string $mode, ?int $image = NULL): array {
    // Compare shows at least two rows; the script adds and removes rows.
    $count = max(2, min(self::MAX_TEXTS, count($texts)));
    $element = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-embeddings__texts'],
        'data-aie-embeddings-texts' => '',
        'data-aie-embeddings-mode' => $mode,
        'data-aie-embeddings-count' => (string) $count,
      ],
    ];
    for ($i = 0; $i < self::MAX_TEXTS; $i++) {
      $number = $i + 1;
      $element[$i] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['aie-embeddings__row'],
          'data-aie-embeddings-row' => (string) $i,
        ] + ($i >= $count ? ['hidden' => 'hidden'] : []),
        'number' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => (string) $number,
          '#attributes' => [
            'class' => ['aie-embeddings__num'],
            'aria-hidden' => 'true',
          ],
        ],
        'text' => [
          '#type' => 'textarea',
          '#title' => $this->t('Text @number', ['@number' => $number]),
          '#title_display' => 'invisible',
          '#parents' => ['texts', $i],
          '#default_value' => $texts[$i] ?? '',
          '#rows' => 1,
          '#resizable' => 'vertical',
          '#placeholder' => $i === 0 ? $this->t('Type or paste a text.') : '',
        ],
        'remove' => [
          '#type' => 'html_tag',
          '#tag' => 'button',
          '#value' => ExplorerUi::icon('close', 14),
          '#attributes' => [
            'type' => 'button',
            'class' => ['aie-icon-btn', 'aie-embeddings__remove'],
            'data-aie-embeddings-remove' => '',
            'aria-label' => (string) $this->t('Remove text @number', ['@number' => $number]),
            'title' => (string) $this->t('Remove text @number', ['@number' => $number]),
          ],
        ],
      ];
    }
    $element['add'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => Markup::create(ExplorerUi::icon('plus', 14) . Html::escape((string) $this->t('Add a text'))),
      '#attributes' => [
        'type' => 'button',
        'class' => ['aie-btn', 'aie-btn--sm', 'aie-btn--ghost', 'aie-embeddings__add', 'aie-embeddings--compare'],
        'data-aie-embeddings-add' => '',
      ],
    ];
    $element['hint_compare'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Up to @max texts. Each one gets its own vector, then every pair is compared.', ['@max' => self::MAX_TEXTS]),
      '#attributes' => ['class' => ['aie-embeddings__hint', 'aie-embeddings--compare']],
    ];
    $element['hint_one'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('One text gives you its vector. Switch to Compare to see how texts relate.'),
      '#attributes' => ['class' => ['aie-embeddings__hint', 'aie-embeddings--one']],
    ];
    // The script turns the picker on only for models that say they read
    // images. Providers that do not say drop the image, see #3584853.
    $element['image'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-embeddings__image', 'aie-embeddings--one'],
        'data-aie-embeddings-image' => '',
      ],
      'file' => [
        '#type' => 'ai_api_explorer_file',
        '#title' => $this->t('Image (optional)'),
        '#parents' => ['image'],
        '#media_type' => 'image',
        '#extensions' => 'png jpg jpeg webp gif',
        '#default_value' => $image,
      ],
      'hint' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Embedded with the text, for models that read images.'),
        '#attributes' => [
          'class' => ['aie-embeddings__hint'],
          'data-aie-embeddings-image-hint' => '',
          'data-aie-off' => (string) $this->t('@model reads text only, so images are off.'),
          'data-aie-unknown' => (string) $this->t('@model does not say that it reads images, so images are off.'),
        ],
      ],
    ];
    return $element;
  }

  /**
   * Checks there is something to embed before a run.
   */
  public static function validateSetup(array &$element, FormStateInterface $form_state, array &$complete_form): void {
    if (($form_state->getTriggeringElement()['#name'] ?? '') !== 'aie_run') {
      return;
    }
    $texts = (array) $form_state->getValue('texts');
    if ($form_state->getValue('mode') === 'compare') {
      if (count(self::cleanTexts($texts)) < 2) {
        $form_state->setErrorByName('texts][1', new TranslatableMarkup('Enter at least two texts to compare.'));
      }
    }
    elseif (trim((string) ($texts[0] ?? '')) === '' && !$form_state->getValue(['image', 'fid'])) {
      $form_state->setErrorByName('texts][0', new TranslatableMarkup('Enter a text or pick an image.'));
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
    $mode = $form_state->getValue('mode') === 'compare' ? 'compare' : 'one';
    $raw = (array) $form_state->getValue('texts');
    $texts = $mode === 'compare' ? self::cleanTexts($raw) : array_filter([trim((string) ($raw[0] ?? ''))], 'strlen');
    $provider_value = (array) $form_state->getValue('provider');
    // Only One text sends an image. The file element checked that the user
    // may use the file.
    $fid = $mode === 'one' ? (int) ($form_state->getValue(['image', 'fid']) ?? 0) : 0;
    $file = $fid ? ExplorerFile::loadOwnFile($fid) : NULL;

    $values = [
      'label' => $texts[0] ?? ($file ? $file->getFilename() : ''),
      'input' => [
        'mode' => $mode,
        'texts' => array_values($texts),
        'image' => $file ? (int) $file->id() : NULL,
        'provider' => $provider_value,
      ],
      // Kept with failed runs too, for Edit and Retry.
      'files' => $file ? [$file] : [],
    ];
    $this->executeRun($form_state, $values, function (ExplorerRunInterface $run) use ($mode, $texts, $file, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'embeddings');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $image = NULL;
      if ($file) {
        // Only models that say they read images get one: providers that do
        // not say drop it and embed the text alone.
        $reads_images = $this->readsImages($provider_id, $model_id);
        // The run card shows these messages to the user, so they are
        // translated. They are plain text and escaped where they are shown,
        // so the escaped placeholders are decoded.
        if ($reads_images !== TRUE) {
          $message = Html::decodeEntities((string) ($reads_images === FALSE
            ? $this->t('The model @model reads text only. Remove the image or pick a model that reads images.', ['@model' => $model_id])
            : $this->t('The model @model does not say that it reads images. Remove the image or pick a model that reads images.', ['@model' => $model_id])));
          throw new \RuntimeException($message);
        }
        $image = ExplorerFile::toOperationFile($file);
        if (!$image instanceof ImageFile || $image->getBinary() === '') {
          $message = Html::decodeEntities((string) $this->t('The file @name is not an image or is empty.', ['@name' => $file->getFilename()]));
          throw new \RuntimeException($message);
        }
      }

      // Compare embeds each text on its own, one request each.
      $inputs = $mode === 'one' ? [$texts[0] ?? ''] : array_values($texts);

      $items = [];
      $vectors = [];
      $tokens = NULL;
      foreach ($inputs as $index => $text) {
        $start = hrtime(TRUE);
        $output = $provider->embeddings(new EmbeddingsInput($text, $image), $model_id, ['ai_api_explorer']);
        $milliseconds = (int) round((hrtime(TRUE) - $start) / 1000000);
        $vector = $this->toVector($output->getNormalized(), count($inputs) > 1 ? $index + 1 : NULL);
        if ($vectors && count($vector) !== count($vectors[0])) {
          // The run card shows this message to the user, so it is translated.
          $message = (string) $this->t('Text @number got @count values and text 1 got @first, so they cannot be compared.', [
            '@number' => $index + 1,
            '@count' => count($vector),
            '@first' => count($vectors[0]),
          ]);
          throw new \RuntimeException($message);
        }
        $count = $this->tokenCount($output->getRawOutput());
        if ($count !== NULL) {
          $tokens = ($tokens ?? 0) + $count;
        }
        $vectors[] = $vector;
        $items[] = [
          'text' => $text,
          'head' => array_map(fn (float $value): float => round($value, 6), array_slice($vector, 0, self::HEAD)),
          'length' => round(self::length($vector), 6),
          'tokens' => $count,
          'ms' => $milliseconds,
        ];
      }

      $result = [
        'dimensions' => count($vectors[0]),
        'items' => $items,
      ];
      $download = [
        'provider' => $provider_id,
        'model' => $model_id,
        'dimensions' => count($vectors[0]),
        'items' => [],
      ];
      foreach ($items as $index => $item) {
        $download['items'][] = ['text' => $item['text'], 'vector' => $vectors[$index]];
      }
      if ($mode === 'compare') {
        $result['matrix'] = self::similarityMatrix($vectors);
        // The full embeddings, one row per text, for Full matrix and Copy.
        $result['vectors'] = $vectors;
        $download['similarity'] = $result['matrix'];
      }
      else {
        $result['vector'] = $vectors[0];
      }
      $json = json_encode($download, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
      $files = [$this->runManager()->saveFile($json, 'embeddings.json', 'application/json')];
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => $result,
        'usage' => $tokens !== NULL ? ['input' => $tokens] : [],
        'files' => $files,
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
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $input = $run->getInput();
    if (($input['mode'] ?? 'one') === 'compare') {
      return NULL;
    }
    return ($input['texts'][0] ?? '') ?: ($this->runImage($run)?->getFilename() ?? ($run->label() ?: NULL));
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $input = $run->getInput();
    if (($input['mode'] ?? 'one') === 'compare') {
      return $this->formatPlural(count($input['texts'] ?? []), 'Compared 1 text', 'Compared @count texts');
    }
    if (!empty($input['image'])) {
      return ($input['texts'][0] ?? '') !== '' ? $this->t('Text and image') : $this->t('One image');
    }
    return $this->t('One text');
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $meta = [];
    if ($model = $this->modelLabel($run->getProvider(), $run->getModel())) {
      $meta[] = $model;
    }
    if (!empty($output['dimensions'])) {
      $meta[] = (string) $this->formatPlural((int) $output['dimensions'], '1 dimension', '@dimensions dimensions', [
        '@dimensions' => number_format((int) $output['dimensions']),
      ]);
    }
    $usage = $run->getUsage();
    if (isset($usage['input'])) {
      $meta[] = (string) $this->formatPlural((int) $usage['input'], '1 token', '@tokens tokens', [
        '@tokens' => number_format((int) $usage['input']),
      ]);
    }
    if ($run->getDuration() !== NULL) {
      $requests = count($output['items'] ?? []);
      $meta[] = $requests > 1
        ? (string) $this->t('@duration over @count requests', [
          '@duration' => ExplorerUi::duration($run->getDuration()),
          '@count' => $requests,
        ])
        : ExplorerUi::duration($run->getDuration());
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    $actions = [];
    if ($run->getStatus() === ExplorerRunStatus::Success) {
      if ($this->fullVectors($run)) {
        $compare = ($run->getInput()['mode'] ?? 'one') === 'compare';
        // Copies the JSON of the full vectors block, so the page holds the
        // vectors once; a large model has thousands of values per text.
        $actions['copy'] = ExplorerUi::copyButton(
          $compare ? $this->t('Copy the embeddings matrix') : $this->t('Copy the vector'),
          '#' . $this->fullVectorsId($run) . '-code-pre',
        );
      }
      if ($file = $this->runFileByMime($run, 'application/json')) {
        $actions['download'] = [
          '#type' => 'html_tag',
          '#tag' => 'a',
          '#value' => ExplorerUi::icon('download', 15),
          '#attributes' => [
            'href' => $this->runManager()->fileUrl($file),
            'download' => $file->getFilename(),
            'class' => ['aie-icon-btn'],
            'aria-label' => (string) $this->t('Download the vectors as JSON'),
            'title' => (string) $this->t('Download the vectors as JSON'),
          ],
        ];
      }
    }
    return $actions + parent::runActions($run);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $items = $output['items'] ?? [];
    if (!$items) {
      return [];
    }
    if (($run->getInput()['mode'] ?? 'one') === 'compare') {
      return $this->buildCompareOutput($run, $items, $output) + $this->buildFullVectors($run);
    }
    $item = $items[0];
    $dimensions = (int) ($output['dimensions'] ?? count($item['head'] ?? []));
    $head = array_map([$this, 'formatValue'], $item['head'] ?? []);
    $length = (float) ($item['length'] ?? 0);
    $build = [];
    if ($file = $this->runImage($run)) {
      $build['image'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-embeddings__run-image']],
        'image' => ExplorerUi::image($this->runManager()->fileUrl($file), $file->getFilename(), [
          'filename' => $file->getFilename(),
          'uri' => $file->getFileUri(),
          'title' => $file->getFilename(),
        ]),
      ];
    }
    $about = [];
    if ($dimensions > count($head)) {
      $about[] = $this->t('First @shown of @total values.', [
        '@shown' => count($head),
        '@total' => number_format($dimensions),
      ]);
    }
    $about[] = abs($length - 1) < 0.001
      ? $this->t('Length 1.000, so the dot product of two vectors is their cosine similarity.')
      : $this->t('Length @length.', ['@length' => number_format($length, 3)]);
    $build['vector'] = [
      '#type' => 'inline_template',
      '#template' => '<p class="aie-embeddings__vector"><code>[{{ values }}{{ more ? ", …" : "]" }}</code> <span class="aie-embeddings__about">{{ about }}</span></p>',
      '#context' => [
        'values' => implode(', ', $head),
        'more' => $dimensions > count($head),
        'about' => implode(' ', array_map('strval', $about)),
      ],
    ];
    return $build + $this->buildFullVectors($run);
  }

  /**
   * Builds the full vector or embeddings matrix, shown on request.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   The toggle and the JSON, or nothing when the run kept no vectors.
   */
  protected function buildFullVectors(ExplorerRunInterface $run): array {
    $vectors = $this->fullVectors($run);
    if (!$vectors) {
      return [];
    }
    $compare = ($run->getInput()['mode'] ?? 'one') === 'compare';
    $id = $this->fullVectorsId($run);
    $json = $compare
      // One row per line keeps the matrix readable: row n is text Tn.
      ? "[\n" . implode(",\n", array_map(fn (array $vector): string => '  ' . json_encode($vector, JSON_PRESERVE_ZERO_FRACTION), $vectors)) . "\n]"
      : (string) json_encode($vectors[0], JSON_PRESERVE_ZERO_FRACTION);
    return [
      'full_toggle' => ExplorerUi::toggleButton($compare ? $this->t('Full embeddings matrix') : $this->t('Full vector'), $id, 'code'),
      'full' => [
        '#type' => 'container',
        '#attributes' => [
          'id' => $id,
          'class' => ['aie-embeddings__full'],
          'hidden' => 'hidden',
        ],
        'code' => ExplorerUi::code($json, 'JSON', $id . '-code', $compare
          ? $this->formatPlural(count($vectors), 'One row of @dimensions values for T1.', 'One row of @dimensions values per text, T1 to T@count.', ['@dimensions' => number_format(count($vectors[0]))])
          : $this->t('All @dimensions values.', ['@dimensions' => number_format(count($vectors[0]))])),
      ],
    ];
  }

  /**
   * Returns the ID of the full vectors block of a run.
   *
   * The copy button of the run reads the JSON from it.
   */
  protected function fullVectorsId(ExplorerRunInterface $run): string {
    return 'aie-embeddings-full-' . $run->uuid();
  }

  /**
   * Returns the full vectors of a run, in the order of its texts.
   *
   * @return array
   *   The vectors; empty when the run failed or kept none.
   */
  protected function fullVectors(ExplorerRunInterface $run): array {
    if ($run->getStatus() !== ExplorerRunStatus::Success) {
      return [];
    }
    $output = $run->getOutput();
    if (!empty($output['vectors']) && is_array($output['vectors'])) {
      return array_values($output['vectors']);
    }
    if (!empty($output['vector']) && is_array($output['vector'])) {
      return [$output['vector']];
    }
    return [];
  }

  /**
   * Builds the output of a comparison: matrix, nearest texts and vectors.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   * @param array $items
   *   The embedded items of the run.
   * @param array $output
   *   The run output.
   *
   * @return array
   *   The render array.
   */
  protected function buildCompareOutput(ExplorerRunInterface $run, array $items, array $output): array {
    $matrix = $output['matrix'] ?? [];
    $labels = [];
    $names = [];
    foreach ($items as $index => $item) {
      $labels[$index] = 'T' . ($index + 1);
      $names[$index] = (string) ($item['text'] ?? '');
    }

    $rows = [];
    foreach ($matrix as $i => $row) {
      $cells = [];
      foreach ($row as $j => $value) {
        $value = (float) $value;
        $self = $i === $j;
        $cells[] = [
          'value' => $self ? '1' : number_format($value, 2),
          'heat' => $self ? 0 : (int) round(max(0.06, min(1.0, $value)) * 100),
          'classes' => $self ? 'aie-embeddings__self' : ($value >= 0.45 ? 'aie-embeddings__hi' : ''),
          'tip' => (string) $this->t('@a and @b: @value', [
            '@a' => $labels[$i] ?? '',
            '@b' => $labels[$j] ?? '',
            '@value' => number_format($value, 3),
          ]),
        ];
      }
      $rows[] = ['label' => $labels[$i] ?? '', 'cells' => $cells];
    }
    $legend = [];
    foreach ($items as $index => $item) {
      $legend[] = [
        'label' => $labels[$index],
        'text' => $names[$index],
        'tokens' => isset($item['tokens']) ? $this->formatPlural((int) $item['tokens'], '1 token', '@count tokens') : '',
      ];
    }
    $matrix_template = '<div class="aie-embeddings__heat">'
      . '<div class="aie-embeddings__matrix-wrap"><table class="aie-embeddings__matrix" style="--aie-cols: {{ labels|length }}">'
      . '<caption class="aie-sr">{{ caption }}</caption>'
      . '<thead><tr><td></td>{% for label in labels %}<th scope="col">{{ label }}</th>{% endfor %}</tr></thead>'
      . '<tbody>{% for row in rows %}<tr><th scope="row">{{ row.label }}</th>'
      . '{% for cell in row.cells %}<td class="{{ cell.classes }}" style="--aie-heat: {{ cell.heat }}%" title="{{ cell.tip }}">{{ cell.value }}</td>{% endfor %}'
      . '</tr>{% endfor %}</tbody></table>'
      . '<p class="aie-embeddings__key"><span>0</span><span class="aie-embeddings__ramp"></span><span>1</span><span>{{ key }}</span></p></div>'
      . '<ol class="aie-embeddings__legend" aria-label="{{ legend_label }}">{% for item in legend %}'
      . '<li><span class="aie-embeddings__tn">{{ item.label }}</span><span class="aie-embeddings__tt">{{ item.text }}</span><span class="aie-embeddings__tk">{{ item.tokens }}</span></li>'
      . '{% endfor %}</ol></div>';
    $build['matrix'] = [
      '#type' => 'inline_template',
      '#template' => $matrix_template,
      '#context' => [
        'caption' => $this->t('Cosine similarity between the texts'),
        'labels' => array_values($labels),
        'rows' => $rows,
        'key' => $this->t('Cosine similarity'),
        'legend_label' => $this->t('Texts'),
        'legend' => $legend,
      ],
    ];

    // The nearest items to each item; the select shows one list at a time.
    $select_id = 'aie-embeddings-anchor-' . $run->uuid();
    $options = [];
    foreach ($labels as $index => $label) {
      $options[] = [
        'value' => (string) $index,
        // The text is isolated, so "T2" stays on the left of a right-to-left
        // text and that text keeps its punctuation at its own end. An option
        // cannot hold markup, so the characters do the work of <bdi>.
        'label' => $label . ' · ' . ExplorerUi::isolate(Unicode::truncate($names[$index], 60, TRUE, TRUE)),
      ];
    }
    $near_head_template = '<div class="aie-embeddings__near-head"><p class="aie-subtitle">{{ title }}</p>'
      . '<label class="aie-sr" for="{{ id }}">{{ label }}</label>'
      . '<select id="{{ id }}" class="form-element form-element--type-select form-element--extrasmall aie-embeddings__anchor" data-aie-embeddings-anchor>'
      . '{% for option in options %}<option value="{{ option.value }}">{{ option.label }}</option>{% endfor %}</select></div>';
    $build['near_head'] = [
      '#type' => 'inline_template',
      '#template' => $near_head_template,
      '#context' => [
        'title' => $this->t('Nearest to'),
        'label' => $this->t('Compare against'),
        'id' => $select_id,
        'options' => $options,
      ],
    ];
    foreach ($matrix as $anchor => $row) {
      $others = [];
      foreach ($row as $j => $value) {
        if ($j !== $anchor) {
          $others[$j] = (float) $value;
        }
      }
      arsort($others);
      $bars = [];
      foreach ($others as $j => $value) {
        $bars[] = [
          // The bar shows this label and repeats it in a title and in an
          // aria-label, so the text is isolated with characters, not markup.
          'label' => $labels[$j] . ' · ' . ExplorerUi::isolate($names[$j]),
          'value' => max(0.0, $value),
          'display' => number_format($value, 3),
          'top' => $bars === [],
        ];
      }
      $build['near_' . $anchor] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['aie-embeddings__near'],
          'data-aie-embeddings-near' => (string) $anchor,
        ] + ($anchor ? ['hidden' => 'hidden'] : []),
        'bars' => ExplorerUi::bars($bars),
      ];
    }

    $vectors = [];
    foreach ($items as $index => $item) {
      $vectors[] = [
        'label' => $labels[$index],
        'head' => implode(', ', array_map([$this, 'formatValue'], array_slice($item['head'] ?? [], 0, 4))) . ', …',
        'tokens' => isset($item['tokens']) ? number_format((int) $item['tokens']) : '–',
        'time' => isset($item['ms']) ? ExplorerUi::duration((int) $item['ms']) : '',
      ];
    }
    $vectors_template = '<p class="aie-subtitle">{{ title }}</p><div class="aie-embeddings__scroll"><table class="aie-embeddings__vectors">'
      . '<thead><tr><th scope="col">#</th><th scope="col">{{ first }}</th><th scope="col" class="aie-embeddings__k">{{ tokens }}</th>'
      . '<th scope="col" class="aie-embeddings__k">{{ time }}</th></tr></thead><tbody>{% for item in items %}'
      . '<tr><th scope="row">{{ item.label }}</th><td class="aie-embeddings__v">{{ item.head }}</td>'
      . '<td class="aie-embeddings__k">{{ item.tokens }}</td><td class="aie-embeddings__k">{{ item.time }}</td></tr>'
      . '{% endfor %}</tbody></table></div>';
    $build['vectors'] = [
      '#type' => 'inline_template',
      '#template' => $vectors_template,
      '#context' => [
        'title' => $this->t('Vectors'),
        'first' => $this->t('First 4 of @total values', ['@total' => number_format((int) ($output['dimensions'] ?? 0))]),
        'tokens' => $this->t('Tokens'),
        'time' => $this->t('Time'),
        'items' => $vectors,
      ],
    ];
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $output = $run->getOutput();
    $tags = ['my_module'];
    $code = (new CodeExample())
      ->use(EmbeddingsInput::class)
      ->provider($run->getProvider(), $this->runProviderConfiguration($run));

    if (($input['mode'] ?? 'one') !== 'compare') {
      $code->line('$input = new EmbeddingsInput(@0);', (string) ($input['texts'][0] ?? ''));
      if ($file = $this->runImage($run)) {
        $code->use(ImageFile::class)
          ->comment('Models that read images embed it with the text.')
          ->line('$binary = file_get_contents(@0);', $file->getFileUri())
          ->line('$input->setImage(new ImageFile($binary, @0, @1));', (string) $file->getMimeType(), $file->getFilename());
      }
      $dimensions = (int) ($output['dimensions'] ?? 0);
      return $code
        ->line('$output = $provider->embeddings($input, @0, @1);', $run->getModel(), $tags)
        ->blank()
        ->comment($dimensions ? sprintf('An array of %s floats.', number_format($dimensions)) : 'An array of floats.')
        ->line('$vector = $output->getNormalized();')
        ->blank()
        ->comment('The response as the provider sent it, such as the token usage.')
        ->line('$raw = $output->getRawOutput();')
        ->render();
    }

    $code->line('$texts = @0;', array_values($input['texts'] ?? []))
      ->blank()
      ->line('$vectors = [];')
      ->line('foreach ($texts as $text) {')
      ->line('  $output = $provider->embeddings(new EmbeddingsInput($text), @0, @1);', $run->getModel(), $tags)
      ->line('  $vectors[] = $output->getNormalized();')
      ->line('}');
    return $code->blank()
      ->comment('Cosine similarity: 1 is the same meaning, 0 is unrelated.')
      ->line('$cosine = function (array $a, array $b): float {')
      ->line('  $dot = $length_a = $length_b = 0.0;')
      ->line('  foreach ($a as $i => $value) {')
      ->line('    $dot += $value * $b[$i];')
      ->line('    $length_a += $value * $value;')
      ->line('    $length_b += $b[$i] * $b[$i];')
      ->line('  }')
      ->line('  return $dot / (sqrt($length_a) * sqrt($length_b));')
      ->line('};')
      ->line('$similarity = $cosine($vectors[0], $vectors[1]);')
      ->render();
  }

  /**
   * Describes every embeddings model for the model facts.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state, for the runs kept while history is off.
   *
   * @return array
   *   Facts keyed by the value of the model select: the chips.
   */
  protected function modelFacts(FormStateInterface $form_state): array {
    // Asking a provider for its vector size can cost a request, so the size
    // comes from the model settings or an earlier run.
    $dimensions = [];
    foreach ($this->runManager()->getRuns($this->getPluginId(), $form_state) as $run) {
      $key = $run->getProvider() . '__' . $run->getModel();
      if (!isset($dimensions[$key]) && !empty($run->getOutput()['dimensions'])) {
        $dimensions[$key] = (int) $run->getOutput()['dimensions'];
      }
    }
    try {
      $options = $this->providerManager->getSimpleProviderModelOptions('embeddings', FALSE, TRUE);
    }
    catch (\Throwable) {
      $options = [];
    }
    $default = $this->providerManager->getDefaultProviderForOperationType('embeddings');
    $default_key = !empty($default['provider_id']) && !empty($default['model_id']) ? $default['provider_id'] . '__' . $default['model_id'] : '';

    $facts = [];
    foreach (array_keys($options) as $key) {
      [$provider_id, $model_id] = array_pad(explode('__', (string) $key, 2), 2, '');
      $facts[$key] = $this->describeModel($provider_id, $model_id, $dimensions[$key] ?? NULL, $key === $default_key);
    }
    if ($default_key !== '') {
      $facts[AiProviderInterface::DEFAULT_MODEL_VALUE] = $facts[$default_key] ?? $this->describeModel($default['provider_id'], $default['model_id'], $dimensions[$default_key] ?? NULL, TRUE);
    }
    return $facts;
  }

  /**
   * Describes one model.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   * @param int|null $dimensions
   *   The vector size, when an earlier run showed it.
   * @param bool $default
   *   Whether it is the site default for embeddings.
   *
   * @return array
   *   The chips.
   */
  protected function describeModel(string $provider_id, string $model_id, ?int $dimensions, bool $default): array {
    $info = $this->modelInfo($provider_id, $model_id);
    $dimensions ??= !empty($info['dimensions']) ? (int) $info['dimensions'] : NULL;
    $chips = [];
    if ($dimensions) {
      $chips[] = $this->formatPlural($dimensions, '1 dimension', '@dimensions dimensions', ['@dimensions' => number_format($dimensions)]);
    }
    if ($default) {
      $chips[] = $this->t('Site default');
    }
    // Plain text: the script sets it as text, PHP escapes it when rendering.
    return [
      'chips' => array_map(fn ($chip): string => Html::decodeEntities((string) $chip), $chips),
      'label' => (string) ($info['label'] ?? $model_id),
      'image' => $this->readsImages($provider_id, $model_id, $info),
    ];
  }

  /**
   * Returns whether a model embeds images.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   * @param array|null $info
   *   The model information, when already loaded.
   *
   * @return bool|null
   *   Whether it does, or NULL when neither the model nor AI core says.
   */
  protected function readsImages(string $provider_id, string $model_id, ?array $info = NULL): ?bool {
    $info ??= $this->modelInfo($provider_id, $model_id);
    if (isset($info[self::IMAGE_CAPABILITY])) {
      return (bool) $info[self::IMAGE_CAPABILITY];
    }
    $capability = AiModelCapability::tryFrom(self::IMAGE_CAPABILITY);
    if (!$capability) {
      return NULL;
    }
    try {
      return isset($this->providerManager->createInstance($provider_id)->getConfiguredModels('embeddings', [$capability])[$model_id]);
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Returns the image a run embedded, if it is still there.
   */
  protected function runImage(ExplorerRunInterface $run): ?FileInterface {
    $fid = (int) ($run->getInput()['image'] ?? 0);
    foreach ($fid ? $run->getFiles() : [] as $file) {
      if ((int) $file->id() === $fid) {
        return $file;
      }
    }
    return NULL;
  }

  /**
   * Returns the stored or listed information of a model.
   */
  protected function modelInfo(string $provider_id, string $model_id): array {
    try {
      $info = $this->providerManager->createInstance($provider_id)->getModelInfo('embeddings', $model_id);
      return is_array($info) ? $info : [];
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * Returns the select value of a stored provider element value.
   */
  protected function selectedModelKey(?array $value): string {
    if (is_array($value) && empty($value['use_default']) && !empty($value['provider']) && !empty($value['model'])) {
      return $value['provider'] . '__' . $value['model'];
    }
    $default = $this->providerManager->getDefaultProviderForOperationType('embeddings');
    return !empty($default['provider_id']) && !empty($default['model_id']) ? AiProviderInterface::DEFAULT_MODEL_VALUE : '';
  }

  /**
   * Returns the provider element value of the provider_id and model_id query.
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
   * Returns the texts of the input query: a text, or a JSON string or list.
   *
   * @return string[]
   *   The texts.
   */
  protected function queryTexts(): array {
    $raw = $this->getRequest()->query->all()['input'] ?? NULL;
    if (is_string($raw) && $raw !== '') {
      $decoded = json_decode($raw, TRUE);
      $raw = is_array($decoded) || is_string($decoded) ? $decoded : $raw;
    }
    return is_array($raw) ? array_values(array_filter($raw, 'is_string')) : (is_string($raw) && $raw !== '' ? [$raw] : []);
  }

  /**
   * Returns the first file of a run with a MIME type that starts with a prefix.
   */
  protected function runFileByMime(ExplorerRunInterface $run, string $mime_prefix): ?FileInterface {
    foreach ($run->getFiles() as $file) {
      if (str_starts_with((string) $file->getMimeType(), $mime_prefix)) {
        return $file;
      }
    }
    return NULL;
  }

  /**
   * Checks a vector from a provider and returns it as floats.
   *
   * @param mixed $normalized
   *   The normalized output.
   * @param int|null $number
   *   The number of the text, when there are several.
   *
   * @return float[]
   *   The vector.
   */
  protected function toVector(mixed $normalized, ?int $number): array {
    // The run card shows these messages to the user, so they are translated,
    // as whole sentences.
    if (!is_array($normalized) || $normalized === []) {
      $message = (string) ($number
        ? $this->t('The provider returned an empty vector for text @number.', ['@number' => $number])
        : $this->t('The provider returned an empty vector.'));
      throw new \RuntimeException($message);
    }
    $vector = [];
    foreach ($normalized as $value) {
      if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
        $message = (string) ($number
          ? $this->t('The provider returned a vector for text @number that is not a list of numbers.', ['@number' => $number])
          : $this->t('The provider returned a vector that is not a list of numbers.'));
        throw new \RuntimeException($message);
      }
      $vector[] = (float) $value;
    }
    return $vector;
  }

  /**
   * Returns the token count from a raw response, when the provider sends it.
   */
  protected function tokenCount(mixed $raw): ?int {
    $usage = is_array($raw) ? ($raw['usage'] ?? NULL) : NULL;
    if (is_array($usage)) {
      foreach (['prompt_tokens', 'input_tokens', 'total_tokens'] as $key) {
        if (isset($usage[$key]) && is_numeric($usage[$key])) {
          return (int) $usage[$key];
        }
      }
    }
    return NULL;
  }

  /**
   * Formats a vector value for people, with a real minus sign.
   */
  protected function formatValue(mixed $value): string {
    $value = (float) $value;
    return ($value < 0 ? '−' : '') . number_format(abs($value), 4);
  }

  /**
   * Trims texts and drops empty ones, up to the most Compare takes.
   *
   * @param array $texts
   *   The submitted texts.
   *
   * @return string[]
   *   The texts.
   */
  protected static function cleanTexts(array $texts): array {
    $clean = array_filter(array_map(fn ($text): string => trim((string) $text), $texts), 'strlen');
    return array_slice(array_values($clean), 0, self::MAX_TEXTS);
  }

  /**
   * Returns the length of a vector.
   */
  protected static function length(array $vector): float {
    return sqrt(array_sum(array_map(fn (float $value): float => $value * $value, $vector)));
  }

  /**
   * Returns the cosine similarity of every pair of vectors.
   *
   * @param array $vectors
   *   Vectors of the same size.
   *
   * @return array
   *   Rows of similarities, rounded to four decimals.
   */
  protected static function similarityMatrix(array $vectors): array {
    $lengths = array_map([self::class, 'length'], $vectors);
    $matrix = [];
    foreach ($vectors as $i => $a) {
      foreach ($vectors as $j => $b) {
        if ($j < $i) {
          $matrix[$i][$j] = $matrix[$j][$i];
          continue;
        }
        $dot = 0.0;
        foreach ($a as $k => $value) {
          $dot += $value * $b[$k];
        }
        // A vector of zeros is like nothing else.
        $matrix[$i][$j] = $lengths[$i] > 0 && $lengths[$j] > 0 ? round($dot / ($lengths[$i] * $lengths[$j]), 4) : 0.0;
      }
    }
    return $matrix;
  }

  /**
   * {@inheritdoc}
   */
  protected function importIntro(): string|TranslatableMarkup|null {
    return $this->t('Open the texts and the image of a run from an archive made with Export.');
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    $texts = self::importTextList($input['texts'] ?? NULL);
    // A run may be an image on its own, so an empty text list is fine as
    // long as the archive carries one.
    if (!$texts && !is_string(($input['image'] ?? [])['path'] ?? NULL)) {
      return [];
    }
    return [
      'texts' => $texts,
      'mode' => self::importText($input['mode'] ?? '') === 'compare' ? 'compare' : 'one',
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

}
