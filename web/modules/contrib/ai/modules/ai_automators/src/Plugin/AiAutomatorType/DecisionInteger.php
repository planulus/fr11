<?php

namespace Drupal\ai_automators\Plugin\AiAutomatorType;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_automators\Attribute\AiAutomatorType;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;
use Drupal\ai_automators\PluginBaseClasses\DecisionScore;

/**
 * The Decision: Integer automator for integer fields.
 */
#[AiAutomatorType(
  id: 'decision_integer',
  label: new TranslatableMarkup('Decision: Integer'),
  field_rule: 'integer',
  target: '',
)]
class DecisionInteger extends DecisionScore implements AiAutomatorTypeInterface {

  /**
   * {@inheritdoc}
   */
  public $title = 'Decision: Integer';

}
