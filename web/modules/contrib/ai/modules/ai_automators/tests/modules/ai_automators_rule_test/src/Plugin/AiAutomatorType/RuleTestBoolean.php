<?php

namespace Drupal\ai_automators_rule_test\Plugin\AiAutomatorType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_automators\Attribute\AiAutomatorType;
use Drupal\ai_automators\PluginBaseClasses\Boolean;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;

/**
 * A boolean rule supplied by a module other than AI Automators.
 */
#[AiAutomatorType(
  id: 'ai_automators_rule_test_boolean',
  label: new TranslatableMarkup('Test: Boolean'),
  field_rule: 'boolean',
  target: '',
)]
class RuleTestBoolean extends Boolean implements AiAutomatorTypeInterface {

  /**
   * {@inheritDoc}
   */
  public $title = 'Test: Boolean';

}
