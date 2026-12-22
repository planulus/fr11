<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the explorers hub template.
 *
 * @group ai_api_explorer
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ExplorerHubTemplateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai', 'ai_api_explorer'];

  /**
   * Renders the hub summary for the given counts.
   */
  private function summary(int $ready, int $missing): string {
    $build = [
      '#theme' => 'ai_api_explorer_hub',
      '#ready_count' => $ready,
      '#missing_count' => $missing,
      '#total' => $ready + $missing,
    ];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    preg_match('@<p class="aie-hub__summary">(.*?)</p>@s', $html, $match);
    return trim(preg_replace('/\s+/', ' ', strip_tags($match[1] ?? '')));
  }

  /**
   * Tests that the summary counts read right for one and for many.
   */
  public function testSummaryPlurals(): void {
    $this->assertSame('1 ready to use 1 needs a provider', $this->summary(1, 1));
    $this->assertSame('2 ready to use 3 need a provider', $this->summary(2, 3));
    $this->assertSame('0 ready to use', $this->summary(0, 0));
  }

  /**
   * Tests that the hub preprocess runs without the Drupal 11.3 deprecation.
   *
   * Core still calls a template_preprocess_HOOK() function that the theme
   * hook does not name, but deprecates it, and Drupal 12 no longer calls it.
   */
  public function testHubPreprocessIsNotDeprecated(): void {
    $deprecations = [];
    set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
      $deprecations[] = $message;
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      $registry = $this->container->get('theme.registry');
      $registry->reset();
      $registry->get();
    }
    finally {
      restore_error_handler();
    }
    $this->assertSame([], preg_grep('/template_preprocess_ai_api_explorer_hub\(\)/', $deprecations));

    // The preprocess adds the search icon.
    $build = ['#theme' => 'ai_api_explorer_hub'];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertMatchesRegularExpression('@<label class="aie-hub__search">.*?<svg@s', $html);
  }

}
