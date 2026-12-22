<?php

namespace Drupal\ai_automators\PluginBaseClasses;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use Drupal\ai_automators\Rulehelpers\ScoreValueMapper;
use Drupal\ai_automators\Rulehelpers\DecisionQuestionBuilder;

/**
 * Fills a numeric field from a score question over described levels.
 */
class DecisionScore extends DecisionRuleBase {

  /**
   * {@inheritdoc}
   */
  public function helpText() {
    return "Rates the base field text on an ordered scale of levels you describe, then maps the level probabilities onto a number. The text is sent as state, so the prompt is just the question.";
  }

  /**
   * {@inheritdoc}
   */
  public function placeholderText() {
    return "How urgent is the request in the content?";
  }

  /**
   * {@inheritdoc}
   */
  public function extraFormFields(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, FormStateInterface $formState, array $defaultValues = []) {
    $form = parent::extraFormFields($entity, $fieldDefinition, $formState, $defaultValues);
    $form['automator_decision_levels'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Levels'),
      '#description' => $this->t('One level per line, lowest first, with at least @min levels. The selected model may impose a maximum. Describe a concrete situation for each level so they stand on their own.', [
        '@min' => ScoreQuestion::MIN_LEVELS,
      ]),
      '#default_value' => $defaultValues['automator_decision_levels'] ?? DecisionQuestionBuilder::DEFAULT_LEVELS,
      '#ajax' => [
        'callback' => [static::class, 'loadModelsAjaxCallback'],
        'wrapper' => 'provider_ajax_wrapper',
        'event' => 'change',
      ],
      '#rows' => 5,
      '#weight' => 20,
    ];
    $form['automator_decision_level_values'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Level values'),
      '#description' => $this->t('Optional numeric value per level, one per line in the same order. Leave empty to use the level index (0, 1, 2, ...).'),
      '#default_value' => $defaultValues['automator_decision_level_values'] ?? '',
      '#rows' => 3,
      '#weight' => 21,
    ];
    $form['automator_decision_value_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Value mode'),
      '#options' => [
        ScoreValueMapper::MODE_EXPECTED => $this->t('Expected value (probability-weighted average of the level values)'),
        ScoreValueMapper::MODE_MOST_LIKELY => $this->t('Most likely level value'),
      ],
      '#default_value' => $defaultValues['automator_decision_value_mode'] ?? ScoreValueMapper::MODE_EXPECTED,
      '#weight' => 22,
    ];
    $form['automator_decision_min_confidence'] = $this->minConfidenceFormField($defaultValues, 23);
    $form['automator_decision_instructions'] = $this->decisionInstructionsFormField($defaultValues, 24);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigValues($form, FormStateInterface $formState) {
    parent::validateConfigValues($form, $formState);
    $levels = ScoreValueMapper::parseLines((string) $formState->getValue('automator_decision_levels'));
    if (count($levels) < ScoreQuestion::MIN_LEVELS) {
      $formState->setErrorByName('automator_decision_levels', $this->t('Provide at least @min levels, one per line.', [
        '@min' => ScoreQuestion::MIN_LEVELS,
      ]));
    }
    $raw_values = ScoreValueMapper::parseLines((string) $formState->getValue('automator_decision_level_values'));
    if ($raw_values !== []) {
      if (count($raw_values) !== count($levels)) {
        $formState->setErrorByName('automator_decision_level_values', $this->t('Provide exactly one value per level (@count), or leave the field empty.', ['@count' => count($levels)]));
      }
      foreach ($raw_values as $value) {
        if (!is_numeric($value) || !is_finite((float) $value)) {
          $formState->setErrorByName('automator_decision_level_values', $this->t('Level values must be numeric; "@value" is not.', ['@value' => $value]));
          break;
        }
      }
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
    $levels = ScoreValueMapper::parseLines((string) ($automatorConfig['decision_levels'] ?? ''));
    if (count($levels) < ScoreQuestion::MIN_LEVELS) {
      return [];
    }
    $requests = $this->buildDecisionRequests($entity, $fieldDefinition, $automatorConfig);
    if ($requests === []) {
      return [];
    }
    $instance = $this->prepareLlmInstance('decision', $automatorConfig);
    $level_values = ScoreValueMapper::parseNumericLines((string) ($automatorConfig['decision_level_values'] ?? ''));
    $mode = ($automatorConfig['decision_value_mode'] ?? '') === ScoreValueMapper::MODE_MOST_LIKELY ? ScoreValueMapper::MODE_MOST_LIKELY : ScoreValueMapper::MODE_EXPECTED;
    $integer = $fieldDefinition->getType() === 'integer';
    $min_confidence = $this->clampProbability($automatorConfig['decision_min_confidence'] ?? NULL, 0.0);
    $cardinality = $fieldDefinition->getFieldStorageDefinition()->getCardinality();

    $values = [];
    foreach ($requests as $request) {
      $input = new DecisionInput($request['state'], DecisionQuestionBuilder::build('float', $request['instructions'], levels: $levels));
      $response = $this->runDecision($instance, $automatorConfig, $input, $entity, $request['instructions']);
      if ($response->isRefused('score')) {
        // Refused, so nothing is known; keep the whole field.
        return [];
      }
      $answer = $response->getScore('score');
      // A spread-out distribution yields a precise-looking but unsupported
      // value; abstain rather than store it. Values map to source items by
      // position, so keep the whole field rather than shift the rest.
      if (!$answer->isConfident($min_confidence)) {
        return [];
      }
      $value = ScoreValueMapper::map($answer, $level_values, $mode);
      $values[] = $integer ? (int) round($value) : $value;
      if ($cardinality > 0 && count($values) >= $cardinality) {
        break;
      }
    }
    return $this->limitValues($values, $fieldDefinition);
  }

  /**
   * {@inheritdoc}
   *
   * Configured minimum and maximum values are inclusive.
   */
  public function verifyValue(ContentEntityInterface $entity, $value, FieldDefinitionInterface $fieldDefinition, array $automatorConfig) {
    $settings = $fieldDefinition->getSettings();
    if (!is_numeric($value) || !is_finite((float) $value)) {
      return FALSE;
    }
    if (isset($settings['min']) && is_numeric($settings['min']) && $value < $settings['min']) {
      return FALSE;
    }
    if (isset($settings['max']) && is_numeric($settings['max']) && $value > $settings['max']) {
      return FALSE;
    }
    return TRUE;
  }

}
