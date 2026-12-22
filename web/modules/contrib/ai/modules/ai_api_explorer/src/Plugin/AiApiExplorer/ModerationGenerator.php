<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\Moderation\ModerationInput;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;

/**
 * Checks text against the safety categories of a provider.
 */
#[AiApiExplorer(
  id: 'moderation_generator',
  title: new TranslatableMarkup('Moderation Explorer'),
  description: new TranslatableMarkup("Check text against a provider's safety categories and see how close each category came."),
  operation_types: ['moderation'],
)]
final class ModerationGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'moderation-results';

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);

    $form['setup']['text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Text to check'),
      '#placeholder' => $this->t('Paste a comment, a message or any text a user could submit.'),
      '#default_value' => $defaults['text'] ?? (string) $this->getRequest()->query->get('input', ''),
      '#rows' => 6,
      '#required' => TRUE,
    ];
    $form['setup']['provider'] = $this->providerElement('moderation', $defaults['provider'] ?? NULL);
    $form['setup']['reading'] = ExplorerUi::sectionTitle($this->t('How to read the result'));
    $form['setup']['reading_text'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('The provider decides whether the text is flagged, using its own limit per category. The scores show how close each category came. Red bars are the categories the provider flagged.'),
      '#attributes' => ['class' => ['aie-moderation__hint']],
    ];
    $form['setup']['actions']['run'] = $this->runButton($this->t('Check text'), self::RESULTS, $this->t('Checking'));

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Checks show up here, newest first.'));
    $runs = $this->runManager()->getRuns($this->getPluginId(), $form_state);
    if ($runs) {
      $flagged = count(array_filter($runs, fn (ExplorerRunInterface $run) => !empty($run->getOutput()['flagged'])));
      $form['results']['head']['count']['#value'] = $this->t('@checks · @flagged flagged', [
        '@checks' => $this->formatPlural(count($runs), '1 check', '@count checks'),
        '@flagged' => $flagged,
      ]);
    }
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
    $provider_value = (array) $form_state->getValue('provider');

    $this->executeRun($form_state, [
      'label' => Unicode::truncate($text, 200, TRUE, TRUE),
      'input' => [
        'text' => $text,
        'provider' => $provider_value,
      ],
    ], function (ExplorerRunInterface $run) use ($text, $provider_value): array {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'moderation');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $output = $provider->moderation(new ModerationInput($text), $model_id, ['ai_api_explorer']);
      $response = $output->getNormalized();
      // Arrays only, so objects such as translated messages store as text.
      $information = Json::decode(Json::encode($response->getInformation())) ?: [];
      [$scores, $flags] = $this->findScores($information, $output->getRawOutput());
      $result = [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'flagged' => (bool) $response->isFlagged(),
          'scores' => $scores,
          'flags' => $flags,
          'message' => (string) $response->getMessage(),
          // Without scores, what the provider returned is all there is to show.
          'details' => $scores ? [] : $information,
        ],
      ];
      $usage = method_exists($output, 'getTokenUsage') ? $output->getTokenUsage() : NULL;
      if ($usage instanceof TokenUsageDto && $usage->input !== NULL && $usage->output !== NULL) {
        $result['usage'] = ['input' => $usage->input, 'output' => $usage->output];
      }
      return $result;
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
   *
   * The verdict takes the place of the title, so it reads first.
   */
  protected function buildRunCard(ExplorerRunInterface $run): array {
    $card = parent::buildRunCard($run);
    if ($run->getStatus() !== ExplorerRunStatus::Error) {
      $card['#title'] = $this->buildVerdict($run);
    }
    return $card;
  }

  /**
   * Builds the verdict of a run: Flagged or Not flagged, and the top score.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   The render array.
   */
  protected function buildVerdict(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $flagged = !empty($output['flagged']);
    $scores = (array) ($output['scores'] ?? []);
    if ($scores) {
      $category = (string) array_key_first($scores);
      $note = $this->t('Highest: @category @score', [
        '@category' => $this->categoryLabel($category),
        '@score' => $this->formatScore((float) $scores[$category]),
      ]);
    }
    else {
      $note = $this->t('No scores per category');
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => [
        'class' => [
          'aie-moderation__verdict',
          $flagged ? 'aie-moderation__verdict--flagged' : 'aie-moderation__verdict--clean',
        ],
      ],
      'status' => ExplorerUi::status($flagged ? $this->t('Flagged') : $this->t('Not flagged'), $flagged ? 'error' : 'ok'),
      'note' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $note,
        '#attributes' => ['class' => ['aie-moderation__note']],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $output = $run->getOutput();
    $build['text'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['aie-quote']],
      'text' => ['#plain_text' => (string) ($input['text'] ?? '')],
    ];
    if (($output['message'] ?? '') !== '') {
      $build['message'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['aie-moderation__message']],
        'text' => ['#plain_text' => (string) $output['message']],
      ];
    }

    $scores = (array) ($output['scores'] ?? []);
    if (!$scores) {
      $build['none'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The provider returned no scores per category.'),
        '#attributes' => ['class' => ['aie-moderation__hint']],
      ];
      $details = (array) ($output['details'] ?? []);
      if ($details) {
        $build['details'] = ExplorerUi::keyValue(array_map(fn ($value) => is_scalar($value) ? (string) $value : Json::encode($value), $details));
      }
      return $build;
    }

    $items = [];
    $flags = (array) ($output['flags'] ?? []);
    foreach ($scores as $category => $score) {
      $items[] = [
        'label' => $this->categoryLabel((string) $category),
        'value' => (float) $score,
        'display' => $this->formatScore((float) $score),
        'top' => !$items && !empty($output['flagged']),
        'danger' => !empty($flags[$category]),
      ];
    }
    // Every category shows, highest first; flagged ones are red.
    $build['scores'] = ExplorerUi::bars($items);
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $config = $this->runProviderConfiguration($run);
    return (new CodeExample())
      ->use(ModerationInput::class)
      ->provider($run->getProvider(), $config)
      ->line('$input = new ModerationInput(@0);', (string) ($input['text'] ?? ''))
      ->line('$output = $provider->moderation($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->line('$result = $output->getNormalized();')
      ->line('if ($result->isFlagged()) {')
      ->line('  // What comes back differs per provider, such as a score per category.')
      ->line('  $information = $result->getInformation();')
      ->line('}')
      ->render();
  }

  /**
   * Finds the score per category in what a provider returned.
   *
   * OpenAI and compatible providers return the scores keyed by category and
   * flag categories in the raw response. Others nest each category under
   * "categories" with a probability or score and their own flag.
   *
   * @param array $information
   *   The information of the moderation response.
   * @param mixed $raw
   *   The raw response of the provider.
   *
   * @return array
   *   Scores between 0 and 1 keyed by category, highest first, and whether
   *   the provider flagged each category, where it says so.
   */
  protected function findScores(array $information, mixed $raw): array {
    $scores = [];
    $flags = [];
    $categories = is_array($information['categories'] ?? NULL) ? $information['categories'] : $information;
    foreach ($categories as $category => $value) {
      if (is_array($value)) {
        if (isset($value['flagged']) && is_bool($value['flagged'])) {
          $flags[$category] = $value['flagged'];
        }
        $value = $value['probability'] ?? $value['score'] ?? NULL;
      }
      if ((is_int($value) || is_float($value)) && $value >= 0 && $value <= 1) {
        $scores[(string) $category] = (float) $value;
      }
    }
    $raw_flags = is_array($raw) ? ($raw['results'][0]['categories'] ?? NULL) : NULL;
    foreach (is_array($raw_flags) ? $raw_flags : [] as $category => $flag) {
      if (is_bool($flag) && isset($scores[$category])) {
        $flags[$category] = $flag;
      }
    }
    arsort($scores);
    return [$scores, array_intersect_key(array_filter($flags), $scores)];
  }

  /**
   * Returns a category for people, such as "Harassment, threatening".
   */
  protected function categoryLabel(string $category): string {
    $label = str_replace(['/', '_'], [', ', ' '], $category);
    return Unicode::ucfirst($label);
  }

  /**
   * Returns a score with three decimals, or "<0.001" for tiny ones.
   */
  protected function formatScore(float $score): string {
    return $score > 0 && $score < 0.001 ? '<0.001' : number_format($score, 3);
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
    return $this->t('Open a check from a file made with Export JSON, or paste JSON with the text to check.');
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    $text = self::importText($input['text'] ?? '');
    return $text === '' ? [] : ['text' => $text];
  }

}
