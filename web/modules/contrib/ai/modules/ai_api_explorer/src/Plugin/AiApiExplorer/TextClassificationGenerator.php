<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\TextClassification\TextClassificationInput;
use Drupal\ai\OperationType\TextClassification\TextClassificationItem;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\ExplorerUi;

/**
 * Scores text against labels, ranked best first.
 */
#[AiApiExplorer(
  id: 'text_classification_generator',
  title: new TranslatableMarkup('Text Classification Explorer'),
  description: new TranslatableMarkup('Score text against labels you choose, such as sentiment or support topic.'),
  operation_types: ['text_classification'],
)]
final class TextClassificationGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'text-classification-results';

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $presets = $this->presets();

    $form['setup']['text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Text'),
      '#placeholder' => $this->t('Paste a review, a ticket or any short text.'),
      '#default_value' => $defaults['text'] ?? (string) $this->getRequest()->query->get('input', ''),
      '#rows' => 5,
      '#required' => TRUE,
    ];

    // Labels as chips; the textarea stays the value without JavaScript.
    $labels = array_key_exists('labels', $defaults) ? (array) $defaults['labels'] : $presets['sentiment']['labels'];
    $form['setup']['labels'] = ExplorerUi::labelChips($this->t('Labels'), $labels, [
      '#description' => $this->t('Leave the labels empty if the model has its own set.'),
      '#attributes' => ['data-aie-text-classification-labels' => ''],
    ]);
    $form['setup']['presets'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-text-classification__presets'],
        'data-aie-text-classification-presets' => '',
        // Presets need the script, which shows them.
        'hidden' => 'hidden',
      ],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $this->t('Start from:'),
      ],
    ];
    foreach ($presets as $key => $preset) {
      $form['setup']['presets'][$key] = [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => $preset['label'],
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-btn', 'aie-btn--sm'],
          'aria-pressed' => 'false',
          'data-aie-text-classification-preset' => Json::encode($preset['labels']),
        ],
      ];
    }

    $form['setup']['provider'] = $this->providerElement('text_classification', $defaults['provider'] ?? NULL);
    $form['setup']['actions']['run'] = $this->runButton($this->t('Classify'), self::RESULTS, $this->t('Classifying'));
    $form['setup']['actions']['usage'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('One request, scored against every label.'),
      '#attributes' => ['class' => ['aie-text-classification__usage']],
      '#weight' => 1001,
    ];
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.text_classification';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Scores show up here, best label first.'));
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
    $text = (string) $form_state->getValue('text');
    $labels = $this->parseLabels((string) $form_state->getValue('labels'));
    $provider_value = (array) $form_state->getValue('provider');

    $this->executeRun($form_state, [
      'label' => $text,
      'input' => [
        'text' => $text,
        'labels' => $labels,
        'provider' => $provider_value,
      ],
    ], function (ExplorerRunInterface $run) use ($text, $labels, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'text_classification');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $output = $provider->textClassification(new TextClassificationInput($text, $labels), $model_id, ['ai_api_explorer']);
      $items = [];
      foreach ($output->getNormalized() as $item) {
        if ($item instanceof TextClassificationItem) {
          $items[] = [
            'label' => $item->getLabel(),
            'score' => $item->getConfidenceScore(),
          ];
        }
      }
      if (!$items) {
        // The run card shows this message to the user, so it is translated.
        $message = (string) $this->t('The provider returned no labels.');
        throw new \RuntimeException($message);
      }
      // Best first; labels without a score go last, in the provider's order.
      usort($items, fn (array $a, array $b) => ($b['score'] ?? -INF) <=> ($a['score'] ?? -INF));
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => ['items' => $items],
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
    $top = $run->getOutput()['items'][0] ?? NULL;
    if (!$top) {
      // A failed run shows its text, so it is clear which one failed.
      return parent::runTitle($run);
    }
    // The label is model text: isolate it, so a right-to-left label does not
    // turn the words around it.
    if (($top['score'] ?? NULL) === NULL) {
      return $this->t('Top label <strong><bdi>@label</bdi></strong>', ['@label' => $top['label']]);
    }
    return $this->t('Top label <strong><bdi>@label</bdi></strong> with @score', [
      '@label' => $top['label'],
      '@score' => number_format((float) $top['score'], 2),
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $labels = (array) ($run->getInput()['labels'] ?? []);
    if (!$labels) {
      return $this->t('Model labels');
    }
    foreach ($this->presets() as $preset) {
      if ($this->sameLabels($labels, $preset['labels'])) {
        return $preset['label'];
      }
    }
    return $this->formatPlural(count($labels), '1 label', '@count labels');
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $items = $run->getOutput()['items'] ?? [];
    $bars = [];
    $scored = [];
    foreach ($items as $index => $item) {
      $score = $item['score'] ?? NULL;
      $bars[] = [
        'label' => $item['label'],
        'value' => $score === NULL ? 0 : (float) $score,
        'display' => $score === NULL ? (string) $this->t('no score') : number_format((float) $score, 2),
        'top' => $index === 0,
      ];
      $scored[] = mb_strtolower((string) $item['label']);
    }
    // Some providers return only the labels they matched.
    $missing = array_filter((array) ($input['labels'] ?? []), fn ($label) => !in_array(mb_strtolower((string) $label), $scored, TRUE));
    $foot = $missing ? $this->t('Not scored: @labels', ['@labels' => implode(', ', $missing)]) : '';
    return [
      'text' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        // Shown as typed: html_tag only filters its value, it does not escape.
        '#value' => Html::escape((string) ($input['text'] ?? '')),
        '#attributes' => ['class' => ['aie-quote']],
      ],
      'scores' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['aie-text-classification__scores'],
          'role' => 'group',
          'aria-label' => (string) $this->t('Score per label'),
        ],
        'bars' => ExplorerUi::bars($bars, $foot),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $labels = array_values((array) ($input['labels'] ?? []));
    $code = (new CodeExample())
      ->use(TextClassificationInput::class)
      ->provider($run->getProvider(), $this->runProviderConfiguration($run));
    if (!$labels) {
      $code->comment('Without labels the model scores its own set.');
    }
    $code->line('$input = new TextClassificationInput(')
      ->line('  @0,', (string) ($input['text'] ?? ''));
    if ($labels) {
      $code->line('  @0,', $labels);
    }
    return $code
      ->line(');')
      ->line('$output = $provider->textClassification($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Items come in the order of the provider, not sorted by score.')
      ->line('foreach ($output->getNormalized() as $item) {')
      ->line('  $label = $item->getLabel();')
      ->line('  $score = $item->getConfidenceScore();')
      ->line('}')
      ->render();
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
  protected function parseLabels(string $value): array {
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
   * Whether two lists hold the same labels, in any order.
   */
  protected function sameLabels(array $a, array $b): bool {
    $normalize = function (array $labels): array {
      $labels = array_map(fn ($label) => mb_strtolower((string) $label), $labels);
      sort($labels);
      return $labels;
    };
    return $normalize($a) === $normalize($b);
  }

  /**
   * Returns the label sets to start from.
   *
   * @return array
   *   Presets keyed by ID, each with a label and the labels it sets.
   */
  protected function presets(): array {
    $context = ['context' => 'Text classification label'];
    return [
      'sentiment' => [
        'label' => $this->t('Sentiment'),
        'labels' => [
          (string) $this->t('positive', [], $context),
          (string) $this->t('negative', [], $context),
          (string) $this->t('neutral', [], $context),
        ],
      ],
      'support' => [
        'label' => $this->t('Support topic'),
        'labels' => [
          (string) $this->t('billing', [], $context),
          (string) $this->t('technical', [], $context),
          (string) $this->t('sales', [], $context),
        ],
      ],
      'spam' => [
        'label' => $this->t('Spam check'),
        'labels' => [
          (string) $this->t('spam', [], $context),
          (string) $this->t('not spam', [], $context),
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function supportsJsonExport(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  protected function importIntro(): string|TranslatableMarkup|null {
    return $this->t('Open a classification from a file made with Export JSON, or paste JSON with the text and the labels.');
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    $text = self::importText($input['text'] ?? '');
    $labels = self::importTextList($input['labels'] ?? NULL);
    if ($text === '' && !$labels) {
      return [];
    }
    $imported = ['text' => $text];
    // An empty list is a run without labels, where the model uses its own
    // set. A file that leaves the labels out keeps the form's preset.
    if (is_array($input['labels'] ?? NULL)) {
      $imported['labels'] = $labels;
    }
    return $imported;
  }

}
