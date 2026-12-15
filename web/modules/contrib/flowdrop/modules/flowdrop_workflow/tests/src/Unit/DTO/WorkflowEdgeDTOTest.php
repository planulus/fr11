<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\DTO;

use Drupal\flowdrop_workflow\DTO\WorkflowEdgeDTO;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests WorkflowEdgeDTO's handle-derived classification.
 *
 * Trigger detection must be a suffix-exact match on "-input-trigger" (via
 * EdgePortClassifier): a substring match would misclassify any port whose name
 * merely starts with "trigger", silently removing its edge from the data-edge
 * set the orchestrator maps inputs from.
 *
 * @group flowdrop_workflow
 */
#[CoversClass(WorkflowEdgeDTO::class)]
class WorkflowEdgeDTOTest extends UnitTestCase {

  /**
   * Builds an edge DTO from a raw edge with the given target handle.
   */
  private function edgeWithTargetHandle(string $targetHandle): WorkflowEdgeDTO {
    return WorkflowEdgeDTO::fromArray([
      'id' => 'e1',
      'source' => 'a',
      'target' => 'b',
      'sourceHandle' => 'a-output-result',
      'targetHandle' => $targetHandle,
    ]);
  }

  /**
   * An edge into the reserved trigger input is a trigger edge.
   */
  public function testTriggerInputIsTriggerEdge(): void {
    $edge = $this->edgeWithTargetHandle('b-input-trigger');
    $this->assertTrue($edge->isTrigger());
    $this->assertSame('trigger', $edge->getTargetPortName());
  }

  /**
   * A port whose name merely starts with "trigger" is a data edge.
   */
  public function testTriggerPrefixedPortIsNotTriggerEdge(): void {
    $edge = $this->edgeWithTargetHandle('b-input-trigger_config');
    $this->assertFalse($edge->isTrigger());
    $this->assertSame('trigger_config', $edge->getTargetPortName());
  }

  /**
   * Port and branch names are split on the first direction marker.
   */
  public function testPortNamesExtractedFromHandles(): void {
    $edge = $this->edgeWithTargetHandle('b-input-message');
    $this->assertSame('result', $edge->getSourcePortName());
    $this->assertSame('result', $edge->getBranchName());
    $this->assertSame('message', $edge->getTargetPortName());
  }

}
