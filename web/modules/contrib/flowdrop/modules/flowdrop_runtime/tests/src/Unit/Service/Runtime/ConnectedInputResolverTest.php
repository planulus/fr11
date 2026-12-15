<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_runtime\Service\Runtime\ConnectedInputResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the shared trail-based resolution of a tool's wired inputs.
 */
#[CoversClass(ConnectedInputResolver::class)]
#[Group('flowdrop_runtime')]
class ConnectedInputResolverTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * A completed job double.
   *
   * @param int $id
   *   The job id.
   * @param string $nodeId
   *   The node the job ran.
   * @param array<string, mixed> $output
   *   The job's output data.
   */
  private function job(int $id, string $nodeId, array $output): FlowDropJobInterface {
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn($id);
    $job->getNodeId()->willReturn($nodeId);
    $job->getOutputData()->willReturn($output);
    return $job->reveal();
  }

  /**
   * The newest completed job per node wins; a port a source lacks is absent.
   *
   * Covers spec-registry: RT-TOOL-13 (pinned values come from the latest run
   * of the feeding node).
   */
  public function testNewestJobPerNodeWinsAndMissingPortsStayAbsent(): void {
    $jobs = [
      $this->job(1, 'brand', ['value' => 'old']),
      $this->job(3, 'brand', ['value' => 'new']),
      $this->job(2, 'other', ['text' => 'x']),
    ];
    $connected = [
      'url' => [['node_id' => 'brand', 'port' => 'value']],
      'query' => [['node_id' => 'other', 'port' => 'missing']],
      'lang' => [['node_id' => 'never_ran', 'port' => 'value']],
    ];

    $this->assertSame(['url' => 'new'], ConnectedInputResolver::pinFromJobs($connected, $jobs));
  }

  /**
   * With two sources on one port, the one that ran most recently wins.
   */
  public function testLatestSourceWinsOnMultiSourcePort(): void {
    $jobs = [
      $this->job(5, 'a', ['out' => 'from a']),
      $this->job(9, 'b', ['out' => 'from b']),
    ];
    $connected = ['url' => [['node_id' => 'a', 'port' => 'out'], ['node_id' => 'b', 'port' => 'out']]];

    $this->assertSame(['url' => 'from b'], ConnectedInputResolver::pinFromJobs($connected, $jobs));
  }

  /**
   * A NULL output is a value: it is pinned, not treated as absent.
   */
  public function testNullOutputIsPinned(): void {
    $jobs = [$this->job(1, 'a', ['out' => NULL])];
    $connected = ['url' => [['node_id' => 'a', 'port' => 'out']]];

    $this->assertSame(['url' => NULL], ConnectedInputResolver::pinFromJobs($connected, $jobs));
  }

}
