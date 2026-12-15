<?php

/**
 * @file
 * Hooks and extension points provided by the FlowDrop module.
 */

declare(strict_types=1);

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the discovered dashboard card definitions.
 *
 * Cards are declared in `MODULE.flowdrop_dashboard_cards.yml`. Use this hook to
 * reorder, relabel, or remove cards declared by another module — a distribution
 * hiding a feature it does not ship, for instance — without patching the module
 * that declared them.
 *
 * @param array<string, array<string, mixed>> $cards
 *   Card definitions keyed by plugin ID. Each definition has the keys listed in
 *   \Drupal\flowdrop\Dashboard\DashboardCardManager::$defaults.
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardCardManager
 */
function hook_flowdrop_dashboard_cards_alter(array &$cards): void {
  // Move the workflow card to the top of every section it appears in.
  if (isset($cards['flowdrop_workflow.workflows'])) {
    $cards['flowdrop_workflow.workflows']['weight'] = -100;
  }

  // Hide a card this site has no use for.
  unset($cards['flowdrop_runtime.snapshots']);
}

/**
 * Alters the discovered dashboard pages and sections.
 *
 * Pages and sections are declared under the `pages:` and `sections:` keys of
 * `MODULE.flowdrop_dashboard.yml`.
 *
 * @param array{pages: array<string, array<string, mixed>>, sections: array<string, array<string, mixed>>} $layout
 *   The declared layout, before it is turned into value objects.
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardLayoutRepository
 */
function hook_flowdrop_dashboard_layout_alter(array &$layout): void {
  // Retitle a section.
  if (isset($layout['sections']['flowdrop.manage'])) {
    $layout['sections']['flowdrop.manage']['title'] = 'Operations';
  }

  // Drop a section. Its cards disappear with it unless they also belong
  // elsewhere.
  unset($layout['sections']['flowdrop.quick_actions']);
}

/**
 * Alters FlowDrop's runtime data retention declarations.
 *
 * The declaration is descriptive: it names the age field, status vocabulary
 * and payload columns of every runtime entity type FlowDrop writes, so the
 * retention report can say what is stored and what a policy would match.
 * Nothing acts on it — no row is deleted, nulled or rewritten in this
 * release, whatever a retention mode is set to.
 *
 * Use this hook to declare an entity type your own module writes per run, or
 * to correct a declaration when you have changed the shape of one FlowDrop
 * ships. Removing an entry only removes it from the report.
 *
 * `terminal_statuses` and `non_terminal_statuses` are resolved from
 * `status_enum` *after* this hook runs, and only for entries that do not
 * already carry them. Repointing `status_enum` at a different vocabulary
 * therefore works, and so does stating the two lists outright; do not do
 * both for the same entry.
 *
 * @param array<string, array<string, mixed>> $info
 *   Declarations keyed by entity type ID. Each declaration has the keys
 *   documented on \Drupal\flowdrop\Retention\RetentionInfoInterface, whose
 *   `@phpstan-type RetentionDeclaration` is the authoritative shape.
 *
 * @internal
 *   The declaration shape is not stable API in this release. Retention is
 *   report-only until the sweeper ships, and the keys may change with it.
 *
 * @see \Drupal\flowdrop\Retention\RetentionInfoInterface
 * @see \Drupal\flowdrop\Retention\RetentionInfo
 */
function hook_flowdrop_retention_info_alter(array &$info): void {
  // Treat a distribution's own run log like FlowDrop's own runtime data.
  // Stating the status lists here means `status_enum` is never consulted.
  $info['mymodule_run_log'] = [
    'entity_type' => 'mymodule_run_log',
    'label' => new \Drupal\Core\StringTranslation\TranslatableMarkup('Run log'),
    'kind' => \Drupal\flowdrop\Retention\RetentionInfoInterface::KIND_POLICY,
    'age_field' => 'created',
    'expiry_field' => NULL,
    'status_field' => 'status',
    'status_enum' => NULL,
    'terminal_statuses' => ['done', 'error'],
    'non_terminal_statuses' => ['queued', 'running'],
    'failure_statuses' => ['error'],
    'payload_fields' => ['payload'],
    'config_key' => NULL,
  ];

  // Point an existing entry at your own vocabulary instead. The two status
  // lists are absent at this point, so they are resolved from the class you
  // name here.
  $info['state_checkpoint']['status_field'] = 'run_status';
  $info['state_checkpoint']['status_enum'] = '\Drupal\mymodule\Enum\RunStatus';

  // Stop reporting on a store you manage yourself.
  unset($info['flowdrop_memory_record']);
}

