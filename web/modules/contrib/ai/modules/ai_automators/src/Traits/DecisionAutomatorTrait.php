<?php

namespace Drupal\ai_automators\Traits;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\ai\AiProviderInterface;
use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Exception\AiDecisionBlockedException;
use Drupal\ai\Exception\AiUnsafePromptException;
use Drupal\ai\Plugin\ProviderProxy;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionRequestValidator;
use Drupal\ai\OperationType\Decision\DecisionResponse;

/**
 * Shared behavior for automators built on the decision operation type.
 *
 * Automators normally build one text prompt and parse JSON out of a chat
 * reply. Decision automators instead send the base field text as state and
 * ask a typed question about it, so there is nothing to parse:
 * - Base mode: the automator prompt is the question; the base field value is
 *   sent as state under "content" (with the entity label under "title").
 * - Token mode: the rendered token text is sent as the state and the
 *   separate "question" setting is asked about it.
 */
trait DecisionAutomatorTrait {

  /**
   * Builds the shared "question for token mode" setting.
   *
   * @param array $defaultValues
   *   The saved automator settings, keyed with the "automator_" prefix.
   * @param int $weight
   *   The form weight.
   *
   * @return array
   *   The form element.
   */
  protected function decisionInstructionsFormField(array $defaultValues, int $weight = 21): array {
    return [
      '#type' => 'textarea',
      '#title' => $this->t('Question for token mode'),
      '#description' => $this->t('Only used in token mode, where the rendered token text becomes the state and this question is asked about it. In base mode the prompt above is the question and the base field is the state (referenced as `content`). Write a complete question, not a prompt: do not paste the content into it.'),
      '#default_value' => $defaultValues['automator_decision_instructions'] ?? '',
      '#weight' => $weight,
      '#rows' => 3,
    ];
  }

  /**
   * Builds the shared "minimum confidence" setting.
   *
   * Confidence summarizes how concentrated a choice or score distribution is.
   * Noul (true/false) answers have none, so boolean and multi-value rules use
   * probability thresholds instead.
   *
   * @param array $defaultValues
   *   The saved automator settings, keyed with the "automator_" prefix.
   * @param int $weight
   *   The form weight.
   *
   * @return array
   *   The form element.
   */
  protected function minConfidenceFormField(array $defaultValues, int $weight = 20): array {
    return [
      '#type' => 'number',
      '#title' => $this->t('Minimum confidence'),
      '#description' => $this->t('Only store a value when the confidence (how concentrated the probabilities are) is at or above this value. 0 always stores. If any value falls below it, the field keeps its current values.'),
      '#default_value' => $defaultValues['automator_decision_min_confidence'] ?? 0,
      '#min' => 0,
      '#max' => 1,
      '#step' => 0.01,
      '#weight' => $weight,
    ];
  }

  /**
   * Checks whether requests use rendered token state rather than base fields.
   *
   * Token mode needs the Token module; otherwise requests fall back to the
   * base field, whose state is structured. Previews and execution share this.
   *
   * @param string|null $mode
   *   The configured input mode.
   *
   * @return bool
   *   TRUE when the request state is the rendered token string.
   */
  protected function isDecisionTokenMode(?string $mode): bool {
    // @phpstan-ignore-next-line
    return $mode === 'token' && \Drupal::service('module_handler')->moduleExists('token');
  }

  /**
   * Builds one decision request per base field value (or one in token mode).
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $fieldDefinition
   *   The target field definition.
   * @param array $automatorConfig
   *   The automator configuration.
   *
   * @return array
   *   A list of arrays with "state" (string|array) and "instructions"
   *   (string). Requests with empty instructions are omitted.
   */
  protected function buildDecisionRequests(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, array $automatorConfig): array {
    $requests = [];
    // These services are only needed at run time; mirror RuleBase::generate().
    // @phpstan-ignore-next-line
    $prompt_helper = \Drupal::service('ai_automator.prompt_helper');
    $token_mode = $this->isDecisionTokenMode($automatorConfig['mode'] ?? NULL);

    if ($token_mode) {
      $instructions = trim((string) ($automatorConfig['decision_instructions'] ?? ''));
      if ($instructions === '') {
        $instructions = trim((string) ($automatorConfig['prompt'] ?? ''));
      }
      if ($instructions !== '') {
        $requests[] = [
          'state' => trim((string) $prompt_helper->renderTokenPrompt($automatorConfig['token'] ?? '', $entity)),
          'instructions' => $instructions,
        ];
      }
      return $requests;
    }

    foreach ($entity->get($automatorConfig['base_field'])->getValue() as $delta => $item) {
      $tokens = $this->generateTokens($entity, $fieldDefinition, $automatorConfig, $delta);
      $instructions = trim((string) $prompt_helper->renderPrompt($automatorConfig['prompt'] ?? '', $tokens, $delta));
      if ($instructions === '') {
        continue;
      }
      $state = ['content' => (string) ($tokens['context'] ?? '')];
      $label = trim((string) $entity->label());
      if ($label !== '') {
        $state['title'] = $label;
      }
      $requests[] = [
        'state' => $state,
        'instructions' => $instructions,
      ];
    }
    return $requests;
  }

