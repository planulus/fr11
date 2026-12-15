<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline_context_keys_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Stands in for a third-party orchestrator that publishes its own key.
 *
 * It also tries the two things the hook may not do — publish an engine
 * internal (`loop_map`) — so the test can show that is refused.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class ContextKeysHooks {

  /**
   * Implements hook_flowdrop_pipeline_published_context_keys_alter().
   *
   * @param list<string> $keys
   *   The top-level execution-context keys the pipeline payload serves.
   */
  #[Hook('flowdrop_pipeline_published_context_keys_alter')]
  public function publishedContextKeysAlter(array &$keys): void {
    $keys[] = 'acme_orchestrator';
    $keys[] = 'loop_map';
  }

}
