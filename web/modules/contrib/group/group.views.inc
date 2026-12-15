<?php

/**
 * @file
 * Contains Views hooks.
 */

use Drupal\Core\Hook\Attribute\LegacyHook;
use Drupal\group\Hook\ViewsHooks;

/**
 * Implements hook_views_data_alter().
 */
#[LegacyHook]
function group_views_data_alter(array &$data) {
  \Drupal::service(ViewsHooks::class)->viewsDataAlter($data);
}
