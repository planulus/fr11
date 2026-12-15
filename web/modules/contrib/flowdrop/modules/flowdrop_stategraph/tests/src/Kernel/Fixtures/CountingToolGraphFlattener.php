<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel\Fixtures;

use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\Service\Tool\ToolGraphFlattenerInterface;

/**
 * Counts flattening calls so a test can assert the plan is built ONCE per run.
 *
 * Swapped in for the real flattener by a kernel test's register(); delegates
 * everything to the wrapped service and only records how often the leaf
 * resolution ran.
 */
final class CountingToolGraphFlattener implements ToolGraphFlattenerInterface {

  /**
   * Number of flattenLeafTools() calls since the last reset.
   */
  public static int $flattenCalls = 0;

  public function __construct(
    private readonly ToolGraphFlattenerInterface $inner,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function flattenLeafTools(string $consumerNodeId, DependencyGraph $graph): array {
    self::$flattenCalls++;
    return $this->inner->flattenLeafTools($consumerNodeId, $graph);
  }

  /**
   * {@inheritdoc}
   */
  public function isPassthrough(string $nodeId, DependencyGraph $graph): bool {
    return $this->inner->isPassthrough($nodeId, $graph);
  }

}
