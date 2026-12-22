<?php

namespace Drupal\ai_automators\PluginBaseClasses;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai_automators\Rulehelpers\DecisionQuestionBuilder;

/**
 * Fills a list field from a choice question over the allowed values.
 *
 * Single-value fields ask one choice question and store the chosen option
 * key. Multi-value fields ask one noul (true/false) question per option and
 * store every option whose probability exceeds the threshold.
 */
class DecisionChoice extends DecisionRuleBase {

  /**
   * {@inheritdoc}
   */
  public function helpText() {
    return "Asks the model to pick among the field's allowed values. The base field text is sent as state and the allowed values become the options, so the prompt is just the question.";
  }

  /**
   * {@inheritdoc}
   */
  public function placeholderText() {
    return "Which of the options best describes the sentiment of the content?";
  }

  /**
   * {@inheritdoc}
   */
  public function extraFormFields(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, FormStateInterface $formState, array $defaultValues = []) {
    $form = parent::extraFormFields($entity, $fieldDefinition, $formState, $defaultValues);
    $multiple = $fieldDefinition->getFieldStorageDefinition()->getCardinality() !== 1;
    if (!$multiple) {
      $form['automator_decision_min_confidence'] = $this->minConfidenceFormField($defaultValues);
    }
    else {
      $form['automator_decision_multi_threshold'] = [
        '#type' => 'number',
        '#title' => $this->t('Option threshold'),
        '#description' => $this->t('Each option is judged separately; store every option whose probability is above this value (a tie at exactly the threshold does not qualify), most likely first, up to the field cardinality.'),
        '#default_value' => $defaultValues['automator_decision_multi_threshold'] ?? 0.5,
        '#min' => 0,
        '#max' => 0.99,
        '#step' => 0.01,
        '#weight' => 20,
      ];
    }
    $form['automator_decision_instructions'] = $this->decisionInstructionsFormField($defaultValues);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function generate(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, array $automatorConfig) {
    return $this->abstainWhenBlocked(fn (): array => $this->generateValues($entity, $fieldDefinition, $automatorConfig), $entity, $fieldDefinition, $automatorConfig);
  }

  /**
   * Generates the field values; a blocked request throws.
   */
  private function generateValues(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, array $automatorConfig): array {
    $allowed_values = $this->allowedValues($entity, $fieldDefinition);
    if (!is_array($allowed_values) || $allowed_values === []) {
      return [];
    }
    $requests = $this->buildDecisionRequests($entity, $fieldDefinition, $automatorConfig);
    if ($requests === []) {
      return [];
    }
    $instance = $this->prepareLlmInstance('decision', $automatorConfig);
    $cardinality = $fieldDefinition->getFieldStorageDefinition()->getCardinality();
    $integer_keys = $fieldDefinition->getType() === 'list_integer';

    $values = [];
    $probabilities = array_fill_keys(array_keys($allowed_values), -1.0);
    foreach ($requests as $request) {
      if ($cardinality === 1) {
        // Only the first source item can be stored; when it abstains, the
        // field keeps its current value.
        $values = $this->generateSingle($instance, $automatorConfig, $entity, $request, $allowed_values);
        break;
      }
      else {
        $qualifying = $this->generateMultiple($instance, $automatorConfig, $entity, $request, $allowed_values);
        if ($qualifying === NULL) {
          // A refused option is unknown, not "does not apply": keep the field.
          return [];
        }
        foreach ($qualifying as $key => $probability) {
          $probabilities[$key] = max($probabilities[$key], $probability);
        }
      }
    }
    if ($cardinality !== 1) {
      $probabilities = array_filter($probabilities, static fn (float $probability): bool => $probability >= 0);
      // PHP's stable sort preserves allowed-value order when probabilities tie.
      arsort($probabilities, SORT_NUMERIC);
      $values = array_keys($probabilities);
    }
    $values = $this->limitValues(array_values(array_unique($values)), $fieldDefinition);
    return $integer_keys ? array_map('intval', $values) : array_map('strval', $values);
  }

  /**
   * Asks one choice question and returns the chosen key, if confident enough.
   */
  private function generateSingle(object $instance, array $automatorConfig, ContentEntityInterface $entity, array $request, array $allowed_values): array {
    $input = new DecisionInput($request['state'], DecisionQuestionBuilder::build('list_string', $request['instructions'], $allowed_values));
    $response = $this->runDecision($instance, $automatorConfig, $input, $entity, $request['instructions']);
    if ($response->isRefused('choice')) {
      return [];
    }
    $answer = $response->getChoice('choice');
    $min_confidence = $this->clampProbability($automatorConfig['decision_min_confidence'] ?? NULL, 0.0);
    if (!$answer->isConfident($min_confidence)) {
      return [];
    }
    return [$answer->getChoice()];
  }

  /**
   * Asks one noul question per option and returns the keys that qualify.
   *
   * @return array|null
   *   Probabilities keyed by qualifying option key, or NULL when the model
   *   refused any option.
   */
  private function generateMultiple(object $instance, array $automatorConfig, ContentEntityInterface $entity, array $request, array $allowed_values): ?array {
    $questions = DecisionQuestionBuilder::build('list_string', $request['instructions'], $allowed_values, cardinality: -1);
    $key_map = array_combine(array_keys($questions), array_keys($allowed_values));
    $response = $this->runDecision($instance, $automatorConfig, new DecisionInput($request['state'], $questions), $entity, $request['instructions']);
    if ($response->getRefusals() !== []) {
      return NULL;
    }
    $threshold = $this->clampProbability($automatorConfig['decision_multi_threshold'] ?? NULL, 0.5);

    $qualifying = [];
    foreach ($key_map as $id => $key) {
      $probability = $response->getNoul($id)->getProbability();
      if ($probability > $threshold) {
        $qualifying[$key] = $probability;
      }
    }
    return $qualifying;
  }

  /**
   * {@inheritdoc}
   */
  public function verifyValue(ContentEntityInterface $entity, $value, FieldDefinitionInterface $fieldDefinition, array $automatorConfig) {
    return (is_string($value) || is_int($value)) && in_array((string) $value, array_map('strval', array_keys($this->allowedValues($entity, $fieldDefinition))), TRUE);
  }

}
