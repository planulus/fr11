<?php

namespace Drupal\ai_automators\Plugin\AiAutomatorType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_automators\Attribute\AiAutomatorType;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;
use Drupal\ai_automators\PluginBaseClasses\DecisionChoice;

/**
 * The Decision: List automator for list_integer fields.
 */
#[AiAutomatorType(
  id: 'decision_list_integer',
  label: new TranslatableMarkup('Decision: List'),
  field_rule: 'list_integer',
  target: '',
)]
class DecisionListInteger extends DecisionChoice implements AiAutomatorTypeInterface {

  /**
   * {@inheritdoc}
   */
  public $title = 'Decision: List';

}
