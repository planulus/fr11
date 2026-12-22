<?php

declare(strict_types=1);

namespace Drupal\ai\OperationType\Decision;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\Exception\AiSetupFailureException;
use Drupal\ai\Plugin\ProviderProxy;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;

/**
 * Applies Decision requirements to legacy provider/model form controls.
 *
 * AI Automators still build separate provider and model selects with
 * AiProviderFormHelper; this helper filters and annotates them. Forms using
 * the ai_provider_configuration element should instead set #capabilities and
 * use DecisionCapabilityDetails as its #capability_details_callback. This
 * helper goes away together with the legacy form helper.
 */
final class DecisionProviderFormHelper {

  use StringTranslationTrait;

  /**
   * Constructs the helper.
   */
  public function __construct(protected AiProviderPluginManager $providerManager) {}

  /**
   * Filters controls and shows capabilities without changing entered values.
   *
   * A previously selected incompatible option remains visible so the user can
   * correct it explicitly. Submit validation remains authoritative.
   */
  public function alter(array &$provider_element, array &$model_container, string $provider_key, string $model_key, FormStateInterface $form_state, ?DecisionInput $input, array $required = []): void {
    $required = $input ? DecisionRequestValidator::getRequiredCapabilities($input) : $required;
    $selected_provider = (string) ($form_state->getValue($provider_key) ?? $provider_element['#default_value'] ?? '');
    $selected_model = (string) ($form_state->getValue($model_key) ?? $model_container[$model_key]['#default_value'] ?? '');
    $original = $provider_element['#options'] ?? [];
    $options = [];
    foreach (['default', '__default__'] as $default) {
      if (isset($original[$default])) {
        $options[$default] = $original[$default];
      }
    }
    foreach ($this->providerManager->getProvidersForOperationType('decision', TRUE, $required) as $id => $definition) {
      try {
        if ($this->providerManager->getModelsWithCapabilities($id, 'decision', $required) !== []) {
          $options[$id] = $definition['label'];
        }
      }
      catch (\Exception) {
        // Unavailable metadata cannot establish compatibility.
      }
    }
    if ($selected_provider !== '' && !isset($options[$selected_provider])) {
      $options[$selected_provider] = $this->t('@provider (incompatible or unavailable)', ['@provider' => $original[$selected_provider] ?? $selected_provider]);
    }
    $provider_element['#options'] = $options;
    $provider_element['#default_value'] = $selected_provider;
    $model_container['#open'] = TRUE;
    $model_container['decision_capabilities'] = ['#type' => 'container'];
    $feedback = &$model_container['decision_capabilities'];
    try {
      [$provider_id, $model_id] = $this->resolve($selected_provider, $selected_model);
      $provider = $this->providerManager->createInstance($provider_id);
      if (isset($model_container[$model_key])) {
        $models = $this->providerManager->getModelsWithCapabilities($provider, 'decision', $required);
        if ($selected_model !== '' && !isset($models[$selected_model])) {
          $models[$selected_model] = $this->t('@model (incompatible or unavailable)', ['@model' => $selected_model]);
        }
        $model_container[$model_key]['#options'] = $models;
        $model_container[$model_key]['#default_value'] = $selected_model;
      }
      $profile = $this->profile($provider, $model_id);
      $items = array_map(static fn ($capability) => $capability->getTitle(), $profile->getCapabilities());
      $feedback['features'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Supported Decision features'),
        '#items' => $items,
      ];
      $feedback['limits'] = DecisionCapabilityDetails::limits($profile);
      $this->validate($selected_provider, $selected_model, $input, $required);
    }
    catch (\Exception $e) {
      $feedback['error'] = ['#plain_text' => $e->getMessage(), '#prefix' => '<p role="status">', '#suffix' => '</p>'];
    }
  }

  /**
   * Checks known requirements without inferring limits for dynamic content.
   */
  public function validate(string $provider_id, string $model_id, ?DecisionInput $input, array $required = []): void {
    [$provider_id, $model_id] = $this->resolve($provider_id, $model_id);
    $provider = $this->providerManager->createInstance($provider_id);
    if (!$provider->isUsable('decision')) {
      throw new AiSetupFailureException(sprintf('Decision provider "%s" is unavailable.', $provider_id));
    }
    if (!$this->providerManager->isModelAvailable($provider, 'decision', $model_id)) {
      throw new AiSetupFailureException(sprintf('Decision model "%s" is unavailable for provider "%s".', $model_id, $provider_id));
    }
    $profile = $this->profile($provider, $model_id);
    if ($input) {
      DecisionRequestValidator::validate($input, $profile, $provider_id, $model_id);
    }
    elseif (!$profile->supports($required)) {
      $missing = array_filter($required, static fn ($capability): bool => !$profile->has($capability));
      throw new AiMissingFeatureException(sprintf('Decision provider "%s", model "%s" does not declare support for: %s.', $provider_id, $model_id, implode(', ', array_map(static fn ($capability) => $capability->value, $missing))));
    }
  }

  /**
   * Gets an explicitly implemented model declaration through the proxy.
   */
  private function profile(ProviderProxy $provider, string $model_id): DecisionCapabilities {
    if (!$provider->getPlugin() instanceof DecisionInterface) {
      throw new AiMissingFeatureException('The selected provider does not implement the Decision capability contract.');
    }
    return $provider->getDecisionCapabilities($model_id);
  }

  /**
   * Resolves defaults at the time of the check, not when settings were saved.
   */
  private function resolve(string $provider_id, string $model_id): array {
    if (in_array($provider_id, ['default', '__default__'], TRUE)) {
      $default = $this->providerManager->getDefaultProviderForOperationType('decision');
      $provider_id = $default['provider_id'] ?? '';
      $model_id = $default['model_id'] ?? '';
    }
    if ($provider_id === '' || $model_id === '') {
      throw new AiSetupFailureException('Select a configured Decision provider and model.');
    }
    return [$provider_id, $model_id];
  }

}
