<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Traits;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\ai\AiProviderInterface;
use Drupal\ai\Element\AiProviderConfiguration;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;

/**
 * The provider and model select of an explorer, and resolving it.
 *
 * @internal
 *   Part of \Drupal\ai_api_explorer\AiApiExplorerPluginBase, split out
 *   for readability. Explorers extend that class instead of using this
 *   trait.
 */
trait ExplorerProviderSettingsTrait {

  /**
   * Returns the provider configuration a run used.
   *
   * A run on the "Default" model uses the default configuration, whatever
   * the form showed.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   * @param string $key
   *   The key of the provider element value in the run input.
   *
   * @return array
   *   The configuration.
   */
  protected function runProviderConfiguration(ExplorerRunInterface $run, string $key = 'provider'): array {
    $value = $run->getInput()[$key] ?? [];
    if (!is_array($value) || !empty($value['use_default'])) {
      return [];
    }
    return static::filledConfiguration(is_array($value['config'] ?? NULL) ? $value['config'] : []);
  }

  /**
   * Returns the provider settings that were set.
   *
   * An optional setting left at "Select an option" comes as an empty
   * string. Providers should use their own default then, not get ''.
   *
   * @param array $configuration
   *   The configuration of a provider element.
   *
   * @return array
   *   The configuration without empty values.
   */
  protected static function filledConfiguration(array $configuration): array {
    return array_filter($configuration, fn ($value) => $value !== '' && $value !== NULL);
  }

  /**
   * Builds the provider and model select for an operation type.
   *
   * @param string $operation_type
   *   The operation type, or a pseudo operation type.
   * @param array|null $default
   *   A stored value of the element, such as from a run being edited.
   * @param array $properties
   *   Other element properties, such as #title or #capabilities.
   *
   * @return array
   *   An ai_provider_configuration element.
   */
  protected function providerElement(string $operation_type, ?array $default = NULL, array $properties = []): array {
    return $properties + [
      '#type' => 'ai_provider_configuration',
      '#title' => $this->t('Model'),
      '#operation_type' => $operation_type,
      '#required' => TRUE,
      '#default_value' => $default ?: NULL,
    ];
  }

  /**
   * Returns provider element properties for settings the explorer shows.
   *
   * Some explorers show provider settings, such as the voice or the image
   * size, in fields of their own. Merge these properties into the
   * providerElement() properties: the provider configuration then leaves
   * out those keys, and when the model changes, the given elements are
   * rebuilt with it.
   *
   * @code
   * $form['setup']['provider'] = $this->providerElement('text_to_speech', $default, $this->ownedProviderSettings(
   *   ['voice', 'response_format'],
   *   [['setup', 'voice_settings']],
   * ));
   * @endcode
   *
   * @param string[] $keys
   *   The provider configuration keys the explorer shows itself.
   * @param array $refresh
   *   Array parents, in the complete form, of the elements to replace when
   *   the model changes. Each needs an ID in #id or #attributes.
   * @param callable|null $keys_callback
   *   A static callable, such as [static::class, 'ownedKeys'], that gets the
   *   provider ID and the model ID and returns more keys, for keys that
   *   depend on the model.
   *
   * @return array
   *   Properties of the provider element.
   */
  protected function ownedProviderSettings(array $keys, array $refresh = [], ?callable $keys_callback = NULL): array {
    return [
      '#process' => [
        [AiProviderConfiguration::class, 'processElement'],
        [self::class, 'processOwnedSettings'],
      ],
      '#aie_owned_keys' => $keys,
      '#aie_owned_keys_callback' => $keys_callback,
      '#aie_refresh' => $refresh,
    ];
  }

  /**
   * Hides the settings an explorer shows itself in a provider element.
   *
   * The #process callback of ownedProviderSettings().
   *
   * @param array $element
   *   The provider element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The provider element.
   */
  public static function processOwnedSettings(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    if (isset($element['provider_model']['#ajax'])) {
      $element['provider_model']['#ajax']['callback'] = [self::class, 'ajaxOwnedSettings'];
    }
    if (isset($element['config'])) {
      static::hideOwnedSettings($element['config'], static::ownedKeys($element, $form_state));
    }
    return $element;
  }

  /**
   * Replaces the configuration and the explorer's own settings.
   *
   * The AJAX callback of the model select of ownedProviderSettings().
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   The commands.
   */
  public static function ajaxOwnedSettings(array &$form, FormStateInterface $form_state): AjaxResponse {
    $parents = $form_state->getTriggeringElement()['#array_parents'];
    array_pop($parents);
    $element = NestedArray::getValue($form, $parents);
    $response = new AjaxResponse();
    if ($element['#advanced_config'] ?? TRUE) {
      $config = AiProviderConfiguration::ajaxCallback($form, $form_state);
      static::hideOwnedSettings($config, static::ownedKeys($element, $form_state));
      $response->addCommand(new ReplaceCommand('#' . $config['#id'], $config));
    }
    // The capability summary, when the element shows one.
    if (isset($element['capabilities']['#attributes']['id'])) {
      $response->addCommand(new ReplaceCommand('#' . $element['capabilities']['#attributes']['id'], $element['capabilities']));
    }
    foreach ($element['#aie_refresh'] ?? [] as $refresh_parents) {
      $refresh = NestedArray::getValue($form, $refresh_parents);
      $id = $refresh['#attributes']['id'] ?? $refresh['#id'] ?? NULL;
      if ($id) {
        $response->addCommand(new ReplaceCommand('#' . $id, $refresh));
      }
    }
    return $response;
  }

