<?php

namespace Drupal\ai_automators\Plugin\AiAutomatorType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_automators\Attribute\AiAutomatorType;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;
use Drupal\ai_automators\PluginBaseClasses\DecisionScore;

/**
 * The Decision: Decimal automator for decimal fields.
 */
#[AiAutomatorType(
  id: 'decision_decimal',
  label: new TranslatableMarkup('Decision: Decimal'),
  field_rule: 'decimal',
  target: '',
)]
class DecisionDecimal extends DecisionScore implements AiAutomatorTypeInterface {

  /**
   * {@inheritdoc}
   */
  public $title = 'Decision: Decimal';

}
