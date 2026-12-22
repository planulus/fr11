<?php

namespace Drupal\ai_automators\PluginBaseClasses;

use Drupal\Component\Utility\DeprecationHelper;
use Drupal\Core\Form\OptGroup;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\ai\OperationType\Decision\DecisionRequestValidator;
use Drupal\ai\OperationType\Decision\DecisionProviderFormHelper;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai_automators\Rulehelpers\DecisionQuestionBuilder;
use Drupal\ai_automators\Rulehelpers\ScoreValueMapper;
use Drupal\ai_automators\Traits\DecisionAutomatorTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared field handling without chat parsing or label conversion.
 */
abstract class DecisionRuleBase extends RuleBase {

  use DecisionAutomatorTrait;

  /**
   * {@inheritdoc}
   */
  protected string $llmType = 'decision';

  /**
   * The allowed values service of the Options module, from Drupal 11.5.
   *
   * @var \Drupal\options\OptionsAllowedValuesInterface|null
   */
  protected ?object $optionsAllowedValues = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    // @todo Inject it as a required service once Drupal 11.5 is the minimum.
    $service = 'Drupal\options\OptionsAllowedValuesInterface';
    $instance->optionsAllowedValues = $container->has($service) ? $container->get($service) : NULL;
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * Decision rules are offered once a Decision provider is installed. Setup
   * state is not required, so configured rules stay editable without a key.
   */
  public function ruleIsAllowed(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition) {
    return $this->aiPluginManager->hasProvidersForOperationType('decision', FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function extraAdvancedFormFields(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, FormStateInterface $formState, array $defaultValues = []) {
    $form = parent::extraAdvancedFormFields($entity, $fieldDefinition, $formState, $defaultValues);
    $form['automator_guardrail_set_id']['#description'] = $this->t('Decision supports RegEx checks before and after generation, plus character length and moderation before generation. Unsupported checks and rewrites raise an error. A request blocked by these checks or by the provider leaves the field unchanged and is logged as a notice. Global guardrails also apply.');
    $formState->set('decision.field_definition', $fieldDefinition);
    $formState->set('decision.defaults', $defaultValues);
    if (isset($form['automator_ai_provider'])) {
      // The parent may replace an unavailable saved model with the first model.
      // Preserve the saved selection so incompatibility requires an edit.
      if (isset($form['ajax_prefix']['automator_ai_model'], $defaultValues['automator_ai_model'])) {
        $form['ajax_prefix']['automator_ai_model']['#default_value'] = $defaultValues['automator_ai_model'];
      }
      try {
        [$input, $required] = $this->previewInput($fieldDefinition, $formState);
        (new DecisionProviderFormHelper($this->aiPluginManager))->alter($form['automator_ai_provider'], $form['ajax_prefix'], 'automator_ai_provider', 'automator_ai_model', $formState, $input, $required);
      }
      catch (\InvalidArgumentException $e) {
        $form['ajax_prefix']['decision_input_error'] = ['#plain_text' => $e->getMessage()];
      }
      $form['ajax_prefix']['decision_preview_note'] = [
        '#markup' => $this->t('Compatibility checks use the configured question structure. Rendered content, entity-dependent options, and any additional provider limits are checked during execution. Dynamic lists require support for described options, or multiple questions for multi-value fields.'),
        '#prefix' => '<p>',
        '#suffix' => '</p>',
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigValues($form, FormStateInterface $formState) {
    parent::validateConfigValues($form, $formState);
    $definition = $formState->get('decision.field_definition');
    if (!$definition instanceof FieldDefinitionInterface) {
      return;
    }
    try {
      [$input, $required] = $this->previewInput($definition, $formState);
      (new DecisionProviderFormHelper($this->aiPluginManager))->validate((string) $formState->getValue('automator_ai_provider'), (string) $formState->getValue('automator_ai_model'), $input, $required);
    }
    catch (\InvalidArgumentException) {
      // Structural errors belong to their own fields; subclasses report them.
    }
    catch (\Exception $e) {
      $formState->setErrorByName('automator_ai_provider', $e->getMessage());
    }
  }

  /**
   * Derives known requirements without rendering entity-dependent content.
   *
   * Dynamic lists use representative options only to discover generated field
   * shapes. Their counts are deliberately not submitted for limit validation.
   */
  private function previewInput(FieldDefinitionInterface $definition, FormStateInterface $form_state): array {
    $defaults = $form_state->get('decision.defaults') ?? [];
    $ai_config = $form_state->get('ai_automator');
    $mode = $form_state->getValue('automator_mode') ?? ($ai_config ? $ai_config->get('input_mode') : 'base');
    $storage = $definition->getFieldStorageDefinition();
    $dynamic = (bool) $storage->getSetting('allowed_values_function');
    $options = $dynamic ? ['first' => 'First option', 'second' => 'Second option'] : OptGroup::flattenOptions($storage->getSetting('allowed_values') ?? []);
    $levels = ScoreValueMapper::parseLines((string) ($form_state->getValue('automator_decision_levels') ?? $defaults['automator_decision_levels'] ?? DecisionQuestionBuilder::DEFAULT_LEVELS));
    // Instructions are always strings in these rules. Content is checked later.
    $questions = DecisionQuestionBuilder::build($definition->getType(), 'Question', $options, $levels, $storage->getCardinality());
    $input = new DecisionInput($this->isDecisionTokenMode($mode) ? '' : ['content' => ''], $questions);
    return [$dynamic ? NULL : $input, DecisionRequestValidator::getRequiredCapabilities($input)];
  }

  /**
   * {@inheritdoc}
   */
  public function tokens(ContentEntityInterface $entity) {
    return parent::tokens($entity) + [
      'true' => 'The true value.',
      'false' => 'The false value.',
      'min' => 'The minimum configured value or option key.',
      'max' => 'The maximum configured value or option key.',
      'options_comma' => 'Option keys separated by commas.',
      'options_nl' => 'Option keys separated by newlines.',
      'value_options_comma' => 'Option labels separated by commas.',
      'value_options_nl' => 'Option labels separated by newlines.',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function generateTokens(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, array $automatorConfig, $delta = 0) {
    $tokens = parent::generateTokens($entity, $fieldDefinition, $automatorConfig, $delta);
    $settings = $fieldDefinition->getSettings();
    $tokens += [
      'true' => 'TRUE',
      'false' => 'FALSE',
      'min' => $settings['min'] ?? NULL,
      'max' => $settings['max'] ?? NULL,
    ];
    if (in_array($fieldDefinition->getType(), ['list_string', 'list_integer'], TRUE)) {
      $options = $this->allowedValues($entity, $fieldDefinition);
      $keys = array_keys($options);
      $tokens['min'] = $keys ? min($keys) : '';
      $tokens['max'] = $keys ? max($keys) : '';
      $tokens['options_comma'] = implode(', ', $keys);
      $tokens['options_nl'] = implode("\n", $keys);
      $tokens['value_options_comma'] = implode(', ', $options);
      $tokens['value_options_nl'] = implode("\n", $options);
    }
    return $tokens;
  }

  /**
   * Resolves static or entity-dependent allowed values through Drupal Options.
   */
  protected function allowedValues(ContentEntityInterface $entity, FieldDefinitionInterface $definition): array {
    $storage = $definition->getFieldStorageDefinition();
    $values = DeprecationHelper::backwardsCompatibleCall(
      \Drupal::VERSION,
      '11.5.0',
      fn (): array => $this->optionsAllowedValues->getAllowedValues($storage, $entity),
      fn (): array => options_allowed_values($storage, $entity),
    );
    return OptGroup::flattenOptions($values);
  }

  /**
   * Limits the final combined values, preserving their established order.
   */
  protected function limitValues(array $values, FieldDefinitionInterface $definition): array {
    $limit = $definition->getFieldStorageDefinition()->getCardinality();
    return $limit > 0 ? array_slice($values, 0, $limit) : array_values($values);
  }

  /**
   * {@inheritdoc}
   */
  public function storeValues(ContentEntityInterface $entity, array $values, FieldDefinitionInterface $fieldDefinition, array $automatorConfig) {
    $entity->set($fieldDefinition->getName(), $this->limitValues($values, $fieldDefinition));
    return TRUE;
  }

}
