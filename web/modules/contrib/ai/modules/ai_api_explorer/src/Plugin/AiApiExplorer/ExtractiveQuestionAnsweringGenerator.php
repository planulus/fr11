<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringInput;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringItem;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\ExplorerUi;

/**
 * Finds the words in a passage that answer a question.
 */
#[AiApiExplorer(
  id: 'extractive_question_answering_generator',
  title: new TranslatableMarkup('Extractive Question Answering Explorer'),
  description: new TranslatableMarkup('Ask a question and get the exact words from a passage that answer it.'),
  operation_types: ['extractive_question_answering'],
)]
final class ExtractiveQuestionAnsweringGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'extractive-qa-results';

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);

    $form['setup']['question'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Question'),
      '#default_value' => $defaults['question'] ?? '',
      '#maxlength' => 512,
      '#required' => TRUE,
    ];
    $form['setup']['context'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Passage to search'),
      '#placeholder' => $this->t('Paste the text that contains the answer.'),
      '#description' => $this->t('The answer is always copied word for word from this passage.'),
      '#default_value' => $defaults['context'] ?? '',
      '#rows' => 9,
      '#required' => TRUE,
    ];
    $form['setup']['provider'] = $this->providerElement('extractive_question_answering', $defaults['provider'] ?? NULL);
    $form['setup']['actions']['run'] = $this->runButton($this->t('Find the answer'), self::RESULTS, $this->t('Finding the answer'));
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.extractive_question_answering';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Answers show up here, newest first.'));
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
    $question = (string) $form_state->getValue('question');
    $context = (string) $form_state->getValue('context');
    $provider_value = (array) $form_state->getValue('provider');

    $this->executeRun($form_state, [
      'label' => Unicode::truncate($question, 255, TRUE, TRUE),
      'input' => [
        'question' => $question,
        'context' => $context,
        'provider' => $provider_value,
      ],
    ], function (ExplorerRunInterface $run) use ($question, $context, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'extractive_question_answering');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $input = new ExtractiveQuestionAnsweringInput($question, $context);
      $output = $provider->extractiveQuestionAnswering($input, $model_id, ['ai_api_explorer']);

      $answers = [];
      foreach ($output->getNormalized() as $item) {
        if ($item instanceof ExtractiveQuestionAnsweringItem && trim($item->getAnswer()) !== '') {
          $answers[] = [
            'answer' => $item->getAnswer(),
            'score' => $item->getScore(),
            'start' => $item->getStart(),
            'end' => $item->getEnd(),
          ];
        }
      }
      // Best first; answers without a score go last.
      usort($answers, fn (array $a, array $b): int => ($b['score'] ?? -INF) <=> ($a['score'] ?? -INF));
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => ['answers' => $answers],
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
    return (string) ($run->getInput()['question'] ?? '') ?: $run->label();
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    return $this->t('Question');
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $passage = (string) ($run->getInput()['context'] ?? '');
    $answers = array_values(array_filter((array) ($run->getOutput()['answers'] ?? []), 'is_array'));

    if (!$answers) {
      return [
        'notice' => ExplorerUi::notice($this->t('No answer found'), $this->t('The model found nothing in the passage that answers the question.'), 'info'),
        'passage' => $this->passageElement($passage, NULL),
      ];
    }

    $best = $answers[0];
    $best_span = $this->locateAnswer($passage, $best);
    $build = [
      '#type' => 'container',
      '#attributes' => ['data-aie-eqa' => ''],
      'answer' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-extractive_question_answering__answer']],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => Html::escape((string) $best['answer']),
          '#attributes' => ['class' => ['aie-extractive_question_answering__best']],
        ],
        'score' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $this->t('Score <b>@score</b>', ['@score' => $this->formatScore($best['score'] ?? NULL)]),
          '#attributes' => ['class' => ['aie-extractive_question_answering__score']],
        ],
      ],
      'passage' => $this->passageElement($passage, $best_span),
    ];

    // The candidates only help when there is more than one to compare.
    if (count($answers) > 1) {
      $title_id = 'aie-run-' . $run->uuid() . '-answers';
      $build['title'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Answers the model found'),
        '#attributes' => ['class' => ['aie-subtitle'], 'id' => $title_id],
      ];
      $build['candidates'] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['aie-extractive_question_answering__candidates'],
          'role' => 'group',
          'aria-labelledby' => $title_id,
        ],
      ];
      foreach ($answers as $index => $answer) {
        $span = $index === 0 ? $best_span : $this->locateAnswer($passage, $answer);
        $build['candidates'][$index] = $this->candidateButton($passage, $answer, $span, $index === 0);
      }
    }

    $build['foot'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-bars__foot']],
      'range' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $this->rangeText($best_span),
        '#attributes' => [
          'data-aie-eqa-range' => '',
          'aria-live' => 'polite',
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
    return (new CodeExample())
      ->use(ExtractiveQuestionAnsweringInput::class)
      ->provider($run->getProvider(), $this->runProviderConfiguration($run))
      ->line('$passage = @0;', (string) ($input['context'] ?? ''))
      ->line('$input = new ExtractiveQuestionAnsweringInput(@0, $passage);', (string) ($input['question'] ?? ''))
      ->line('$output = $provider->extractiveQuestionAnswering($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Sort by score in case the provider does not.')
      ->line('$answers = $output->getNormalized();')
      ->line('usort($answers, fn ($a, $b) => $b->getScore() <=> $a->getScore());')
      ->line('$best = $answers[0] ?? NULL;')
      ->comment('The words of the passage that answer the question. getStart() and getEnd() say where they sit, but a provider may leave them out.')
      ->line('$found = $best?->getAnswer();')
      ->render();
  }

  /**
   * Builds the passage with an answer highlighted.
   *
   * @param string $passage
   *   The passage.
   * @param array|null $span
   *   The start and end of the answer in characters, or NULL for none.
   *
   * @return array
   *   The render array.
   */
  protected function passageElement(string $passage, ?array $span): array {
    if ($span === NULL) {
      $markup = Html::escape($this->displayText($passage));
    }
    else {
      [$start, $end] = $span;
      $markup = Html::escape($this->displayText(mb_substr($passage, 0, $start)))
        . '<mark>' . Html::escape($this->displayText(mb_substr($passage, $start, $end - $start))) . '</mark>'
        . Html::escape($this->displayText(mb_substr($passage, $end)));
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => Markup::create($markup),
      '#attributes' => [
        'class' => ['aie-box', 'aie-extractive_question_answering__passage'],
        'data-aie-eqa-passage' => '',
      ],
    ];
  }

  /**
   * Builds the button that shows where a candidate sits in the passage.
   *
   * @param string $passage
   *   The passage.
   * @param array $answer
   *   The stored answer.
   * @param array|null $span
   *   The start and end of the answer in characters, or NULL when not found.
   * @param bool $pressed
   *   Whether this is the answer the passage shows.
   *
   * @return array
   *   The render array.
   */
  protected function candidateButton(string $passage, array $answer, ?array $span, bool $pressed): array {
    $score = $answer['score'] ?? NULL;
    $width = is_numeric($score) ? round(max(0.0, min(1.0, (float) $score)) * 100, 1) : 0;
    $attributes = [
      'type' => 'button',
      'class' => ['aie-extractive_question_answering__candidate'],
      'aria-pressed' => $pressed ? 'true' : 'false',
      'data-aie-eqa-pick' => '',
      'data-range' => (string) $this->rangeText($span),
    ];
    // The browser shows the passage with plain line breaks, so the offsets
    // the script uses count those, not the submitted CR LF pairs.
    if ($span !== NULL) {
      $attributes['data-start'] = (string) mb_strlen($this->displayText(mb_substr($passage, 0, $span[0])));
      $attributes['data-end'] = (string) ((int) $attributes['data-start'] + mb_strlen($this->displayText(mb_substr($passage, $span[0], $span[1] - $span[0]))));
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => Markup::create(
        '<span class="aie-extractive_question_answering__candidate-text">' . Html::escape((string) ($answer['answer'] ?? '')) . '</span>'
        . '<span class="aie-bar__track" aria-hidden="true"><span class="aie-bar__fill" style="width: ' . $width . '%"></span></span>'
        . '<span class="aie-bar__value"><span class="aie-sr">' . Html::escape((string) $this->t('Score')) . ' </span>' . Html::escape($this->formatScore($score)) . '</span>'
      ),
      '#attributes' => $attributes,
    ];
  }

  /**
   * Finds where an answer sits in the passage, in characters.
   *
   * Offsets should count characters, but some providers count bytes or leave
   * them out. The answer text decides: the offsets count as characters, or
   * as bytes, when the answer is there; otherwise the answer is looked up.
   *
   * @param string $passage
   *   The passage.
   * @param array $answer
   *   The stored answer, with the answer text and the start and end offsets.
   *
   * @return array|null
   *   The start and end in characters, or NULL when it is not in the passage.
   */
  protected function locateAnswer(string $passage, array $answer): ?array {
    $text = trim((string) ($answer['answer'] ?? ''));
    $start = $answer['start'] ?? NULL;
    $end = $answer['end'] ?? NULL;
    $offsets = is_int($start) && is_int($end) && $start >= 0 && $end > $start;
    $length = mb_strlen($passage);

    if ($offsets && $end <= $length && trim(mb_substr($passage, $start, $end - $start)) === $text) {
      return [$start, $end];
    }
    if ($offsets && $end <= strlen($passage) && mb_check_encoding($text, 'UTF-8')) {
      $bytes = substr($passage, $start, $end - $start);
      if (trim($bytes) === $text && mb_check_encoding($bytes, 'UTF-8')) {
        $char_start = mb_strlen(substr($passage, 0, $start));
        return [$char_start, $char_start + mb_strlen($bytes)];
      }
    }
    if ($text !== '') {
      $position = mb_strpos($passage, $text);
      if ($position === FALSE) {
        $position = mb_stripos($passage, $text);
      }
      if ($position !== FALSE) {
        return [$position, $position + mb_strlen($text)];
      }
    }
    // A provider may tidy the answer text; trust offsets that fit.
    return $offsets && $end <= $length ? [$start, $end] : NULL;
  }

  /**
   * Returns text as the browser shows it, with plain line breaks.
   */
  protected function displayText(string $text): string {
    return str_replace(["\r\n", "\r"], "\n", $text);
  }

  /**
   * Returns where an answer sits, for people.
   *
   * @param array|null $span
   *   The start and end in characters, or NULL.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The text.
   */
  protected function rangeText(?array $span): TranslatableMarkup {
    if ($span === NULL) {
      return $this->t('Not found in the passage');
    }
    return $this->t('Characters @start–@end of the passage', ['@start' => $span[0], '@end' => $span[1]]);
  }

  /**
   * Formats a score with two decimals, or a dash when there is none.
   */
  protected function formatScore(mixed $score): string {
    return is_numeric($score) ? number_format((float) $score, 2) : '–';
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
    return $this->t('Open a question from a file made with Export JSON, or paste JSON with the question and the context.');
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    $question = self::importText($input['question'] ?? '');
    $context = self::importText($input['context'] ?? '');
    if ($question === '' && $context === '') {
      return [];
    }
    return ['question' => $question, 'context' => $context];
  }

}
