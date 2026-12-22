<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringInput;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringInterface;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringItem;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringOutput;

/**
 * Answers a question with the sentences of the passage.
 *
 * Each sentence is a candidate, scored by the words it shares with the
 * question. The best three come back in passage order, not by score, with
 * offsets in characters. The question "fail" throws, "empty" finds nothing
 * and "no offsets" leaves the offsets out.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_extractive_qa',
  label: new TranslatableMarkup('Test reader'),
)]
final class TestExtractiveQaProvider extends AiProviderClientBase implements ExtractiveQuestionAnsweringInterface {

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    return $this->configFactory->get('system.site');
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return ['sentences' => 'Sentences'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'extractive_question_answering';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['extractive_question_answering'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function extractiveQuestionAnswering(string|ExtractiveQuestionAnsweringInput $input, string $model_id, array $tags = []): ExtractiveQuestionAnsweringOutput {
    $question = $input instanceof ExtractiveQuestionAnsweringInput ? $input->getQuestion() : $input;
    $passage = $input instanceof ExtractiveQuestionAnsweringInput ? $input->getContext() : '';
    if ($question === 'fail') {
      throw new \RuntimeException('The test reader failed.');
    }
    if ($question === 'empty') {
      return new ExtractiveQuestionAnsweringOutput([], [], []);
    }

    $asked = $this->words($question);
    $candidates = [];
    preg_match_all('/[^.!?]+[.!?]*/u', $passage, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as [$text, $byte_offset]) {
      $answer = trim($text);
      if ($answer === '') {
        continue;
      }
      $start = mb_strlen(substr($passage, 0, $byte_offset + strlen($text) - strlen(ltrim($text))));
      $candidates[] = [
        'answer' => $answer,
        'weight' => 1 + count(array_intersect($asked, $this->words($answer))),
        'start' => $start,
        'end' => $start + mb_strlen($answer),
      ];
    }

    // Keep the best three, in passage order.
    $best = $candidates;
    uasort($best, fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);
    $best = array_slice($best, 0, 3, TRUE);
    ksort($best);
    $total = array_sum(array_column($best, 'weight'));

    $items = [];
    $raw = [];
    foreach ($best as $candidate) {
      $score = round($candidate['weight'] / $total, 2);
      $start = $question === 'no offsets' ? NULL : $candidate['start'];
      $end = $question === 'no offsets' ? NULL : $candidate['end'];
      $items[] = new ExtractiveQuestionAnsweringItem($candidate['answer'], $score, $start, $end);
      $raw[] = ['answer' => $candidate['answer'], 'score' => $score, 'start' => $start, 'end' => $end];
    }
    return new ExtractiveQuestionAnsweringOutput($items, $raw, []);
  }

  /**
   * Returns the distinct lowercase words of a text.
   *
   * @param string $text
   *   The text.
   *
   * @return string[]
   *   The words.
   */
  private function words(string $text): array {
    preg_match_all('/\w+/u', mb_strtolower($text), $matches);
    return array_values(array_unique($matches[0]));
  }

}
