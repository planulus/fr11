<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\DTO\JsApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\JsApi\Edge;

/**
 * Tests the JsApi transport Edge value object.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(Edge::class)]
class EdgeTest extends UnitTestCase {

  /**
   * Tests the JsApi Edge DTO.
   */
  public function testReadsCamelCaseTransportKeys(): void {
    $edge = Edge::fromArray([
      'id' => 'e1',
      'source' => 'a.1',
      'target' => 'b.1',
      'sourceHandle' => 'a.1-output-text',
      'targetHandle' => 'b.1-input-message',
      'data' => ['edgeType' => 'data'],
    ]);

    $this->assertSame('e1', $edge->getId());
    $this->assertSame('a.1', $edge->getSource());
    $this->assertSame('b.1', $edge->getTarget());
    $this->assertSame('a.1-output-text', $edge->getSourceHandle());
    $this->assertSame('b.1-input-message', $edge->getTargetHandle());
    $this->assertSame(['edgeType' => 'data'], $edge->getData());
  }

  /**
   * No wire key is structurally required; absent ones default.
   *
   * The transport shape never rejects an edge for being incomplete — reading
   * is total. An absent string key becomes '' and absent data becomes [], and
   * the resulting empty endpoints are then reported by the validator as
   * missing endpoints (R8) rather than as a parse failure here.
   *
   * Covers spec-registry: EDGE-2 (absent wire keys default to '' / [])
   */
  public function testDefaultsForMissingKeys(): void {
    $edge = Edge::fromArray([]);

    $this->assertSame('', $edge->getId());
    $this->assertSame('', $edge->getSource());
    $this->assertSame('', $edge->getTarget());
    $this->assertSame('', $edge->getSourceHandle());
    $this->assertSame('', $edge->getTargetHandle());
    $this->assertSame([], $edge->getData());
  }

  /**
   * Tests fromArray().
   */
  public function testNonArrayDataCoercesToEmptyArray(): void {
    $edge = Edge::fromArray(['data' => 'not-an-array']);
    $this->assertSame([], $edge->getData());
  }

  /**
   * Tests toArray() and fromArray().
   */
  public function testRoundTripsThroughCamelCase(): void {
    $camel = [
      'id' => 'e1',
      'source' => 'a.1',
      'target' => 'b.1',
      'sourceHandle' => 'a.1-output-text',
      'targetHandle' => 'b.1-input-message',
      'data' => ['edgeType' => 'data'],
    ];

    $this->assertSame($camel, Edge::fromArray($camel)->toArray());
  }

}