  /**
   * Runs one decision request with guardrails and tags applied.
   *
   * Refused questions are logged. A refusal is never a negative answer, so
   * rules abstain (return no values) when the response has any refusal.
   *
   * A blocked request throws; rules wrap their generation in
   * abstainWhenBlocked() to abstain on it too.
   *
   * @param \Drupal\ai\AiProviderInterface|\Drupal\ai\Plugin\ProviderProxy $instance
   *   The provider instance from prepareLlmInstance('decision', ...).
   * @param array $automatorConfig
   *   The automator configuration (with "ai_model" resolved).
   * @param \Drupal\ai\OperationType\Decision\DecisionInput $input
   *   The decision input.
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity, for tags.
   * @param string $instructions
   *   The question, for tags.
   *
   * @return \Drupal\ai\OperationType\Decision\DecisionResponse
   *   The response.
   */
  protected function runDecision(AiProviderInterface|ProviderProxy $instance, array $automatorConfig, DecisionInput $input, ContentEntityInterface $entity, string $instructions): DecisionResponse {
    $guarded = $this->applyGuardrailsToInput($input, $automatorConfig);
    if ($guarded instanceof DecisionInput) {
      $input = $guarded;
    }
    // Attach entity context to the final input, after guardrails may have
    // cloned it, so the metadata reaches the provider request events.
    $this->attachEntityContext($input, $entity, $automatorConfig);
    $tags = $this->getTags($instructions, $automatorConfig, $instance, $entity);
    DecisionRequestValidator::validate($input, $instance->getDecisionCapabilities($automatorConfig['ai_model']), $instance->getPluginId(), $automatorConfig['ai_model']);
    $response = $instance->decision($input, $automatorConfig['ai_model'], $tags)->getNormalized();
    if ($response->getRefusals() !== [] && $this->logger) {
      $this->logger->notice('Decision model @model of provider @provider refused @questions for @entity_type @id; the field keeps its current values.', [
        '@model' => $automatorConfig['ai_model'],
        '@provider' => $instance->getPluginId(),
        '@questions' => implode(', ', $response->getRefusals()),
        '@entity_type' => $entity->getEntityTypeId(),
        '@id' => $entity->id() ?? 'new',
      ]);
    }
    return $response;
  }

  /**
   * Runs a rule's generation and abstains when a request is blocked.
   *
   * A block comes from a guardrail set (before or after generation) or from
   * the provider's own safety filter. Like a refusal it is never a negative
   * answer: nothing is known, so the rule stores nothing and the field keeps
   * its current values. Values map to source items by position, so a block on
   * any request of a multi-request rule keeps the whole field.
   *
   * Only blocks are caught. Every other failure still leaves the rule as an
   * exception.
   *
   * @param \Closure $generate
   *   Generates the field values; it takes no arguments.
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity, for the log.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $fieldDefinition
   *   The destination field, for the log.
   * @param array $automatorConfig
   *   The automator configuration.
   *
   * @return array
   *   The generated values, or an empty array when a request was blocked.
   */
  protected function abstainWhenBlocked(\Closure $generate, ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, array $automatorConfig): array {
    try {
      return $generate();
    }
    catch (AiUnsafePromptException $e) {
      if ($this->logger) {
        $this->logger->notice('Decision request to model @model of provider @provider was blocked@phase for @entity_type @id, field @field: @message The field keeps its current values.', [
          '@model' => $automatorConfig['ai_model'] ?? '',
          '@provider' => $automatorConfig['ai_provider'] ?? '',
          '@phase' => match (TRUE) {
            !$e instanceof AiDecisionBlockedException => '',
            $e->phase === AiGuardrailModeEnum::PreGenerate => ' by guardrails before generation',
            $e->phase === AiGuardrailModeEnum::PostGenerate => ' by guardrails after generation',
            default => ' by guardrails',
          },
          '@entity_type' => $entity->getEntityTypeId(),
          '@id' => $entity->id() ?? 'new',
          '@field' => $fieldDefinition->getName(),
          '@message' => $e->getMessage(),
        ]);
      }
      return [];
    }
  }

  /**
   * Clamps a configured probability to 0..1 with a default.
   *
   * @param mixed $value
   *   The configured value.
   * @param float $default
   *   The default when the value is not numeric.
   *
   * @return float
   *   The clamped value.
   */
  protected function clampProbability(mixed $value, float $default): float {
    if (!is_numeric($value)) {
      return $default;
    }
    return max(0.0, min(1.0, (float) $value));
  }

}
