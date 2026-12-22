<?php

namespace Drupal\ai_automators\PluginBaseClasses;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai_automators\Rulehelpers\DecisionQuestionBuilder;

/**
 * Fills a boolean field from one noul (true/false) question.
 */
class DecisionBoolean extends DecisionRuleBase {

  /**
   * {@inheritdoc}
   *
   * Preserve AI Automators' treatment of an unchecked default as unfilled.
   */
  public function checkIfEmpty(array $value, array $automatorConfig = []) {
    return empty($value[0]['value']) ? [] : $value;
  }

  /**
   * {@inheritdoc}
   */
  public function helpText() {
    return "Asks one noul (true/false) question about the base field text. Stores TRUE when the probability of \"true\" is above the true threshold, FALSE when it is below the false threshold, and nothing in between. The text is sent as state, so the prompt is just the question.";
  }

  /**
   * {@inheritdoc}
   */
  public function placeholderText() {
    return "Does the content mention Pippi Longstocking?";
  }

  /**
   * {@inheritdoc}
   */
  public function extraFormFields(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, FormStateInterface $formState, array $defaultValues = []) {
    $form = parent::extraFormFields($entity, $fieldDefinition, $formState, $defaultValues);
    $form['automator_decision_threshold'] = [
      '#type' => 'number',
      '#title' => $this->t('True threshold'),
      '#description' => $this->t('Store TRUE when the probability of "true" is above this value. 0.5 means "more likely than not". Values near 0.5 mean the model cannot tell: raise it when a wrong TRUE is costlier than a wrong FALSE.'),
      '#default_value' => $defaultValues['automator_decision_threshold'] ?? 0.5,
      '#min' => 0,
      '#max' => 0.99,
      '#step' => 0.01,
      '#weight' => 20,
    ];
    $form['automator_decision_false_threshold'] = [
      '#type' => 'number',
      '#title' => $this->t('False threshold'),
      '#description' => $this->t('Store FALSE when the probability of "true" is below this value. At or between the two thresholds the model is undecided and the field keeps its current values. 0 never stores FALSE. Must not exceed the true threshold.'),
      '#default_value' => $defaultValues['automator_decision_false_threshold'] ?? 0.5,
      '#min' => 0,
      '#max' => 1,
      '#step' => 0.01,
      '#weight' => 21,
    ];
    $form['automator_decision_instructions'] = $this->decisionInstructionsFormField($defaultValues);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigValues($form, FormStateInterface $formState) {
    parent::validateConfigValues($form, $formState);
    $true = $this->clampProbability($formState->getValue('automator_decision_threshold'), 0.5);
    $false = $this->clampProbability($formState->getValue('automator_decision_false_threshold'), 0.5);
    if ($false > $true) {
      $formState->setErrorByName('automator_decision_false_threshold', $this->t('The false threshold must not exceed the true threshold.'));
    }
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
    $requests = $this->buildDecisionRequests($entity, $fieldDefinition, $automatorConfig);
    if ($requests === []) {
      return [];
    }
    $instance = $this->prepareLlmInstance('decision', $automatorConfig);
    $true_threshold = $this->clampProbability($automatorConfig['decision_threshold'] ?? NULL, 0.5);
    $false_threshold = min($true_threshold, $this->clampProbability($automatorConfig['decision_false_threshold'] ?? NULL, 0.5));
    $cardinality = $fieldDefinition->getFieldStorageDefinition()->getCardinality();

    $values = [];
    foreach ($requests as $request) {
      $input = new DecisionInput($request['state'], DecisionQuestionBuilder::build('boolean', $request['instructions']));
      $response = $this->runDecision($instance, $automatorConfig, $input, $entity, $request['instructions']);
      if ($response->isRefused('answer')) {
        // Refused, so nothing is known; keep the whole field as when undecided.
        return [];
      }
      $answer = $response->getNoul('answer');
      if ($answer->isLikely($true_threshold)) {
        $values[] = TRUE;
      }
      elseif ($answer->getProbability() < $false_threshold) {
        $values[] = FALSE;
      }
      else {
        // Undecided. Values map to source items by position, so keep the
        // whole field rather than shift the rest.
        return [];
      }
      if ($cardinality > 0 && count($values) >= $cardinality) {
        break;
      }
    }
    return $this->limitValues($values, $fieldDefinition);
  }

  /**
   * {@inheritdoc}
   */
  public function verifyValue(ContentEntityInterface $entity, $value, FieldDefinitionInterface $fieldDefinition, array $automatorConfig) {
    return is_bool($value);
  }

}
