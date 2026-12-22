<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\Rerank\ReRankInput;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\ExplorerUi;

/**
 * Puts documents in order of how well they match a query.
 */
#[AiApiExplorer(
  id: 'rerank_generator',
  title: new TranslatableMarkup('Rerank Explorer'),
  description: new TranslatableMarkup('Put documents in order of how well they answer a query, and see how far each one moved.'),
  operation_types: ['rerank'],
)]
final class RerankGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'rerank-results';

  /**
   * The documents the form starts with.
   */
  private const EXAMPLE = [
    'Paris is the capital of France.',
    'London is the capital of the UK.',
    'Berlin is the capital of Germany.',
    'France has a beautiful capital city.',
  ];

  /**
   * {@inheritdoc}
   */
  protected function getSetupAlternative(): ?array {
    return [
      'explorer' => 'embeddings_generator',
      'text' => $this->t('Until then, the Embeddings explorer can rank documents by how similar they are to a query.'),
      'link_text' => $this->t('Open the Embeddings explorer'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $documents = array_key_exists('documents', $defaults) ? array_filter((array) $defaults['documents'], 'is_string') : self::EXAMPLE;
    $top_n = (int) ($defaults['top_n'] ?? 3);

    $form['setup']['query'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Query'),
      '#default_value' => $defaults['query'] ?? 'What is the capital of France?',
      '#maxlength' => 2048,
      '#required' => TRUE,
    ];

    // The textarea is the real value, so the form works without JavaScript;
    // the script shows one numbered row per document.
    $form['setup']['documents'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Documents'),
      '#default_value' => implode("\n\n", $documents),
      '#rows' => 8,
      '#required' => TRUE,
      '#description' => [
        'blank' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $this->t('Separate documents with a blank line.'),
          '#attributes' => ['data-aie-rerank-nojs' => ''],
          '#suffix' => ' ',
        ],
        'lines' => ['#markup' => $this->t('A document can be several lines long. Its number stays with it, so you can see how far it moved.')],
      ],
      '#attributes' => ['data-aie-rerank-documents' => ''],
    ];

    $form['setup']['return'] = ExplorerUi::sectionTitle($this->t('Return'));
    $form['setup']['top'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-rerank__top']],
      'top_n' => [
        '#type' => 'number',
        '#title' => $this->t('Number of results'),
        '#title_display' => 'invisible',
        '#min' => 1,
        '#step' => 1,
        '#default_value' => $top_n > 0 ? $top_n : 3,
        '#states' => [
          'disabled' => [':input[name="return_all"]' => ['checked' => TRUE]],
        ],
      ],
      'return_all' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Return all'),
        '#default_value' => $top_n === 0,
      ],
    ];
    $form['setup']['top_hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Documents below the cut are still shown, dimmed, so you can see what was left out.'),
      '#attributes' => ['class' => ['aie-rerank__hint']],
    ];

    $form['setup']['provider'] = $this->providerElement('rerank', $defaults['provider'] ?? NULL);
    $form['setup']['model_hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Scores compare documents within one request, not across requests.'),
      '#attributes' => ['class' => ['aie-rerank__hint']],
    ];
    $form['setup']['actions']['run'] = $this->runButton($this->t('Rerank documents'), self::RESULTS, $this->t('Reranking'));

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Ranked documents show up here, best match first.'));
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
    $query = trim((string) $form_state->getValue('query'));
    $documents = self::parseDocuments((string) $form_state->getValue('documents'));
    $top_n = $form_state->getValue('return_all') ? 0 : max(0, (int) $form_state->getValue('top_n'));
    // Asking for as many as there are is asking for all of them.
    if ($top_n >= count($documents)) {
      $top_n = 0;
    }
    $provider_value = (array) $form_state->getValue('provider');

    $this->executeRun($form_state, [
      'label' => $query,
      'input' => [
        'query' => $query,
        'documents' => $documents,
        'top_n' => $top_n,
        'provider' => $provider_value,
      ],
    ], function (ExplorerRunInterface $run) use ($query, $documents, $top_n, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'rerank');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $output = $provider->rerank(new ReRankInput($query, $documents, $top_n), $model_id, ['ai_api_explorer']);
      $normalized = $output->getNormalized();
      $ranking = self::readRanking(is_array($normalized) ? $normalized : [], count($documents));
      if (!$ranking) {
        // The run card shows this message to the user, so it is translated.
        $message = (string) $this->t('The provider returned no results that point to a document.');
        throw new \RuntimeException($message);
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'ranking' => $ranking,
          // Plain arrays, so objects in the response can be stored.
          'response' => json_decode((string) json_encode($normalized, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION), TRUE),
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
   * Splits the documents field into documents.
   *
   * @param string $text
   *   Documents separated by a blank line.
   *
   * @return string[]
   *   The documents, trimmed, without empty ones.
   */
  public static function parseDocuments(string $text): array {
    $documents = preg_split('/\n\s*\n/', str_replace(["\r\n", "\r"], "\n", $text)) ?: [];
    return array_values(array_filter(array_map('trim', $documents), fn (string $document): bool => $document !== ''));
  }

  /**
   * Reads the ranking from the normalized rerank output.
   *
   * Following ReRankInterface, each result is an array or an object with the
   * index of a document and a relevance_score or score, best match first.
   * The text comes from the documents that were sent, never from the result.
   *
   * @param array $results
   *   The normalized output.
   * @param int $count
   *   How many documents were sent.
   *
   * @return array
   *   Results with index and score (NULL without one), in the order of the
   *   provider. Results without a valid index and repeats are left out.
   */
  public static function readRanking(array $results, int $count): array {
    $ranking = [];
    foreach ($results as $result) {
      $index = self::resultValue($result, 'index');
      if ((is_string($index) && ctype_digit($index)) || (is_float($index) && floor($index) === $index)) {
        $index = (int) $index;
      }
      if (!is_int($index) || $index < 0 || $index >= $count || isset($ranking[$index])) {
        continue;
      }
      $score = self::resultValue($result, 'relevance_score') ?? self::resultValue($result, 'score');
      $ranking[$index] = [
        'index' => $index,
        'score' => is_numeric($score) ? (float) $score : NULL,
      ];
    }
    return array_values($ranking);
  }

  /**
   * Returns a value of a result, which may be an array or an object.
   */
  private static function resultValue(mixed $result, string $key): mixed {
    if (is_array($result)) {
      return $result[$key] ?? NULL;
    }
    return is_object($result) ? ($result->{$key} ?? NULL) : NULL;
  }

  /**
   * Puts every document in a row: ranked first, then the ones not returned.
   *
   * @param array $ranking
   *   The ranking, as readRanking() returns it.
   * @param int $count
   *   How many documents were sent.
   * @param int $top_n
   *   How many results were asked for, 0 for all.
   *
   * @return array
   *   Rows with index, score, rank (NULL when not returned) and below (TRUE
   *   under the cut line).
   */
  public static function rankRows(array $ranking, int $count, int $top_n): array {
    $rows = [];
    $returned = [];
    foreach (array_values($ranking) as $position => $result) {
      $returned[$result['index']] = TRUE;
      $rows[] = [
        'index' => $result['index'],
        'score' => is_numeric($result['score'] ?? NULL) ? (float) $result['score'] : NULL,
        'rank' => $position + 1,
        'below' => $top_n > 0 && $position >= $top_n,
      ];
    }
    for ($index = 0; $index < $count; $index++) {
      if (!isset($returned[$index])) {
        $rows[] = [
          'index' => $index,
          'score' => NULL,
          'rank' => NULL,
          'below' => TRUE,
        ];
      }
    }
    return $rows;
  }

  /**
   * {@inheritdoc}
   */
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|array|null {
    return (string) ($run->getInput()['query'] ?? '') ?: NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $input = $run->getInput();
    $count = count((array) ($input['documents'] ?? []));
    $top_n = (int) ($input['top_n'] ?? 0);
    if ($top_n > 0) {
      return $this->t('Top @top of @count', ['@top' => $top_n, '@count' => $count]);
    }
    return $this->t('All @count ranked', ['@count' => $count]);
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = parent::runMeta($run);
    $count = count((array) ($run->getInput()['documents'] ?? []));
    // After the model, as the second fact.
    array_splice($meta, $meta ? 1 : 0, 0, [(string) $this->formatPlural($count, '1 document', '@count documents')]);
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $output = $run->getOutput();
    $documents = array_values((array) ($input['documents'] ?? []));
    $top_n = (int) ($input['top_n'] ?? 0);
    $rows = self::rankRows((array) ($output['ranking'] ?? []), count($documents), $top_n);

    $scores = array_filter(array_column($rows, 'score'), 'is_float');
    $min = $scores ? min($scores) : 0.0;
    $max = $scores ? max($scores) : 1.0;
    // Some models score outside 0 to 1; their bars span this run's range.
    $scaled = $min < 0 || $max > 1;

    $build = [];
    $build['ranked'] = [
      '#type' => 'html_tag',
      '#tag' => 'ol',
      '#attributes' => ['class' => ['aie-rerank__list']],
    ];
    $build['cut'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $top_n > 0 ? $this->t('Below the top @count', ['@count' => $top_n]) : $this->t('Not returned'),
      '#attributes' => ['class' => ['aie-rerank__cut']],
      '#access' => FALSE,
    ];
    $build['below'] = [
      '#type' => 'html_tag',
      '#tag' => 'ul',
      '#attributes' => ['class' => ['aie-rerank__list', 'aie-rerank__list--below']],
      '#access' => FALSE,
    ];
    foreach ($rows as $row) {
      $width = NULL;
      if ($row['score'] !== NULL) {
        $width = $scaled ? ($max > $min ? ($row['score'] - $min) / ($max - $min) : 1.0) : $row['score'];
      }
      $item = $this->buildRow($row, (string) ($documents[$row['index']] ?? ''), $width);
      if ($row['below']) {
        $build['below'][] = $item;
        $build['cut']['#access'] = $build['below']['#access'] = TRUE;
      }
      else {
        $build['ranked'][] = $item;
      }
    }

    $foot = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-rerank__foot']],
    ];
    if ($scaled) {
      $foot['scaled'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('This model scores outside 0 to 1, so the bars span the lowest to the highest score.'),
        '#attributes' => ['class' => ['aie-rerank__hint']],
      ];
    }
    $id = 'aie-rerank-response-' . $run->uuid();
    $foot['toggle'] = ExplorerUi::toggleButton($this->t('Show the response'), $id, 'code');
    $build['foot'] = $foot;
    $build['response'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => $id,
        'hidden' => 'hidden',
      ],
      'code' => ExplorerUi::code((string) json_encode($output['response'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR), 'getNormalized()'),
    ];
    return $build;
  }

  /**
   * Builds the row of one document.
   *
   * @param array $row
   *   A row, as rankRows() returns it.
   * @param string $text
   *   The document.
   * @param float|null $width
   *   The length of the score bar, from 0 to 1, or NULL without a score.
   *
   * @return array
   *   The render array.
   */
  private function buildRow(array $row, string $text, ?float $width): array {
    $was = $row['index'] + 1;
    $sr = fn (string|TranslatableMarkup $text): string => '<span class="aie-sr">' . Html::escape((string) $text) . ' </span>';
    $was_text = Html::escape((string) $this->t('was #@number', ['@number' => $was]));
    $moved = $row['rank'] === NULL ? 0 : $was - $row['rank'];
    if ($row['rank'] === NULL) {
      $move = 'out';
      $markup = Html::escape((string) $this->t('Not returned · was #@number', ['@number' => $was]));
    }
    elseif ($moved > 0) {
      $move = 'up';
      $markup = '<span aria-hidden="true">↑' . $moved . ' · </span>' . $sr($this->formatPlural($moved, 'Up 1 place,', 'Up @count places,')) . $was_text;
    }
    elseif ($moved < 0) {
      $move = 'down';
      $markup = '<span aria-hidden="true">↓' . -$moved . ' · </span>' . $sr($this->formatPlural(-$moved, 'Down 1 place,', 'Down @count places,')) . $was_text;
    }
    else {
      $move = 'same';
      $markup = '<span aria-hidden="true">– · </span>' . Html::escape((string) $this->t('stayed at #@number', ['@number' => $was]));
    }

    $score = [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => $row['rank'] === NULL ? '' : $this->t('No score'),
      '#attributes' => ['class' => ['aie-rerank__score', 'aie-rerank__score--none']],
    ];
    if ($row['score'] !== NULL) {
      $percent = round(max(0.0, min(1.0, (float) $width)) * 100, 1);
      $score = [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#attributes' => ['class' => ['aie-rerank__score']],
        'track' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#attributes' => [
            'class' => ['aie-rerank__track'],
            'aria-hidden' => 'true',
          ],
          'fill' => [
            '#type' => 'html_tag',
            '#tag' => 'span',
            '#value' => '',
            '#attributes' => [
              'class' => ['aie-rerank__fill'],
              'style' => 'width: ' . $percent . '%',
            ],
          ],
        ],
        'value' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => Markup::create($sr($this->t('Score')) . number_format($row['score'], 3, '.', '')),
          '#attributes' => ['class' => ['aie-rerank__value']],
        ],
      ];
    }

    $classes = ['aie-rerank__row', 'aie-rerank__row--' . $move];
    if ($row['below']) {
      $classes[] = 'aie-rerank__row--below';
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'li',
      '#attributes' => ['class' => $classes],
      'rank' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $row['rank'] === NULL ? Markup::create('<span aria-hidden="true">–</span>') : (string) $row['rank'],
        '#attributes' => ['class' => ['aie-rerank__rank']],
      ],
      'document' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['class' => ['aie-rerank__doc']],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => Html::escape($text),
          '#attributes' => ['class' => ['aie-rerank__text']],
        ],
        'move' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => Markup::create($markup),
          '#attributes' => ['class' => ['aie-rerank__move']],
        ],
      ],
      'score' => $score,
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $top_n = (int) ($input['top_n'] ?? 0);
    $code = (new CodeExample())
      ->use(ReRankInput::class)
      ->line('$documents = @0;', array_values((array) ($input['documents'] ?? [])));
    if ($top_n === 0) {
      $code->comment('A top N of 0 returns every document.');
    }
    return $code
      ->line('$input = new ReRankInput(@0, $documents, @1);', (string) ($input['query'] ?? ''), $top_n)
      ->blank()
      ->provider($run->getProvider(), $this->runProviderConfiguration($run))
      ->line('$output = $provider->rerank($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Each result points back to its document by index, best match first.')
      ->comment('A provider can return each result as an array or an object.')
      ->line('foreach ($output->getNormalized() as $result) {')
      ->line('  $result = (array) $result;')
      ->line('  $text = $documents[$result[\'index\']];')
      ->line('  $score = $result[\'relevance_score\'] ?? $result[\'score\'] ?? NULL;')
      ->line('}')
      ->render();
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
    return $this->t('Open a ranking from a file made with Export JSON, or paste JSON with the query and the documents.');
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    $query = self::importText($input['query'] ?? '');
    $documents = self::importTextList($input['documents'] ?? NULL);
    if ($query === '' && !$documents) {
      return [];
    }
    $imported = ['query' => $query];
    // Without documents the form keeps its example, so the key only goes in
    // when the file names some.
    if ($documents) {
      $imported['documents'] = $documents;
    }
    // 0 means "Return all".
    if (is_numeric($input['top_n'] ?? NULL)) {
      $imported['top_n'] = max(0, (int) $input['top_n']);
    }
    return $imported;
  }

  /**
   * {@inheritdoc}
   */
  protected function importFormKeys(array $input): array {
    // The "Return all" checkbox shows a top_n of 0.
    return [...parent::importFormKeys($input), 'return_all'];
  }

}
