<?php

namespace Drupal\ai_automators\Plugin\AiAutomatorType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_automators\Attribute\AiAutomatorType;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;
use Drupal\ai_automators\PluginBaseClasses\DecisionBoolean;

/**
 * The Decision: Boolean automator for boolean fields.
 */
#[AiAutomatorType(
  id: 'decision_boolean',
  label: new TranslatableMarkup('Decision: Boolean'),
  field_rule: 'boolean',
  target: '',
)]
class DecisionBooleanField extends DecisionBoolean implements AiAutomatorTypeInterface {

  /**
   * {@inheritdoc}
   */
  public $title = 'Decision: Boolean';

}
