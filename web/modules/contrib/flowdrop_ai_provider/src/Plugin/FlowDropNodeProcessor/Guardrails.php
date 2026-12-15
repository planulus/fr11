<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\Guardrail\AiGuardrailInterface;
use Drupal\ai\Guardrail\AiGuardrailRepository;
use Drupal\ai\Guardrail\NonDeterministicGuardrailInterface;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\Result\RewriteInputResult;
use Drupal\ai\Guardrail\Result\RewriteOutputResult;
use Drupal\ai\Guardrail\Result\StopResult;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Guardrail\Result\GuardrailResultInterface;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Applies AI guardrail sets to text content within FlowDrop workflows.
 *
 * Runs configured guardrail plugins (regexp filters, topic restrictions, etc.)
 * against text flowing through the workflow. Can be placed before AI nodes to
 * validate input or after them to validate output.
 */
#[FlowDropNodeProcessor(
  id: "guardrails",
  label: new TranslatableMarkup("AI Guardrails"),
  description: "Apply AI guardrail checks to text content",
  version: "1.0.0",
)]
final class Guardrails extends AbstractFlowDropNodeProcessor {

  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    protected readonly AiGuardrailRepository $guardrailRepository,
    protected readonly AiProviderPluginManager $aiProviderManager,
    protected readonly LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get(AiGuardrailRepository::class),
      $container->get('ai.provider'),
      $container->get(LoggerChannelFactoryInterface::class)->get('flowdrop_ai_provider'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @throws \InvalidArgumentException
   *   When the configured guardrail set ID does not exist.
   */
  public function process(ParameterBagInterface $params): array {
    $text = $params->getString('text');
    $guardrail_set_id = $params->getString('guardrail_set');
    $mode = $params->getString('mode', 'input');

    if (empty($text)) {
      return $this->buildOutput(TRUE, $text, 0.0, '', []);
    }

    $guardrail_set = $this->guardrailRepository->getGuardrailSetById($guardrail_set_id);
    if ($guardrail_set === NULL) {
      throw new \InvalidArgumentException("Guardrail set '{$guardrail_set_id}' not found. Create one at /admin/config/ai/guardrails/guardrail-sets.");
    }

    $guardrails = match ($mode) {
      'output' => $guardrail_set->getPostGenerateGuardrails(),
      default => $guardrail_set->getPreGenerateGuardrails(),
    };

    if (empty($guardrails)) {
      return $this->buildOutput(TRUE, $text, 0.0, '', []);
    }

    $stop_threshold = $guardrail_set->getStopThreshold();

    return match ($mode) {
      'output' => $this->applyOutputGuardrails($text, $guardrails, $stop_threshold),
      default => $this->applyInputGuardrails($text, $guardrails, $stop_threshold),
    };
  }

  /**
   * Applies pre-generate guardrails to input text.
   *
   * @param string $text
   *   The text to check.
   * @param \Drupal\ai\Guardrail\AiGuardrailInterface[] $guardrails
   *   The guardrail plugins to apply.
   * @param float $stop_threshold
   *   The aggregated score threshold for stopping.
   *
   * @return array
   *   The output array.
   */
  private function applyInputGuardrails(string $text, array $guardrails, float $stop_threshold): array {
    $input = new ChatInput([new ChatMessage('user', $text)]);

    return $this->runGuardrails(
      $text,
      $guardrails,
      $stop_threshold,
      fn(AiGuardrailInterface $g) => $g->processInput($input),
      function (string $rewritten) use (&$input): void {
        $input = new ChatInput([new ChatMessage('user', $rewritten)]);
      },
      RewriteInputResult::class,
    );
  }

  /**
   * Applies post-generate guardrails to output text.
   *
   * @param string $text
   *   The text to check.
   * @param \Drupal\ai\Guardrail\AiGuardrailInterface[] $guardrails
   *   The guardrail plugins to apply.
   * @param float $stop_threshold
   *   The aggregated score threshold for stopping.
   *
   * @return array
   *   The output array.
   */
  private function applyOutputGuardrails(string $text, array $guardrails, float $stop_threshold): array {
    $output = new ChatOutput(
      new ChatMessage('assistant', $text),
      $text,
      [],
    );

    return $this->runGuardrails(
      $text,
      $guardrails,
      $stop_threshold,
      fn(AiGuardrailInterface $g) => $g->processOutput($output),
      function (string $rewritten) use (&$output): void {
        $output = new ChatOutput(
          new ChatMessage('assistant', $rewritten),
          $rewritten,
          [],
        );
      },
      RewriteOutputResult::class,
    );
  }

  /**
   * Runs guardrails and accumulates results.
   *
   * @param string $text
   *   The original text.
   * @param \Drupal\ai\Guardrail\AiGuardrailInterface[] $guardrails
   *   The guardrail plugins to apply.
   * @param float $stop_threshold
   *   The aggregated score threshold for stopping.
   * @param callable $processCallable
   *   Callable that processes a single guardrail and returns a result.
   * @param callable $rewriteCallback
   *   Called with the rewritten text when a rewrite result is encountered.
   * @param string $rewriteResultClass
   *   The rewrite result class to check for (RewriteInputResult or
   *   RewriteOutputResult).
   *
   * @return array
   *   The output array.
   */
  private function runGuardrails(
    string $text,
    array $guardrails,
    float $stop_threshold,
    callable $processCallable,
    callable $rewriteCallback,
    string $rewriteResultClass,
  ): array {
    $aggregated_score = 0.0;
    $violation_messages = [];
    $results = [];
    $current_text = $text;

    foreach ($guardrails as $guardrail) {
      try {
        $this->injectProviderIfNeeded($guardrail);
        $result = $processCallable($guardrail);
      }
      catch (\Exception $e) {
        $this->logger->error('Guardrail "@label" failed: @message', [
          '@label' => $guardrail->label(),
          '@message' => $e->getMessage(),
        ]);
        continue;
      }
      $results[] = $this->serializeResult($result, $guardrail);

      if ($result instanceof PassResult) {
        continue;
      }

      if ($result instanceof StopResult) {
        $aggregated_score += $result->getScore();
        $violation_messages[] = $result->getMessage();

        if ($aggregated_score >= $stop_threshold) {
          return $this->buildOutput(
            FALSE,
            $current_text,
            $aggregated_score,
            implode(' ', $violation_messages),
            $results,
          );
        }
      }

      if ($result instanceof $rewriteResultClass) {
        $current_text = $result->getMessage();
        $rewriteCallback($current_text);
      }
    }

    return $this->buildOutput(
      TRUE,
      $current_text,
      $aggregated_score,
      implode(' ', $violation_messages),
      $results,
    );
  }

  /**
   * Injects the AI provider manager into non-deterministic guardrails.
   *
   * @param \Drupal\ai\Guardrail\AiGuardrailInterface $guardrail
   *   The guardrail plugin.
   */
  private function injectProviderIfNeeded(AiGuardrailInterface $guardrail): void {
    if ($guardrail instanceof NonDeterministicGuardrailInterface) {
      $guardrail->setAiPluginManager($this->aiProviderManager);
    }
  }

  /**
   * Serializes a guardrail result to an array.
   *
   * @param \Drupal\ai\Guardrail\Result\GuardrailResultInterface $result
   *   The guardrail result.
   * @param \Drupal\ai\Guardrail\AiGuardrailInterface $guardrail
   *   The guardrail plugin.
   *
   * @return array
   *   The serialized result.
   */
  private function serializeResult(GuardrailResultInterface $result, AiGuardrailInterface $guardrail): array {
    $entry = [
      'guardrail' => $guardrail->label(),
      'type' => match (TRUE) {
        $result instanceof StopResult => 'stop',
        $result instanceof RewriteInputResult => 'rewrite_input',
        $result instanceof RewriteOutputResult => 'rewrite_output',
        default => 'pass',
      },
      'message' => $result->getMessage(),
    ];

    if ($result instanceof StopResult) {
      $entry['score'] = $result->getScore();
    }

    return $entry;
  }

  /**
   * Builds the standardized output array.
   *
   * @param bool $passed
   *   Whether all guardrails passed.
   * @param string $text
   *   The (possibly rewritten) text.
   * @param float $stop_score
   *   The aggregated stop score.
   * @param string $violation_message
   *   Combined violation messages.
   * @param array $results
   *   Per-guardrail result details.
   *
   * @return array
   *   The output array.
   */
  private function buildOutput(bool $passed, string $text, float $stop_score, string $violation_message, array $results): array {
    $output = [
      'passed' => $passed,
      'text' => $text,
      'stop_score' => $stop_score,
      'violation_message' => $violation_message,
      'results' => $results,
    ];

    if (!$passed) {
      $output['status'] = 'error';
      $output['status_message'] = $violation_message;
    }

    return $output;
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    $errors = [];

    if (empty($params['guardrail_set'])) {
      $errors[] = 'A guardrail set must be selected';
    }
    else {
      $set = $this->guardrailRepository->getGuardrailSetById($params['guardrail_set']);
      if ($set === NULL) {
        $errors[] = "Guardrail set '{$params['guardrail_set']}' not found";
      }
    }

    $mode = $params['mode'] ?? 'input';
    if (!in_array($mode, ['input', 'output'], TRUE)) {
      $errors[] = "Mode must be 'input' or 'output'";
    }

    if (!empty($errors)) {
      return ValidationResult::failure($errors);
    }

    return ValidationResult::success();
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    $guardrail_set_ids = [];
    $guardrail_set_options = [];
    $sets = $this->guardrailRepository->getAllGuardrailSets();

    foreach ($sets as $set) {
      $guardrail_set_ids[] = $set->id();
      $guardrail_set_options[] = [
        'value' => $set->id(),
        'label' => $set->label(),
      ];
    }

    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'The text content to check against guardrails',
          'required' => TRUE,
        ],
        'guardrail_set' => [
          'type' => 'string',
          'title' => 'Guardrail Set',
          'description' => 'The AI guardrail set to apply.',
          'required' => TRUE,
          'format' => 'guardrail_set',
          'enum' => $guardrail_set_ids,
          'options' => $guardrail_set_options,
        ],
        'mode' => [
          'type' => 'string',
          'title' => 'Mode',
          'description' => 'Whether to run input (pre-generate) or output (post-generate) guardrails from the set',
          'default' => 'input',
          'enum' => ['input', 'output'],
          'options' => [
            ['value' => 'input', 'label' => 'Input (pre-generate)'],
            ['value' => 'output', 'label' => 'Output (post-generate)'],
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'passed' => [
          'type' => 'boolean',
          'description' => 'Whether all guardrails passed (stop score below threshold)',
        ],
        'text' => [
          'type' => 'string',
          'description' => 'The text content, possibly rewritten by guardrails',
        ],
        'stop_score' => [
          'type' => 'number',
          'description' => 'Aggregated stop score from guardrails that triggered',
        ],
        'violation_message' => [
          'type' => 'string',
          'description' => 'Combined messages from guardrails that triggered a stop',
        ],
        'results' => [
          'type' => 'array',
          'description' => 'Per-guardrail result details including type, message, and score',
        ],
      ],
    ];
  }

}
