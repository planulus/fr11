<?php

declare(strict_types=1);

namespace Drupal\ai\Element;

use Drupal\ai\AiProviderInterface;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Utility\CastUtility;
use Drupal\ai\Utility\ConstraintOptionsUtility;
use Drupal\ai\Utility\PseudoOperationTypes;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Attribute\FormElement;
use Drupal\Core\Render\Element\FormElementBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Form element for selecting AI provider and model configuration.
 *
 * Optional capability properties, all off by default:
 * - #capabilities: AiModelCapability cases (or their values) every listed
 *   model must declare, in addition to a pseudo operation type's filter.
 * - #show_capabilities: shows, below the select, the capabilities the selected
 *   model declares and any required ones it lacks, updated when the model
 *   changes.
 * - #capability_details_callback: a serializable callable returning extra
 *   render elements for that summary; see buildCapabilitiesElement().
 *
 * When #capabilities or #show_capabilities is set, the element lists only
 * models declaring every required capability (manually configured models
 * included), keeps a current selection that no longer qualifies visible and
 * marked, and validates the selection, including a resolved Default.
 *
 * Set #group_by_provider to TRUE to render the provider/model select with one
 * optgroup per provider once two or more providers are listed. It is off by
 * default, so the select's #options stay a flat list for existing callers.
 *
 * @see \Drupal\Core\Render\Element\FormElementBase
 */
#[FormElement('ai_provider_configuration')]
class AiProviderConfiguration extends FormElementBase {

