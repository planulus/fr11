<?php

namespace Drupal\ai_automators\Plugin\AiAutomatorType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_automators\Attribute\AiAutomatorType;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;
use Drupal\ai_automators\PluginBaseClasses\DecisionChoice;

/**
 * The Decision: List automator for list_string fields.
 */
#[AiAutomatorType(
  id: 'decision_list_string',
  label: new TranslatableMarkup('Decision: List'),
  field_rule: 'list_string',
  target: '',
)]
class DecisionListString extends DecisionChoice implements AiAutomatorTypeInterface {

  /**
   * {@inheritdoc}
   */
  public $title = 'Decision: List';

}
