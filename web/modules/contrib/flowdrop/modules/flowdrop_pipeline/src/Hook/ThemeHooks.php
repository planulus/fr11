<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Theme hook implementations for the flowdrop_pipeline module.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class ThemeHooks {

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   The theme definitions.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'flowdrop_pipeline' => [
        'render element' => 'elements',
      ],
    ];
  }

}