  /**
   * {@inheritdoc}
   */
  public function getInfo() {
    return [
      '#process' => [
        [static::class, 'processElement'],
      ],
      "#tree" => TRUE,
      '#value_callback' => [static::class, 'valueCallback'],
      '#theme_wrappers' => ['form_element'],
      '#operation_type' => '',
      '#advanced_config' => TRUE,
      '#default_provider_allowed' => TRUE,
      '#pseudo_operation_types' => [],
      '#empty_option' => NULL,
      '#empty_value' => NULL,
      '#inline_description' => NULL,
      '#capabilities' => [],
      '#show_capabilities' => FALSE,
      '#capability_details_callback' => NULL,
      '#group_by_provider' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function valueCallback(&$element, $input, FormStateInterface $form_state) {
    /** @var \Drupal\ai\AiProviderPluginManager $provider_manager */
    $provider_manager = \Drupal::service('ai.provider');

    if ($input === FALSE) {
      // Form is being rebuilt, return the current value.
      $default_value = $element['#default_value'] ?? NULL;
      if (is_array($default_value) && isset($default_value['provider']) && isset($default_value['model'])) {
        return $default_value;
      }

      // Try to get default provider for operation type.
      $operation_type = $element['#operation_type'] ?? '';
      if (!empty($operation_type)) {
        // For pseudo operation types, check default using actual_type.
        $pseudo_operation_type = static::getPseudoOperationType($element, $operation_type);
        $default_operation_type = $pseudo_operation_type ? $pseudo_operation_type['actual_type'] : $operation_type;
        $default = $provider_manager->getDefaultProviderForOperationType($default_operation_type);
        if (!empty($default['provider_id']) && !empty($default['model_id'])) {
          return [
            'use_default' => TRUE,
            'provider' => '',
            'model' => '',
            'config' => [],
          ];
        }
      }

      return [
        'use_default' => FALSE,
        'provider' => '',
        'model' => '',
        'config' => [],
      ];
    }

    // Get the selected value from the dropdown.
    // The $input parameter from FormBuilder::handleInputElement() is already
    // scoped to $element['#parents'] — it is the raw POST data at that path.
    // Therefore we must use relative keys (e.g. ['provider_model']) to index
    // into $input, NOT full #parents-based paths.
    $selected_value = '';
    if (is_array($input)) {
      // Input is an array structure like
      // ['provider_model' => 'provider__model', 'config' => [...]].
      $selected_value = $input['provider_model'] ?? '';
    }
    elseif (is_string($input)) {
      // If input is a string (legacy/fallback), use it directly.
      $selected_value = $input;
    }

    // Handle "Default" option.
    if ($selected_value === AiProviderInterface::DEFAULT_MODEL_VALUE) {
      $operation_type = $element['#operation_type'] ?? '';
      if (!empty($operation_type)) {
        $default = $provider_manager->getDefaultProviderForOperationType($operation_type);
        if (!empty($default['provider_id']) && !empty($default['model_id'])) {
          return [
            'use_default' => TRUE,
            'provider' => '',
            'model' => '',
            'config' => [],
          ];
        }
      }
      return [
        'provider' => '',
        'model' => '',
        'config' => [],
        'use_default' => TRUE,
      ];
    }

    // Extract provider and model from simple option format
    // (provider_id__model_id).
    if (empty($selected_value)) {
      return [
        'use_default' => FALSE,
        'provider' => '',
        'model' => '',
        'config' => [],
      ];
    }

    $parts = explode('__', $selected_value);
    if (count($parts) !== 2) {
      return [
        'use_default' => FALSE,
        'provider' => '',
        'model' => '',
        'config' => [],
      ];
    }

    $provider_id = $parts[0];
    $model_id = $parts[1];

    // Get configuration if advanced_config is enabled.
    $config = [];
    $advanced_config = $element['#advanced_config'] ?? TRUE;
    if ($advanced_config) {
      // Get config from the input array structure.
      // $input is already scoped to $element['#parents'], so use relative key.
      $config_input = [];
      if (is_array($input)) {
        $config_input = $input['config'] ?? [];
      }

      // Fallback to user input if not found in $input.
      // getUserInput() contains the full form input tree, so use full path.
      if (empty($config_input)) {
        $user_input = $form_state->getUserInput();
        $config_parents = array_merge($element['#parents'], ['config']);
        $config_input = NestedArray::getValue($user_input, $config_parents) ?? [];
      }

      if (is_array($config_input)) {
        // Get the configuration schema to properly cast values.
        try {
          $provider = $provider_manager->createInstance($provider_id);
          $operation_type = static::getActualOperationType($element);
          $schema = $provider->getAvailableConfiguration($operation_type, $model_id);

          foreach ($config_input as $key => $value) {
            if (isset($schema[$key])) {
              $type = $schema[$key]['type'] ?? 'string';
              $config[$key] = CastUtility::typeCast($type, trim($value));
              if ($type === 'boolean' || $type === 'bool') {
                $config[$key] = !(empty($value) || $value === 'false');
              }
            }
          }
        }
        catch (\Exception $e) {
          // If provider/model is not available, return empty config.
        }
      }
    }

    return [
      'use_default' => FALSE,
      'provider' => $provider_id,
      'model' => $model_id,
      'config' => $config,
    ];
  }

  /**
   * Process the form element.
   *
   * @param array $element
   *   The element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The processed element.
   */
  public static function processElement(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    $operation_type = $element['#operation_type'] ?? '';
    if (empty($operation_type)) {
      $element['#markup'] = new TranslatableMarkup('Operation type is required.');
      return $element;
    }

    /** @var \Drupal\ai\AiProviderPluginManager $provider_manager */
    $provider_manager = \Drupal::service('ai.provider');

    // Get pseudo operation type definition if applicable.
    $pseudo_operation_type = static::getPseudoOperationType($element, $operation_type);
    $actual_operation_type = static::getActualOperationType($element);
    $filters = static::getOperationTypeFilters($element, $operation_type);
    $capability_aware = static::isCapabilityAware($element);

    // Get provider/model options. Capability-aware elements also require
    // manually configured models to declare every capability.
    $options = $capability_aware
      ? $provider_manager->getSimpleProviderModelOptions($actual_operation_type, FALSE, TRUE, array_values(static::getRequiredCapabilities($element)), TRUE)
      : $provider_manager->getSimpleProviderModelOptions($actual_operation_type, FALSE, TRUE, $filters);

    // Add "Default" option if allowed.
    $default_provider_allowed = $element['#default_provider_allowed'] ?? TRUE;
    if ($default_provider_allowed) {
      $default = $provider_manager->getDefaultProviderForOperationType($operation_type);
      if (!empty($default['provider_id']) && !empty($default['model_id'])) {
        $options = [AiProviderInterface::DEFAULT_MODEL_VALUE => new TranslatableMarkup('Default')] + $options;
      }
    }

    // Determine default selected value.
    $default_value = $element['#default_value'] ?? NULL;
    $selected_value = '';
    if (is_array($default_value) && isset($default_value['provider']) && isset($default_value['model'])) {
      if (!empty($default_value['use_default']) && $default_provider_allowed) {
        $selected_value = AiProviderInterface::DEFAULT_MODEL_VALUE;
      }
      elseif ($default_value['provider'] !== '' || $default_value['model'] !== '') {
        $selected_value = $default_value['provider'] . '__' . $default_value['model'];
      }
    }
    else {
      // Try to get default provider for operation type.
      // For pseudo operation types, check default using actual_type.
      $default_operation_type = $pseudo_operation_type ? $pseudo_operation_type['actual_type'] : $operation_type;
      $default = $provider_manager->getDefaultProviderForOperationType($default_operation_type);
      if (!empty($default['provider_id']) && !empty($default['model_id'])) {
        if ($default_provider_allowed) {
          // Use DEFAULT_MODEL_VALUE if default provider is allowed.
          $selected_value = AiProviderInterface::DEFAULT_MODEL_VALUE;
        }
        else {
          // Use the actual provider__model format.
          $selected_value = $default['provider_id'] . '__' . $default['model_id'];
        }
      }
    }

    $summary = NULL;
    if ($capability_aware) {
      // Describe what the user currently sees selected: the raw input during
      // a rebuild, otherwise the default value.
      $input = NestedArray::getValue($form_state->getUserInput(), array_merge($element['#parents'], ['provider_model']));
      $current = is_string($input) ? $input : $selected_value;
      $summary = static::summarizeSelection($element, $current, $provider_manager);
      $options = static::markSelection($options, $summary, $provider_manager);
      $element['#element_validate'][] = [static::class, 'validateCapabilities'];
    }

    // Generate wrapper ID for AJAX replacement.
    $config_wrapper_id = static::getConfigWrapperId($element['#parents']);
    $config_parents = array_merge($element['#parents'], ['config']);

    // Grouping is opt-in so the flat #options structure stays backwards
    // compatible. Group after flat-list lookups so extra options can be
    // appended first. See https://www.drupal.org/i/3586725.
    $select_options = !empty($element['#group_by_provider'])
      ? $provider_manager->groupProviderModelOptions($options)
      : $options;

    // Build the provider/model select dropdown.
    // Use nested parents so the element value can be an array structure.
    $select_element = [
      '#type' => 'select',
      // The visible label belongs to the wrapper, which is not a form
      // control, so the select gets its own for screen readers.
      '#title' => !empty($element['#title']) ? $element['#title'] : new TranslatableMarkup('Provider and model'),
      '#title_display' => 'invisible',
      '#options' => $select_options,
      '#default_value' => $selected_value,
      '#required' => $element['#required'] ?? FALSE,
      '#ajax' => [
        'callback' => [static::class, 'ajaxCallback'],
        'wrapper' => $config_wrapper_id,
        'event' => 'change',
      ],
      '#parents' => array_merge($element['#parents'], ['provider_model']),
    ];

    // Support #empty_option property, similar to Select form element.
    // If explicitly set use it, otherwise fall back to default behavior.
    if (isset($element['#empty_option'])) {
      $select_element['#empty_option'] = $element['#empty_option'];
      // Also support #empty_value if provided.
      if (isset($element['#empty_value'])) {
        $select_element['#empty_value'] = $element['#empty_value'];
      }
    }
    elseif (!$selected_value) {
      // Default behavior: show empty option if no value is selected.
      $select_element['#empty_option'] = new TranslatableMarkup('- Select -');
    }

    $element['provider_model'] = $select_element;
    $element['provider_model']['#weight'] = 0;
    $element['#after_build'][] = [static::class, 'afterBuild'];

    // The capability summary follows the selected model on change.
    if ($summary !== NULL && !empty($element['#show_capabilities'])) {
      $element['provider_model']['#ajax']['callback'] = [static::class, 'ajaxRefreshCallback'];
      $element['capabilities'] = static::buildCapabilitiesElement($element, $form_state, $summary);
    }

    // Add inline description if provided.
    $inline_description = $element['#inline_description'] ?? NULL;
    if (!empty($inline_description)) {
      $element['inline_description'] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['form-item__description', 'ai-provider-inline-description'],
        ],
        '#weight' => 5,
        'content' => [
          '#markup' => $inline_description,
        ],
      ];
    }

    // Build configuration container (shown if advanced_config is TRUE).
    $advanced_config = $element['#advanced_config'] ?? TRUE;
    if ($advanced_config) {
      // When the form is rebuilt, such as after picking another model, the
      // configuration follows the submitted model rather than the default
      // value, so the AJAX callback can return these processed fields.
      $user_input = $form_state->getUserInput();
      $submitted = NestedArray::getValue($user_input, array_merge($element['#parents'], ['provider_model']));
      $submitted_config = NestedArray::getValue($user_input, $config_parents);
      if (is_string($submitted)) {
        $selected_value = $submitted;
      }

      // Determine if config container should be open.
      // Keep it closed when default provider is selected.
      $is_default = ($selected_value === AiProviderInterface::DEFAULT_MODEL_VALUE);
      $config_open = !$is_default;

      $element['config'] = [
        '#type' => 'details',
        '#title' => new TranslatableMarkup('Configuration'),
        '#id' => $config_wrapper_id,
        '#parents' => $config_parents,
        '#open' => $config_open,
        '#weight' => 10,
        // The selection these fields were built for.
        '#ai_selection' => $selected_value,
      ];

      // Resolve the provider/model to load configuration for, if any is
      // selected (or resolvable as the site-wide default). Left empty when
      // nothing is selected, e.g. no option chosen and no default provider
      // configured for this operation type.
      $config_provider_id = '';
      $config_model_id = '';
      if (!empty($selected_value)) {
        if ($is_default) {
          $default_operation_type = $pseudo_operation_type ? $pseudo_operation_type['actual_type'] : $operation_type;
          $default = $provider_manager->getDefaultProviderForOperationType($default_operation_type);
          if (!empty($default['provider_id']) && !empty($default['model_id'])) {
            $config_provider_id = $default['provider_id'];
            $config_model_id = $default['model_id'];
          }
        }
        else {
          $parts = explode('__', $selected_value);
          if (count($parts) === 2) {
            $config_provider_id = $parts[0];
            $config_model_id = $parts[1];
          }
        }
      }

      // Show what was submitted, else the element's #default_value.
      $default_config = [];
      if (is_array($submitted_config) && $submitted_config) {
        $default_config = $submitted_config;
      }
      elseif (is_array($default_value) && isset($default_value['config']) && is_array($default_value['config'])) {
        $default_config = $default_value['config'];
      }

      // Always run this: it populates the fields when a provider/model
      // resolved above, or collapses the wrapper to an empty container
      // when nothing did (see loadConfigurationFields()).
      static::loadConfigurationFields($element['config'], $config_provider_id, $config_model_id, $actual_operation_type, $default_config, $provider_manager);
    }

    return $element;
  }

