<?php

declare(strict_types=1);

namespace Drupal\ai\OperationType\Decision;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;

/**
 * Decision details for the provider configuration element's summary.
 *
 * Use it as the element's #capability_details_callback. It adds the selected
 * model's known limits and, when the element carries the request as
 * #decision_input, the result of checking that request against the model.
 */
final class DecisionCapabilityDetails {

  /**
   * Builds the details for the capability summary.
   *
   * @param array $element
   *   The ai_provider_configuration element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $context
   *   The summary context, including "provider", "model_id", "available" and
   *   "missing".
   *
   * @return array
   *   A render array, empty when the provider does not implement Decision.
   */
  public static function build(array $element, FormStateInterface $form_state, array $context): array {
    $provider = $context['provider'] ?? NULL;
    if (!is_object($provider) || !method_exists($provider, 'getPlugin') || !$provider->getPlugin() instanceof DecisionInterface) {
      return [];
    }
    $profile = $provider->getDecisionCapabilities((string) $context['model_id']);
    $details = ['limits' => self::limits($profile)];
    if (!empty($context['available']) && empty($context['missing']) && is_array($element['#decision_input'] ?? NULL)) {
      try {
        DecisionRequestValidator::validate(DecisionInput::fromArray($element['#decision_input']), $profile, (string) $context['provider_id'], (string) $context['model_id']);
      }
      catch (AiMissingFeatureException | AiBadRequestException | \InvalidArgumentException $e) {
        $details['error'] = ['#plain_text' => $e->getMessage(), '#prefix' => '<p role="status">', '#suffix' => '</p>'];
      }
    }
    return $details;
  }

  /**
   * Describes a model's known Decision limits.
   *
   * @param \Drupal\ai\OperationType\Decision\Value\DecisionCapabilities $profile
   *   The model's declaration.
   *
   * @return array
   *   A render array.
   */
  public static function limits(DecisionCapabilities $profile): array {
    $unknown = new TranslatableMarkup('unknown; checked by the provider');
    $unsupported = new TranslatableMarkup('not supported');
    if (!$profile->has(AiModelCapability::DecisionChoice)) {
      $choices = $unsupported;
    }
    elseif ($profile->minChoiceOptions !== NULL) {
      $choices = new TranslatableMarkup('minimum @min, maximum @max', [
        '@min' => $profile->minChoiceOptions,
        '@max' => $profile->maxChoiceOptions ?? $unknown,
      ]);
    }
    else {
      $choices = new TranslatableMarkup('maximum @max', ['@max' => $profile->maxChoiceOptions ?? $unknown]);
    }
    return [
      '#markup' => new TranslatableMarkup('Choice options: @choices. Score levels: @scores. Questions per request: @questions. Files per request: @files.', [
        '@choices' => $choices,
        '@scores' => $profile->has(AiModelCapability::DecisionScore) ? ($profile->maxScoreLevels ?? $unknown) : $unsupported,
        '@questions' => $profile->maxQuestions ?? $unknown,
        '@files' => $profile->has(AiModelCapability::DecisionImageFiles) ? ($profile->maxFiles ?? $unknown) : $unsupported,
      ]),
    ];
  }

}
