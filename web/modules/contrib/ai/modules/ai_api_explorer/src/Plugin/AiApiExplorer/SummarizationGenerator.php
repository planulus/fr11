<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\Summarization\SummarizationInput;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;

/**
 * Summarizes text, optionally steered by instructions.
 */
#[AiApiExplorer(
  id: 'summarize_generator',
  title: new TranslatableMarkup('Summarize Text Explorer'),
  description: new TranslatableMarkup('Turn long text into a short summary and steer it with optional instructions.'),
  operation_types: ['summarize'],
)]
final class SummarizationGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'summarize-results';

  /**
   * The ID of the hint below the instructions.
   */
  private const HINT = 'aie-summarize-hint';

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $instructions = (string) ($defaults['instructions'] ?? '');

    $form['setup']['text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Text to summarize'),
      '#placeholder' => $this->t('Paste an article, a page or a long message.'),
      '#default_value' => $defaults['text'] ?? (string) $this->getRequest()->query->get('input', ''),
      '#rows' => 9,
      '#required' => TRUE,
    ];
    $form['setup']['instructions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Instructions (optional)'),
      '#placeholder' => $this->t('For example: three bullet points for a newsletter.'),
      '#default_value' => $instructions,
      '#rows' => 2,
      '#attributes' => ['aria-describedby' => self::HINT],
    ];
    // The presets only fill the instructions, so they need JavaScript.
    $form['setup']['presets'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-summarize__presets'],
        'role' => 'group',
        'aria-label' => (string) $this->t('Instruction presets'),
        'data-aie-summarize-presets' => '',
        'hidden' => 'hidden',
      ],
      'label' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $this->t('Try:'),
        '#attributes' => ['aria-hidden' => 'true'],
      ],
    ];
    foreach ($this->presets() as $key => $preset) {
      $form['setup']['presets'][$key] = [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => $preset['label'],
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-btn', 'aie-btn--sm'],
          'data-aie-summarize-preset' => (string) $preset['instructions'],
          'aria-pressed' => trim($instructions) === (string) $preset['instructions'] ? 'true' : 'false',
          'title' => (string) $preset['instructions'],
        ],
      ];
    }
    $form['setup']['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Some models ignore instructions and always write the same kind of summary.'),
      '#attributes' => [
        'id' => self::HINT,
        'class' => ['aie-summarize__hint'],
      ],
    ];
    $form['setup']['provider'] = $this->providerElement('summarize', $defaults['provider'] ?? NULL);
    $form['setup']['actions']['run'] = $this->runButton($this->t('Summarize'), self::RESULTS, $this->t('Summarizing'));
    $form['setup']['foot'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Each run counts against your provider usage.'),
      '#attributes' => ['class' => ['aie-summarize__usage']],
      '#weight' => 1001,
    ];

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Summaries show up here with their instructions, newest first.'));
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
    $instructions = trim((string) $form_state->getValue('instructions'));
    $provider_value = (array) $form_state->getValue('provider');

    $this->executeRun($form_state, [
      // The label column is short; the full text stays in the input.
      'label' => Unicode::truncate(trim($text), 120, TRUE, TRUE),
      'input' => [
        'text' => $text,
        'instructions' => $instructions,
        'provider' => $provider_value,
      ],
    ], function (ExplorerRunInterface $run) use ($text, $instructions, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'summarize');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $input = new SummarizationInput($text, $instructions !== '' ? $instructions : NULL);
      $summary = $provider->summarize($input, $model_id, ['ai_api_explorer'])->getNormalized();
      if (trim($summary) === '') {
        // The run card shows this message to the user, so it is translated.
        $message = (string) $this->t('The provider returned no summary.');
        throw new \RuntimeException($message);
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => ['text' => $summary],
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
    $instructions = (string) ($run->getInput()['instructions'] ?? '');
    return $instructions !== '' ? $instructions : $this->t('<span class="aie-summarize__none">No instructions</span>');
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $instructions = (string) ($run->getInput()['instructions'] ?? '');
    if ($instructions === '') {
      return $this->t('Default');
    }
    foreach ($this->presets() as $preset) {
      if ($instructions === (string) $preset['instructions']) {
        return $preset['label'];
      }
    }
    return $this->t('Custom');
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    $summary = (string) ($run->getOutput()['text'] ?? '');
    $actions = [];
    if ($run->getStatus() !== ExplorerRunStatus::Error && $summary !== '') {
      $actions['copy'] = ExplorerUi::copyButton($this->t('Copy the summary'), NULL, $summary);
    }
    return $actions + parent::runActions($run);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $source = (string) ($run->getInput()['text'] ?? '');
    $summary = (string) ($run->getOutput()['text'] ?? '');
    $build = [
      'summary' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        // Escaped, so markup in the summary shows as text.
        '#value' => Html::escape($summary),
        '#attributes' => ['class' => ['aie-output', 'aie-summarize__text']],
      ],
    ];
    $build['length'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-summarize__length']],
    ] + $this->buildLength($source, $summary);
    return $build;
  }

  /**
   * Builds the comparison of the summary length with the source length.
   *
   * @param string $source
   *   The text that was summarized.
   * @param string $summary
   *   The summary.
   *
   * @return array
   *   Length bars and stats, compared by words, or by characters for text
   *   without spaces between words, such as Chinese.
   */
  protected function buildLength(string $source, string $summary): array {
    $words = [$this->countWords($source), $this->countWords($summary)];
    $characters = [mb_strlen(trim($source)), mb_strlen(trim($summary))];
    // Text written without spaces between words has few, very long "words".
    $by_words = $words[0] > 1 && $characters[0] / $words[0] <= 20;
    [$in, $out] = $by_words ? $words : $characters;
    $longest = max($in, $out, 1);
    $display = fn (int $count) => $by_words
      ? $this->formatPlural($count, '1 word', '@count words')
      : $this->formatPlural($count, '1 character', '@count characters');

    if ($in === 0 || $in === $out) {
      $change = $this->t('Same length');
    }
    elseif ($out < $in) {
      $change = $this->t('<b>@percent%</b> shorter', ['@percent' => (int) round((1 - $out / $in) * 100)]);
    }
    else {
      $change = $this->t('<b>@percent%</b> longer', ['@percent' => (int) round(($out / $in - 1) * 100)]);
    }
    return [
      'bars' => ExplorerUi::bars([
        ['label' => $this->t('Original'), 'value' => $in / $longest, 'display' => $display($in)],
        ['label' => $this->t('Summary'), 'value' => $out / $longest, 'display' => $display($out), 'top' => TRUE],
      ]),
      'stats' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-stats']],
        'change' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $change,
        ],
        'characters' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $this->t('<b>@in → @out</b> characters', ['@in' => $characters[0], '@out' => $characters[1]]),
        ],
      ],
    ];
  }

  /**
   * Counts the words of a text: runs of non-space with a letter or digit.
   *
   * Bullets and dashes on their own do not count.
   */
  protected function countWords(string $text): int {
    return (int) preg_match_all('/\S*[\p{L}\p{N}]\S*/u', $text);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $instructions = (string) ($input['instructions'] ?? '');
    $code = (new CodeExample())
      ->use(SummarizationInput::class)
      ->comment('The text to summarize, such as an article or a page.')
      ->line('$text = @0;', (string) ($input['text'] ?? ''));
    if ($instructions !== '') {
      $code->comment('Instructions are optional, and some models ignore them.')
        ->line('$input = new SummarizationInput($text, @0);', $instructions);
    }
    else {
      $code->line('$input = new SummarizationInput($text);');
    }
    return $code
      ->blank()
      ->provider($run->getProvider(), $this->runProviderConfiguration($run))
      ->line('$output = $provider->summarize($input, @0, @1);', $run->getModel(), ['my_module'])
      ->line('$summary = $output->getNormalized();')
      ->render();
  }

  /**
   * Returns the instruction presets.
   *
   * @return array
   *   Presets keyed by ID, each with a label and the instructions.
   */
  protected function presets(): array {
    return [
      'sentence' => [
        'label' => $this->t('One sentence'),
        'instructions' => $this->t('Summarize in one sentence.'),
      ],
      'bullets' => [
        'label' => $this->t('3 bullet points'),
        'instructions' => $this->t('Summarize in 3 bullet points.'),
      ],
      'newsletter' => [
        'label' => $this->t('For a newsletter'),
        'instructions' => $this->t('Write a short summary for a newsletter.'),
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
    return $this->t('Open a summary from a file made with Export JSON, or paste JSON with the text and the instructions.');
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    $text = self::importText($input['text'] ?? '');
    if ($text === '') {
      return [];
    }
    return [
      'text' => $text,
      'instructions' => self::importText($input['instructions'] ?? ''),
    ];
  }

}