  /**
   * After build callback to remove the internal widget key from form state.
   *
   * The provider_model child element stores its raw "provider__model" string
   * at the parent's value path, which would otherwise leak into the saved
   * configuration object. Strip it after all child elements are processed.
   */
  public static function afterBuild(array $element, FormStateInterface $form_state): array {
    if ($form_state->isProcessingInput()) {
      $values = $form_state->getValue($element['#parents']);
      if (\is_array($values) && \array_key_exists('provider_model', $values)) {
        unset($values['provider_model']);
        $form_state->setValue($element['#parents'], $values);
      }
    }
    return $element;
  }

  /**
   * AJAX callback to load configuration fields.
   *
   * @param array $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The configuration container.
   */
  public static function ajaxCallback(array &$form, FormStateInterface $form_state) {
    $triggering_element = $form_state->getTriggeringElement();
    $parents = $triggering_element['#array_parents'];
    array_pop($parents);
    $element = NestedArray::getValue($form, $parents);

    // Get the selected value from user input.
    $user_input = $form_state->getUserInput();
    $element_parents = $triggering_element['#parents'];
    array_pop($element_parents);
    $select_parents = array_merge($element_parents, ['provider_model']);
    $selected_value = NestedArray::getValue($user_input, $select_parents) ?? '';
    $selected_value = is_string($selected_value) ? $selected_value : (string) $selected_value;

    // The processed fields were built for this selection while the form was
    // rebuilt. They have their names and IDs, so the values the user changes
    // are submitted; fields built here from scratch would have neither.
    if (isset($element['config']['#ai_selection']) && $element['config']['#ai_selection'] === $selected_value) {
      return $element['config'];
    }

    $operation_type = $element['#operation_type'] ?? '';
    $actual_operation_type = static::getActualOperationType($element);

    // Get default config from element's #default_value or existing user input.
    $default_config = [];
    $default_value = $element['#default_value'] ?? NULL;
    if (is_array($default_value) && isset($default_value['config']) && is_array($default_value['config'])) {
      $default_config = $default_value['config'];
    }
    else {
      $config_parents = array_merge($element_parents, ['config']);
      $existing_config = NestedArray::getValue($user_input, $config_parents) ?? [];
      if (is_array($existing_config)) {
        $default_config = $existing_config;
      }
    }

    // Completely remove existing configuration from the form array.
    $config_parents_in_form = array_merge($parents, ['config']);
    NestedArray::unsetValue($form, $config_parents_in_form);

    // Generate wrapper ID and create fresh config container.
    $config_wrapper_id = static::getConfigWrapperId($element['#parents']);
    $config_element_parents = array_merge($element['#parents'], ['config']);

    // Determine if config container should be open.
    // Keep it closed when default provider is selected.
    $is_default = ($selected_value === AiProviderInterface::DEFAULT_MODEL_VALUE);
    $config_open = !$is_default;

    $config_element = [
      '#type' => 'details',
      '#title' => new TranslatableMarkup('Configuration'),
      '#id' => $config_wrapper_id,
      '#parents' => $config_element_parents,
      '#open' => $config_open,
    ];

    // Resolve the provider/model to load configuration for, if any is
    // selected (or resolvable as the site-wide default). Left empty when
    // nothing is selected, e.g. the user picked the empty option.
    /** @var \Drupal\ai\AiProviderPluginManager $provider_manager */
    $provider_manager = \Drupal::service('ai.provider');
    $config_provider_id = '';
    $config_model_id = '';
    if (!empty($selected_value)) {
      if ($is_default) {
        $pseudo_operation_type = static::getPseudoOperationType($element, $operation_type);
        $default_operation_type = $pseudo_operation_type ? $pseudo_operation_type['actual_type'] : $operation_type;
        $default = $provider_manager->getDefaultProviderForOperationType($default_operation_type);
        if (!empty($default['provider_id']) && !empty($default['model_id'])) {
          $config_provider_id = $default['provider_id'];
          $config_model_id = $default['model_id'];
        }
      }
      else {
        $parts = explode('__', $selected_value);
        if (count($parts) === 2) {
          $config_provider_id = $parts[0];
          $config_model_id = $parts[1];
        }
      }
    }

    // Always run this: it populates the fields when a provider/model
    // resolved above, or collapses the wrapper to an empty container when
    // nothing did (see loadConfigurationFields()).
    static::loadConfigurationFields($config_element, $config_provider_id, $config_model_id, $actual_operation_type, $default_config, $provider_manager);

    // Update the form array directly with the new config element.
    NestedArray::setValue($form, $config_parents_in_form, $config_element);

    $form_state->setRebuild();
    return $config_element;
  }

