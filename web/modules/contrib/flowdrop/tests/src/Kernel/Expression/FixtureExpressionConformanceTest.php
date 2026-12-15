<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Expression;

use PHPUnit\Framework\Attributes\Group;

/**
 * Runs the in-tree expression fixtures against the evaluator plugins.
 */
#[Group('flowdrop')]
class FixtureExpressionConformanceTest extends ExpressionConformanceTestBase {

  /**
   * {@inheritdoc}
   */
  protected static function fixtureDirectories(): array {
    return [dirname(__DIR__, 3) . '/fixtures/expressions'];
  }

}
