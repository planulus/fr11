<?php

/**
 * @file
 * Defines theme functions for the Search API module.
 *
 * The preprocessing itself lives in
 * \Drupal\search_api\Hook\SearchApiThemeHooks, registered on the theme hooks
 * with the "initial preprocess" key. That key only exists as of Drupal 11.2,
 * so these functions remain for the older versions this module still supports:
 * they are what core discovers there. On 11.2 and newer, core skips discovery
 * of template_preprocess_HOOK() for any hook declaring the key, so nothing
 * below is ever called and no deprecation is triggered.
 *
 * @see \Drupal\search_api\Hook\SearchApiThemeHooks
 * @see \Drupal\search_api\Hook\SearchApiHooks::theme()
 * @see https://www.drupal.org/node/3504125
 *
 * @todo Remove once we depend on Drupal 11.2+.
 */

use Drupal\search_api\Hook\SearchApiThemeHooks;

/**
 * Prepares variables for search_api_admin_fields_table form templates.
 *
 * Default template: search-api-admin-fields-table.html.twig.
 *
 * @param array $variables
 *   Associative array of template variables.
 */
function template_preprocess_search_api_admin_fields_table(array &$variables) {
  \Drupal::classResolver(SearchApiThemeHooks::class)
    ->preprocessSearchApiAdminFieldsTable($variables);
}

/**
 * Prepares variables for search_api_admin_data_type_table templates.
 *
 * Default template: search-api-admin-data-type-table.html.twig.
 *
 * @param array $variables
 *   Associative array of template variables.
 */
function template_preprocess_search_api_admin_data_type_table(array &$variables) {
  \Drupal::classResolver(SearchApiThemeHooks::class)
    ->preprocessSearchApiAdminDataTypeTable($variables);
}

/**
 * Prepares variables for search_api_server templates.
 *
 * Default template: search-api-server.html.twig.
 *
 * @param array $variables
 *   Associative array of template variables.
 */
function template_preprocess_search_api_server(array &$variables) {
  \Drupal::classResolver(SearchApiThemeHooks::class)
    ->preprocessSearchApiServer($variables);
}

/**
 * Prepares variables for search_api_index templates.
 *
 * Default template: search-api-index.html.twig.
 *
 * @param array $variables
 *   Associative array of template variables.
 */
function template_preprocess_search_api_index(array &$variables) {
  \Drupal::classResolver(SearchApiThemeHooks::class)
    ->preprocessSearchApiIndex($variables);
}