  /**
   * Collapse the 'Configuration' details wrapper to an empty container.
   *
   * Used whenever there is nothing to show in the wrapper, so we don't
   * render an empty "Configuration" details box. Keeps the AJAX wrapper
   * (#id) intact for when a configurable provider is selected later.
   *
   * @param array $container
   *   The config wrapper element, passed by reference.
   */
  protected static function collapseConfigContainer(array &$container): void {
    $container['#type'] = 'container';
    // A 'container' element only copies #id into #attributes['id'] when
    // #array_parents is set (see
    // \Drupal\Core\Theme\ThemePreprocess::preprocessContainer()), which is
    // not the case for the element built from scratch in ajaxCallback().
    // Without this, the #ajax 'wrapper' target would silently disappear
    // from the DOM, breaking any subsequent AJAX rebuild of this element.
    if (isset($container['#id'])) {
      $container['#attributes']['id'] = $container['#id'];
    }
    unset($container['#title'], $container['#open']);
  }

  /**
   * Load configuration fields for a provider/model.
   *
   * @param array $container
   *   The container element to populate.
   * @param string $provider_id
   *   The provider ID. Empty string if no provider/model is selected.
   * @param string $model_id
   *   The model ID. Empty string if no provider/model is selected.
   * @param string $operation_type
   *   The actual operation type.
   * @param array $default_config
   *   Optional default configuration values from element's #default_value.
   * @param \Drupal\ai\AiProviderPluginManager|null $provider_manager
   *   Optional provider manager service. If not provided, will be loaded.
   */
  protected static function loadConfigurationFields(array &$container, string $provider_id, string $model_id, string $operation_type, array $default_config = [], ?AiProviderPluginManager $provider_manager = NULL): void {
    if ($provider_id === '' || $model_id === '') {
      // Nothing is selected (and no default provider resolved for this
      // operation type). Collapse the wrapper to an empty container instead
      // of rendering an empty "Configuration" details box.
      static::collapseConfigContainer($container);
      return;
    }

    try {
      if ($provider_manager === NULL) {
        /** @var \Drupal\ai\AiProviderPluginManager $provider_manager */
        $provider_manager = \Drupal::service('ai.provider');
      }
      $provider = $provider_manager->createInstance($provider_id);
      $schema = $provider->getAvailableConfiguration($operation_type, $model_id);

      if (empty($schema)) {
        // The provider has no configuration options for this operation type.
        // Collapse the wrapper to an empty container so we do not render an
        // empty "Configuration" details box, while keeping the AJAX wrapper
        // (#id) intact for when a configurable provider is selected later.
        static::collapseConfigContainer($container);
        return;
      }

      // Generate form elements from schema.
      foreach ($schema as $key => $definition) {
        // Use default config value if provided, otherwise fall back to
        // schema default.
        $field_value = $default_config[$key] ?? ($definition['default'] ?? NULL);
        $description = $definition['description'] ?? '';
        $container[$key] = [
          '#type' => static::mapSchemaTypeToFormType($definition),
          '#title' => $definition['label'] ?? $key,
          '#required' => $definition['required'] ?? FALSE,
          '#value' => $field_value,
        ];
        if (($definition['type'] ?? '') === 'float') {
          $container[$key]['#step'] = 'any';
        }

        // Set description and description_display if description exists.
        if (!empty($description)) {
          $container[$key]['#description'] = $description;
          $container[$key]['#description_display'] = 'after';
        }

        // Handle constraints.
        if (isset($definition['constraints'])) {
          foreach ($definition['constraints'] as $constraint_key => $value) {
            if ($constraint_key === 'options') {
              $options = ConstraintOptionsUtility::normalizeConstraintOptions($value);
              if (empty($definition['required'])) {
                $container[$key]['#empty_option'] = new TranslatableMarkup('Select an option');
                $container[$key]['#empty_value'] = '';
              }
              $container[$key]['#options'] = $options;
            }
            else {
              $container[$key]['#' . $constraint_key] = $value;
            }
          }
        }
      }
    }
    catch (\Exception $e) {
      // If provider/model is not available, don't load configuration and
      // collapse the wrapper so no empty "Configuration" details box is
      // rendered, e.g. when a stale default provider points to an
      // uninstalled provider module.
      static::collapseConfigContainer($container);
      \Drupal::logger('ai')->error('Failed to load configuration fields for provider @provider, model @model, operation type @operation_type: @message', [
        '@provider' => $provider_id,
        '@model' => $model_id,
        '@operation_type' => $operation_type,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * AJAX callback updating the configuration and the capability summary.
   *
   * Used instead of ajaxCallback() when #show_capabilities is set.
   *
   * @param array $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   Commands replacing both wrappers.
   */
  public static function ajaxRefreshCallback(array &$form, FormStateInterface $form_state): AjaxResponse {
    $triggering_element = $form_state->getTriggeringElement();
    $parents = $triggering_element['#array_parents'];
    array_pop($parents);
    $element = NestedArray::getValue($form, $parents);
    $response = new AjaxResponse();
    if ($element['#advanced_config'] ?? TRUE) {
      $config = static::ajaxCallback($form, $form_state);
      $response->addCommand(new ReplaceCommand('#' . static::getConfigWrapperId($element['#parents']), $config));
    }
    // The summary was built from the raw selection during this rebuild.
    $response->addCommand(new ReplaceCommand('#' . static::getCapabilitiesWrapperId($element['#parents']), $element['capabilities'] ?? []));
    return $response;
  }

  /**
   * Validates the selection against availability and required capabilities.
   *
   * @param array $element
   *   The element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   */
  public static function validateCapabilities(array &$element, FormStateInterface $form_state, array &$complete_form): void {
    $value = $form_state->getValue($element['#parents']);
    if (!is_array($value)) {
      return;
    }
    $use_default = !empty($value['use_default']);
    if (!$use_default && (empty($value['provider']) || empty($value['model']))) {
      // An empty selection is left to #required.
      return;
    }
    /** @var \Drupal\ai\AiProviderPluginManager $provider_manager */
    $provider_manager = \Drupal::service('ai.provider');
    $selected = $use_default ? AiProviderInterface::DEFAULT_MODEL_VALUE : $value['provider'] . '__' . $value['model'];
    $summary = static::summarizeSelection($element, $selected, $provider_manager);
    $target = $element['provider_model'] ?? $element;
    if ($summary['provider_id'] === '' || $summary['model_id'] === '') {
      $form_state->setError($target, new TranslatableMarkup('No default model is configured for @operation.', ['@operation' => $summary['operation_type']]));
    }
    elseif (!$summary['available']) {
      $form_state->setError($target, new TranslatableMarkup('@model is not available.', ['@model' => $summary['label']]));
    }
    elseif ($summary['missing'] !== []) {
      $arguments = [
        '@model' => $summary['label'],
        '@operation' => $summary['operation_type'],
        '@missing' => static::capabilityTitles($summary['missing']),
      ];
      $form_state->setError($target, $use_default
        ? new TranslatableMarkup('The default @operation model (@model) does not support: @missing.', $arguments)
        : new TranslatableMarkup('@model does not support: @missing.', $arguments));
    }
  }

  /**
   * Whether the element uses capability requirements or feedback.
   */
  protected static function isCapabilityAware(array $element): bool {
    return !empty($element['#capabilities']) || !empty($element['#show_capabilities']);
  }

  /**
   * Gets the required capabilities: pseudo type filter plus #capabilities.
   *
   * @return \Drupal\ai\Enum\AiModelCapability[]
   *   The capabilities keyed by value.
   */
  protected static function getRequiredCapabilities(array $element): array {
    $required = [];
    $capabilities = array_merge(static::getOperationTypeFilters($element, $element['#operation_type'] ?? ''), $element['#capabilities'] ?? []);
    foreach ($capabilities as $capability) {
      $capability = $capability instanceof AiModelCapability ? $capability : AiModelCapability::from((string) $capability);
      $required[$capability->value] = $capability;
    }
    return $required;
  }

  /**
   * Resolves the site default provider and model for the element.
   *
   * @return array|null
   *   The provider and model IDs, or NULL when no default is configured.
   */
  protected static function resolveDefaultProviderModel(array $element, AiProviderPluginManager $provider_manager): ?array {
    $operation_type = $element['#operation_type'] ?? '';
    foreach (array_unique([$operation_type, static::getActualOperationType($element)]) as $type) {
      $default = $provider_manager->getDefaultProviderForOperationType($type);
      if (!empty($default['provider_id']) && !empty($default['model_id'])) {
        return [(string) $default['provider_id'], (string) $default['model_id']];
      }
    }
    return NULL;
  }

  /**
   * Describes a selection: the resolved model, availability and capabilities.
   *
   * @param array $element
   *   The element.
   * @param string $selected_value
   *   The selected option: provider__model, the Default value or ''.
   * @param \Drupal\ai\AiProviderPluginManager $provider_manager
   *   The provider manager.
   *
   * @return array
   *   The summary, with keys: selected, operation_type, use_default,
   *   provider_id, model_id, label, available, required, supported and
   *   missing. The capability lists are keyed by value.
   */
  protected static function summarizeSelection(array $element, string $selected_value, AiProviderPluginManager $provider_manager): array {
    $operation_type = static::getActualOperationType($element);
    $summary = [
      'selected' => $selected_value,
      'operation_type' => $operation_type,
      'use_default' => $selected_value === AiProviderInterface::DEFAULT_MODEL_VALUE,
      'provider_id' => '',
      'model_id' => '',
      'label' => '',
      'available' => FALSE,
      'required' => static::getRequiredCapabilities($element),
      'supported' => [],
      'missing' => [],
    ];
    if ($summary['use_default']) {
      $default = static::resolveDefaultProviderModel($element, $provider_manager);
      [$summary['provider_id'], $summary['model_id']] = $default ?? ['', ''];
    }
    elseif (substr_count($selected_value, '__') === 1) {
      [$summary['provider_id'], $summary['model_id']] = explode('__', $selected_value);
    }
    if ($summary['provider_id'] === '' || $summary['model_id'] === '') {
      return $summary;
    }
    $definition = $provider_manager->getDefinition($summary['provider_id'], FALSE);
    $summary['label'] = ($definition['label'] ?? $summary['provider_id']) . ' - ' . $summary['model_id'];
    $summary['available'] = $provider_manager->isModelAvailable($summary['provider_id'], $operation_type, $summary['model_id']);
    if ($summary['available']) {
      $summary['missing'] = $provider_manager->getMissingModelCapabilities($summary['provider_id'], $operation_type, $summary['model_id'], $summary['required']);
      if (!empty($element['#show_capabilities'])) {
        $summary['supported'] = $provider_manager->getModelCapabilities($summary['provider_id'], $operation_type, $summary['model_id']);
      }
    }
    return $summary;
  }

  /**
   * Keeps a selection that no longer qualifies visible, and marks it.
   */
  protected static function markSelection(array $options, array $summary, AiProviderPluginManager $provider_manager): array {
    $selected = $summary['selected'];
    if ($summary['use_default']) {
      if ($summary['provider_id'] === '') {
        $options = [AiProviderInterface::DEFAULT_MODEL_VALUE => new TranslatableMarkup('Default (not configured)')] + $options;
      }
      elseif (!$summary['available'] || $summary['missing'] !== []) {
        $options[AiProviderInterface::DEFAULT_MODEL_VALUE] = new TranslatableMarkup('Default (incompatible)');
      }
    }
    elseif ($selected !== '' && !isset($options[$selected])) {
      $label = $summary['label'] !== '' ? $summary['label'] : $selected;
      $options[$selected] = $summary['available']
        ? new TranslatableMarkup('@label (incompatible)', ['@label' => $label])
        : new TranslatableMarkup('@label (unavailable)', ['@label' => $label]);
    }
    return $options;
  }

  /**
   * Builds the capability summary container for the selected model.
   *
   * The optional #capability_details_callback receives the element, the form
   * state and a context array with the summary keys (see
   * summarizeSelection()) plus "provider", the provider instance or NULL. It
   * returns a render array placed under "details". It must be serializable
   * (for example [SomeClass::class, 'method']), because forms are cached.
   *
   * @param array $element
   *   The element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $summary
   *   The summary from summarizeSelection().
   *
   * @return array
   *   The container render array.
   */
  protected static function buildCapabilitiesElement(array $element, FormStateInterface $form_state, array $summary): array {
    $container = [
      '#type' => 'container',
      '#weight' => 7,
      '#attributes' => [
        'id' => static::getCapabilitiesWrapperId($element['#parents']),
        'class' => ['ai-provider-capabilities'],
        'aria-live' => 'polite',
      ],
    ];
    if ($summary['selected'] === '') {
      return $container;
    }
    if ($summary['use_default'] && $summary['label'] !== '') {
      $container['default'] = [
        '#markup' => new TranslatableMarkup('Default: @model', ['@model' => $summary['label']]),
        '#prefix' => '<p>',
        '#suffix' => '</p>',
      ];
    }
    if ($summary['provider_id'] === '' || $summary['model_id'] === '') {
      $container['status'] = [
        '#markup' => new TranslatableMarkup('No default model is configured for @operation.', ['@operation' => $summary['operation_type']]),
        '#prefix' => '<p role="status">',
        '#suffix' => '</p>',
      ];
      return $container;
    }
    if (!$summary['available']) {
      $container['status'] = [
        '#markup' => new TranslatableMarkup('@model is not available.', ['@model' => $summary['label']]),
        '#prefix' => '<p role="status">',
        '#suffix' => '</p>',
      ];
      return $container;
    }
    if ($summary['missing'] !== []) {
      $container['missing'] = [
        '#markup' => new TranslatableMarkup('Missing required capabilities: @missing.', ['@missing' => static::capabilityTitles($summary['missing'])]),
        '#prefix' => '<p role="status">',
        '#suffix' => '</p>',
      ];
    }
    if ($summary['supported'] !== []) {
      $container['supported'] = [
        '#theme' => 'item_list',
        '#title' => new TranslatableMarkup('Declared capabilities'),
        '#items' => array_values(array_map(static fn (AiModelCapability $capability): string => $capability->getTitle(), $summary['supported'])),
      ];
    }
    $callback = $element['#capability_details_callback'] ?? NULL;
    if ($callback) {
      try {
        $context = $summary + ['provider' => \Drupal::service('ai.provider')->createInstance($summary['provider_id'])];
        $details = call_user_func_array($form_state->prepareCallback($callback), [$element, $form_state, $context]);
        if (is_array($details) && $details !== []) {
          $container['details'] = $details;
        }
      }
      catch (\Throwable $e) {
        \Drupal::logger('ai')->error('Capability details callback failed for @model: @message', [
          '@model' => $summary['label'],
          '@message' => $e->getMessage(),
        ]);
      }
    }
    return $container;
  }

  /**
   * Formats capability titles as a comma-separated list.
   */
  protected static function capabilityTitles(array $capabilities): string {
    return implode(', ', array_map(static fn (AiModelCapability $capability): string => $capability->getTitle(), $capabilities));
  }

  /**
   * Get the pseudo operation type definition if applicable.
   *
   * @param array $element
   *   The element.
   * @param string $operation_type
   *   The operation type ID.
   *
   * @return array|null
   *   The pseudo operation type definition or NULL.
   */
  protected static function getPseudoOperationType(array $element, string $operation_type): ?array {
    // Check if pseudo operation types are provided in element.
    $pseudo_types = $element['#pseudo_operation_types'] ?? [];
    foreach ($pseudo_types as $pseudo_type) {
      if (isset($pseudo_type['id']) && $pseudo_type['id'] === $operation_type) {
        return $pseudo_type;
      }
    }

    // Check default pseudo operation types.
    $default_pseudo_types = PseudoOperationTypes::getDefaultPseudoOperationTypes();
    foreach ($default_pseudo_types as $pseudo_type) {
      if (isset($pseudo_type['id']) && $pseudo_type['id'] === $operation_type) {
        return $pseudo_type;
      }
    }

    return NULL;
  }

  /**
   * Get the actual operation type (handles pseudo operation types).
   *
   * @param array $element
   *   The element.
   *
   * @return string
   *   The actual operation type.
   */
  protected static function getActualOperationType(array $element): string {
    $operation_type = $element['#operation_type'] ?? '';
    $pseudo_type = static::getPseudoOperationType($element, $operation_type);
    if ($pseudo_type && isset($pseudo_type['actual_type'])) {
      return $pseudo_type['actual_type'];
    }
    return $operation_type;
  }

  /**
   * Get filters for the operation type.
   *
   * @param array $element
   *   The element.
   * @param string $operation_type
   *   The operation type ID.
   *
   * @return array
   *   Array of capability filters.
   */
  protected static function getOperationTypeFilters(array $element, string $operation_type): array {
    $pseudo_type = static::getPseudoOperationType($element, $operation_type);
    if ($pseudo_type && isset($pseudo_type['filter'])) {
      return $pseudo_type['filter'];
    }
    return [];
  }

  /**
   * Maps schema data types to form element types.
   *
   * @param array $definition
   *   Data type definition of a configuration value.
   *
   * @return string
   *   Type of form element widget.
   */
  protected static function mapSchemaTypeToFormType(array $definition): string {
    // Check first for settings constraints.
    if (isset($definition['constraints']['options'])) {
      return 'select';
    }

    return match ($definition['type'] ?? 'string') {
      'boolean' => 'checkbox',
      'int', 'integer', 'float' => 'number',
      'string_long' => 'textarea',
      'string' => 'textfield',
      default => 'textfield',
    };
  }

  /**
   * Generates the wrapper ID for the config element.
   *
   * Uses Drupal's standard pattern to ensure consistency across AJAX requests.
   *
   * @param array $element_parents
   *   The parent element's #parents array.
   *
   * @return string
   *   The wrapper ID.
   */
  protected static function getConfigWrapperId(array $element_parents): string {
    $config_parents = array_merge($element_parents, ['config']);
    return 'edit-' . implode('-', $config_parents);
  }

  /**
   * Generates the wrapper ID for the capability summary.
   *
   * @param array $element_parents
   *   The parent element's #parents array.
   *
   * @return string
   *   The wrapper ID.
   */
  protected static function getCapabilitiesWrapperId(array $element_parents): string {
    return 'edit-' . implode('-', array_merge($element_parents, ['capabilities']));
  }

}
