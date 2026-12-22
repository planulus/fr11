<?php

namespace Drupal\ai_automators\Plugin\AiAutomatorType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_automators\Attribute\AiAutomatorType;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;
use Drupal\ai_automators\PluginBaseClasses\DecisionScore;

/**
 * The Decision: Float automator for float fields.
 */
#[AiAutomatorType(
  id: 'decision_float',
  label: new TranslatableMarkup('Decision: Float'),
  field_rule: 'float',
  target: '',
)]
class DecisionFloat extends DecisionScore implements AiAutomatorTypeInterface {

  /**
   * {@inheritdoc}
   */
  public $title = 'Decision: Float';

}
