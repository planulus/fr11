<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel\Conformance;

/**
 * Runs the in-tree conformance fixtures against the default orchestrator.
 *
 * @group flowdrop_runtime
 */
class FixtureConformanceTest extends ConformanceTestBase {

  /**
   * {@inheritdoc}
   */
  protected static function fixtureDirectories(): array {
    return [dirname(__DIR__, 3) . '/fixtures/conformance'];
  }

}