  /**
   * Returns the configuration keys an explorer shows itself.
   *
   * @param array $element
   *   The provider element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return string[]
   *   The keys.
   */
  protected static function ownedKeys(array $element, FormStateInterface $form_state): array {
    $keys = $element['#aie_owned_keys'] ?? [];
    if (!empty($element['#aie_owned_keys_callback'])) {
      [$provider_id, $model_id] = static::selectedProviderModel($element, $form_state);
      $keys = array_merge($keys, (array) call_user_func($element['#aie_owned_keys_callback'], $provider_id, $model_id));
    }
    return array_values(array_filter($keys));
  }

  /**
   * Returns the provider and model a provider element shows.
   *
   * @param array $element
   *   The provider element, processed.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return string[]
   *   The provider ID and the model ID; empty strings when none is chosen.
   */
  protected static function selectedProviderModel(array $element, FormStateInterface $form_state): array {
    $selected = NestedArray::getValue($form_state->getUserInput(), array_merge($element['#parents'], ['provider_model']));
    if (!is_string($selected)) {
      $default = $element['#default_value'] ?? NULL;
      $selected = is_array($default) && empty($default['use_default']) && !empty($default['provider']) && !empty($default['model'])
        ? $default['provider'] . '__' . $default['model']
        : AiProviderInterface::DEFAULT_MODEL_VALUE;
    }
    if ($selected === AiProviderInterface::DEFAULT_MODEL_VALUE) {
      $default = \Drupal::service('ai.provider')->getDefaultProviderForOperationType((string) ($element['#operation_type'] ?? ''));
      return [(string) ($default['provider_id'] ?? ''), (string) ($default['model_id'] ?? '')];
    }
    return substr_count($selected, '__') === 1 ? explode('__', $selected) : ['', ''];
  }

  /**
   * Hides configuration keys in the configuration of a provider element.
   *
   * @param array $config
   *   The configuration container of the provider element.
   * @param string[] $keys
   *   The keys to hide.
   */
  protected static function hideOwnedSettings(array &$config, array $keys): void {
    $visible = FALSE;
    foreach (Element::children($config) as $key) {
      if (in_array($key, $keys, TRUE)) {
        $config[$key]['#access'] = FALSE;
      }
      elseif (($config[$key]['#access'] ?? TRUE) !== FALSE) {
        $visible = TRUE;
      }
    }
    // Without other settings, an empty Configuration box would remain.
    if (!$visible && ($config['#type'] ?? '') === 'details') {
      $config['#type'] = 'container';
      $config['#attributes']['id'] = $config['#id'];
      unset($config['#title'], $config['#open']);
    }
  }

  /**
   * Resolves the value of a provider element to a provider and model.
   *
   * @param array $value
   *   The value of an ai_provider_configuration element.
   * @param string $operation_type
   *   The operation type, to resolve "Default".
   *
   * @return array
   *   The provider ID, the model ID and the configuration.
   *
   * @throws \InvalidArgumentException
   *   When no provider and model are selected.
   */
  protected function resolveProviderValue(array $value, string $operation_type): array {
    if (!empty($value['use_default'])) {
      $default = $this->providerManager->getDefaultProviderForOperationType($operation_type);
      $provider_id = (string) ($default['provider_id'] ?? '');
      $model_id = (string) ($default['model_id'] ?? '');
      $configuration = [];
    }
    else {
      $provider_id = (string) ($value['provider'] ?? '');
      $model_id = (string) ($value['model'] ?? '');
      $configuration = static::filledConfiguration(is_array($value['config'] ?? NULL) ? $value['config'] : []);
    }
    if ($provider_id === '' || $model_id === '') {
      // The run card shows this message to the user, so it is translated.
      $message = (string) $this->t('Choose a provider and model.');
      throw new \InvalidArgumentException($message);
    }
    return [$provider_id, $model_id, $configuration];
  }

  /**
   * Creates the provider selected in a provider element, configured.
   *
   * @param array $value
   *   The value of an ai_provider_configuration element.
   * @param string $operation_type
   *   The operation type, to resolve "Default".
   *
   * @return array
   *   The provider instance, the provider ID, the model ID and the
   *   configuration.
   */
  protected function createProviderFromValue(array $value, string $operation_type): array {
    [$provider_id, $model_id, $configuration] = $this->resolveProviderValue($value, $operation_type);
    $provider = $this->providerManager->createInstance($provider_id);
    if ($configuration) {
      $provider->setConfiguration($configuration);
    }
    return [$provider, $provider_id, $model_id, $configuration];
  }

}
