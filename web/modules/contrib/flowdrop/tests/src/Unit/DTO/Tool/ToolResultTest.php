<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\DTO\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\Tool\ToolResult;
use Drupal\flowdrop\DTO\Tool\ToolResultWithArtifactsInterface;

/**
 * Tests typed tool artifacts on ToolResult.
 *
 * The withArtifact()/getArtifacts() pair is additive: a plain success/error
 * result carries no artifacts, and toArray() keeps its pinned 3-key shape
 * ({success, data, error}) unless at least one artifact was attached — only
 * then does an `artifacts` key appear.
 *
 * Covers spec-registry: RT-TOOL-1 (result shape).
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(ToolResult::class)]
class ToolResultTest extends UnitTestCase {

  /**
   * An artifact-free success result keeps the plain 3-key toArray() shape.
   */
  public function testSuccessWithoutArtifactsKeepsThreeKeyShape(): void {
    $result = ToolResult::success(['answer' => 42]);

    $this->assertInstanceOf(ToolResultWithArtifactsInterface::class, $result);
    $this->assertSame([], $result->getArtifacts());
    $this->assertSame(
      ['success' => TRUE, 'data' => ['answer' => 42], 'error' => NULL],
      $result->toArray(),
    );
  }

  /**
   * An error result also keeps the plain shape and carries no artifacts.
   */
  public function testErrorResultCarriesNoArtifacts(): void {
    $result = ToolResult::error('boom');

    $this->assertSame([], $result->getArtifacts());
    $this->assertSame(
      ['success' => FALSE, 'data' => [], 'error' => 'boom'],
      $result->toArray(),
    );
  }

  /**
   * Attaching an artifact is immutable-style: the receiver is unchanged.
   */
  public function testWithArtifactReturnsNewInstanceReceiverUnchanged(): void {
    $original = ToolResult::success(['ok' => TRUE]);
    $withArtifact = $original->withArtifact('link', ['url' => 'https://example.com']);

    $this->assertNotSame($original, $withArtifact);
    $this->assertSame([], $original->getArtifacts());
    $this->assertSame(
      [['type' => 'link', 'payload' => ['url' => 'https://example.com']]],
      $withArtifact->getArtifacts(),
    );
  }

  /**
   * Several withArtifact() calls accumulate, in attachment order.
   */
  public function testWithArtifactAccumulatesInOrder(): void {
    $result = ToolResult::success([])
      ->withArtifact('link', ['url' => 'https://a.example.com'])
      ->withArtifact('image', ['src' => 'https://b.example.com/x.png']);

    $this->assertSame(
      [
        ['type' => 'link', 'payload' => ['url' => 'https://a.example.com']],
        ['type' => 'image', 'payload' => ['src' => 'https://b.example.com/x.png']],
      ],
      $result->getArtifacts(),
    );
  }

  /**
   * A result with artifacts gains the `artifacts` key on toArray().
   */
  public function testToArrayAddsArtifactsKeyOnlyWhenNonEmpty(): void {
    $result = ToolResult::success(['ok' => TRUE])
      ->withArtifact('link', ['url' => 'https://example.com']);

    $array = $result->toArray();
    $this->assertArrayHasKey('artifacts', $array);
    $this->assertSame(
      [['type' => 'link', 'payload' => ['url' => 'https://example.com']]],
      $array['artifacts'],
    );
    // The base keys are untouched by the addition.
    $this->assertTrue($array['success']);
    $this->assertSame(['ok' => TRUE], $array['data']);
    $this->assertNull($array['error']);
  }

  /**
   * The plain data never carries the artifacts — a separate accessor.
   */
  public function testArtifactsAreNotMixedIntoData(): void {
    $result = ToolResult::success(['ok' => TRUE])
      ->withArtifact('link', ['url' => 'https://example.com']);

    $this->assertSame(['ok' => TRUE], $result->getData());
  }

  /**
   * An empty type is rejected outright rather than attached.
   *
   * The type is the consumer's only discriminator, so an untyped artifact
   * is undeliverable — every read path validates it away. Throwing at
   * attachment keeps the failure attributable to the tool that caused it.
   *
   * Covers spec-registry: RT-TOOL-6 (caps and rejection).
   */
  public function testWithArtifactRejectsAnEmptyType(): void {
    $result = ToolResult::success(['ok' => TRUE]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('non-empty type');
    $result->withArtifact('', ['url' => 'https://example.com']);
  }

}
