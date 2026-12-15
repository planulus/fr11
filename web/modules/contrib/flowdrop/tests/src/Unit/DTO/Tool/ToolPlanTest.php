<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\DTO\Tool;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the ToolPlan / ToolRef round trip through their array form.
 *
 * The plan is persisted on the pipeline as JSON and rebuilt by queue workers
 * and interrupt resumes, so the array form must be lossless and a plan from
 * an unknown version must be refused rather than misread.
 */
#[CoversClass(ToolPlan::class)]
#[CoversClass(ToolRef::class)]
#[CoversClass(ToolPlanBinding::class)]
#[Group('flowdrop')]
class ToolPlanTest extends UnitTestCase {

  /**
   * A plan survives toArray()/fromArray() with every ref shape intact.
   *
   * Covers spec-registry: RT-TOOL-11 (the plan round-trips losslessly).
   */
  public function testRoundTripIsLossless(): void {
    $plan = (new ToolPlan())
      ->withConsumer('agent_1', [
        ToolRef::node('search_1'),
        ToolRef::node('fetch_1', ['url' => [['node_id' => 'brand_1', 'port' => 'value']]]),
        ToolRef::externalNode('parent_wf', 'http_1', ['url' => 'https://a.example'], [
          'url' => [['node_id' => 'cfg_1', 'port' => 'text']],
        ]),
      ], [
        ['bound_by' => ToolPlan::BOUND_BY_EDGES],
        [
          'bound_by' => ToolPlan::BOUND_BY_PARENT,
          'workflow_id' => 'parent_wf',
          'node_id' => 'sub_1',
          'execution_id' => '42',
        ],
      ]);

    $array = $plan->toArray();
    $this->assertSame(ToolPlan::VERSION, $array['v']);

    // Through JSON, as the pipeline field stores it.
    $decoded = json_decode(json_encode($array, JSON_THROW_ON_ERROR), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertIsArray($decoded);
    $stringKeyed = [];
    foreach ($decoded as $key => $value) {
      $stringKeyed[(string) $key] = $value;
    }
    $rebuilt = ToolPlan::fromArray($stringKeyed);

    $this->assertSame($array, $rebuilt->toArray());
    $this->assertSame(['agent_1'], $rebuilt->consumerIds());
    $refs = $rebuilt->getRefs('agent_1');
    $this->assertCount(3, $refs);
    $this->assertSame('search_1', $refs[0]->invokerId());
    $this->assertFalse($refs[0]->isExternal());
    $this->assertSame(['url' => [['node_id' => 'brand_1', 'port' => 'value']]], $refs[1]->connected);
    $this->assertTrue($refs[2]->isExternal());
    $this->assertSame('parent_wf::http_1', $refs[2]->invokerId());
    $this->assertSame(['url' => 'https://a.example'], $refs[2]->pinnedArgs);
    $this->assertSame(['url'], $refs[2]->pinnedNames());
    $this->assertSame(ToolPlan::BOUND_BY_PARENT, $rebuilt->getProvenance('agent_1')[1]['bound_by']);
  }

  /**
   * A plain node ref serialises to exactly two keys.
   *
   * The common case (every tool an author wires) must not grow optional keys
   * it does not use; the persisted plan stays small and diff-friendly.
   */
  public function testPlainNodeRefIsTwoKeys(): void {
    $this->assertSame(
      ['source' => 'node', 'node_id' => 'search_1'],
      ToolRef::node('search_1')->toArray(),
    );
  }

  /**
   * A node the plan knows nothing about hydrates to nothing.
   */
  public function testUnknownConsumerHasNoRefs(): void {
    $plan = (new ToolPlan())->withConsumer('agent_1', [ToolRef::node('t')], []);

    $this->assertFalse($plan->hasConsumer('other'));
    $this->assertSame([], $plan->getRefs('other'));
    $this->assertSame([], $plan->getProvenance('other'));
    $this->assertFalse($plan->isEmpty());
    $this->assertTrue((new ToolPlan())->isEmpty());
  }

  /**
   * A consumer's readiness list round-trips and is absent when empty.
   *
   * Covers spec-registry: RT-TOOL-13 (tool readiness is decided on the plan).
   */
  public function testWaitsForRoundTrips(): void {
    $plan = (new ToolPlan())
      ->withConsumer(
        'agent_1',
        [ToolRef::node('fetch_1')],
        [['bound_by' => ToolPlan::BOUND_BY_EDGES]],
        ['brand_1', 'brand_1', 'cfg_1'],
      )
      ->withConsumer('agent_2', [ToolRef::node('calc_1')], [['bound_by' => ToolPlan::BOUND_BY_EDGES]]);

    $this->assertSame(['brand_1', 'cfg_1'], $plan->getWaitsFor('agent_1'));
    $this->assertSame([], $plan->getWaitsFor('agent_2'));
    $this->assertSame([], $plan->getWaitsFor('nobody'));

    $array = $plan->toArray();
    $this->assertSame(['brand_1', 'cfg_1'], $array['consumers']['agent_1']['waits_for'] ?? NULL);
    $this->assertArrayNotHasKey('waits_for', $array['consumers']['agent_2']);

    $rebuilt = ToolPlan::fromArray($array);
    $this->assertSame(['brand_1', 'cfg_1'], $rebuilt->getWaitsFor('agent_1'));
    $this->assertSame($array, $rebuilt->toArray());
  }

  /**
   * A malformed readiness list is refused rather than read as empty.
   */
  public function testMalformedWaitsForIsRefused(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('waits_for');
    ToolPlan::fromArray([
      'v' => 1,
      'consumers' => ['a' => ['refs' => [], 'provenance' => [], 'waits_for' => 'brand_1']],
    ]);
  }

  /**
   * A plan written by an unknown version is refused, not misread.
   */
  public function testUnknownVersionIsRefused(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('version 99');
    ToolPlan::fromArray(['v' => 99, 'consumers' => []]);
  }

  /**
   * An external ref without its workflow id is malformed.
   */
  public function testExternalRefRequiresWorkflowId(): void {
    $this->expectException(\InvalidArgumentException::class);
    new ToolRef(ToolRef::SOURCE_EXTERNAL_NODE, 'http_1');
  }

  /**
   * Malformed `connected` entries are dropped on read rather than trusted.
   */
  public function testMalformedConnectedEntriesAreDropped(): void {
    $ref = ToolRef::fromArray([
      'source' => 'node',
      'node_id' => 'fetch_1',
      'connected' => [
        'url' => [['node_id' => 'a', 'port' => 'x'], 'not-a-record', ['node_id' => 7]],
        'q' => 'not-a-list',
      ],
    ]);

    $this->assertSame(['url' => [['node_id' => 'a', 'port' => 'x']]], $ref->connected);
  }

  /**
   * A binding round-trips and exposes its provenance.
   */
  public function testBindingRoundTrips(): void {
    $binding = new ToolPlanBinding('tools', [ToolRef::externalNode('p', 'n', ['url' => 'x'])], [
      'bound_by' => ToolPlan::BOUND_BY_API,
    ]);
    $this->assertSame(ToolPlan::BOUND_BY_API, $binding->boundBy());

    $stamped = $binding->withProvenance('uid', 7);
    $this->assertSame(7, $stamped->provenance['uid']);
    $this->assertSame(ToolPlan::BOUND_BY_API, $stamped->boundBy());

    $rebuilt = ToolPlanBinding::fromArray($stamped->toArray());
    $this->assertSame($stamped->toArray(), $rebuilt->toArray());
    $this->assertSame('p::n', $rebuilt->refs[0]->invokerId());
  }

  /**
   * A binding needs a port and a bound_by.
   */
  public function testBindingRequiresPortAndProvenance(): void {
    $this->expectException(\InvalidArgumentException::class);
    new ToolPlanBinding('tools', [], []);
  }

}