/**
 * @} End of "addtogroup hooks".
 */

/**
 * @defgroup flowdrop_dashboard FlowDrop dashboard extension API
 * @{
 * Adding cards, sections, and pages to the FlowDrop dashboard.
 *
 * The dashboard is assembled from declarations, not from a controller that
 * knows every module. Anything that ships a FlowDrop feature contributes its
 * own card, and the base module never has to be told the feature exists.
 *
 * @section cards Adding a card
 *
 * Most cards are a labelled link to a route and need no PHP. Declare one in
 * `MODULE.flowdrop_dashboard_cards.yml`:
 *
 * @code
 * mymodule.reports:
 *   sections:
 *     - flowdrop.manage
 *   title: 'Reports'
 *   description: 'Review workflow execution reports'
 *   route_name: mymodule.reports
 *   icon: job
 *   weight: 40
 * @endcode
 *
 * If the route does not exist, or the current user cannot access it, the card
 * is not rendered. That is the supported way for an optional integration to say
 * "not available here" — no module-existence check required.
 *
 * @section counts Adding a card that counts something
 *
 * Point `class` at EntityCollectionCard and name an entity type. The collection
 * route, the count, and the cache tags all follow from the entity type:
 *
 * @code
 * mymodule.reports:
 *   class: Drupal\flowdrop\Plugin\DashboardCard\EntityCollectionCard
 *   sections:
 *     - flowdrop.stats
 *     - flowdrop.manage
 *   entity_type: mymodule_report
 *   title: 'Reports'
 *   description: 'Review workflow execution reports'
 *   icon: job
 * @endcode
 *
 * To count a subset, subclass it and override `countQuery()`.
 *
 * @section sections Sections and presentation
 *
 * A section owns the presentation, so listing a card in both `flowdrop.stats`
 * and `flowdrop.manage` renders it as a stat tile and as a link card from one
 * declaration. `sections` also accepts a mapping when a card needs a different
 * position in each section:
 *
 * @code
 * sections:
 *   flowdrop.stats: 80
 *   flowdrop.configure: 10
 * @endcode
 *
 * Sections and pages are declared in `MODULE.flowdrop_dashboard.yml`. Adding
 * a page means declaring it there and adding a route whose `page` default
 * matches:
 *
 * @code
 * mymodule.reports_dashboard:
 *   path: '/admin/flowdrop/reports'
 *   defaults:
 *     _controller: '\Drupal\flowdrop\Controller\FlowDropDashboardController::page'
 *     _title: 'Reports'
 *     page: 'reports'
 *   requirements:
 *     _permission: 'administer flowdrop'
 * @endcode
 *
 * @section cacheability Cacheability is part of the contract
 *
 * A card's cache tags and contexts are merged into the page. Whatever a card
 * reads to produce its label, count, URL, or access result must be reflected
 * there — a card that under-reports its dependencies will be served stale. The
 * base class declares `user.permissions` for everyone, and EntityCollectionCard
 * adds the entity type's list cache tags, so the common cases are covered
 * without the implementer thinking about it.
 *
 * @section icons Icons
 *
 * Cards name an icon; the name resolves to an SVG file declared in
 * `MODULE.flowdrop_dashboard_icons.yml`:
 *
 * @code
 * report: icons/report.svg
 * @endcode
 *
 * Unknown names render no icon rather than failing.
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardCardInterface
 * @see \Drupal\flowdrop\Plugin\DashboardCard\StaticCard
 * @see \Drupal\flowdrop\Plugin\DashboardCard\EntityCollectionCard
 * @}
 */
