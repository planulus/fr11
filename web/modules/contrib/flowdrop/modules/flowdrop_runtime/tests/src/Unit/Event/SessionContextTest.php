<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Event;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_runtime\Event\SessionContext;
use Drupal\Tests\UnitTestCase;

/**
 * Covers SessionContext construction, key compatibility and sanitization.
 *
 * Most cases read the pre-2.7.0 `playground` key on purpose: stored
 * pipelines carry it, and it must keep resolving for one minor. The new
 * `session` key is covered by its own cases below.
 *
 * The pipeline execution context is JSON-encoded and may contain
 * malformed hierarchy items if a buggy emitter wrote it. The context
 * factory must reject those silently so subscribers always receive a
 * well-formed list.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SessionContext::class)]
class SessionContextTest extends UnitTestCase {

  /**
   * Returns NULL when no session id is present.
   */
  public function testReturnsNullWithoutSessionId(): void {
    $this->assertNull(SessionContext::fromPipelineContext([]));
    $this->assertNull(SessionContext::fromPipelineContext(['playground' => []]));
    $this->assertNull(SessionContext::fromPipelineContext(['playground' => ['session_id' => '']]));
  }

  /**
   * A minimal context yields a context with empty hierarchy.
   */
  public function testEmptyHierarchyByDefault(): void {
    $ctx = SessionContext::fromPipelineContext([
      'playground' => ['session_id' => 'sess-1'],
    ]);

    $this->assertNotNull($ctx);
    $this->assertSame('sess-1', $ctx->getSessionId());
    $this->assertSame([], $ctx->getHierarchy());
  }

  /**
   * Well-formed hierarchy items pass through unchanged.
   */
  public function testHierarchyPassesThroughWhenWellFormed(): void {
    $ctx = SessionContext::fromPipelineContext([
      'playground' => [
        'session_id' => 'sess-1',
        'hierarchy' => [
          ['id' => 'wf:parent', 'label' => 'Calculator User'],
          ['id' => 'wf:child', 'label' => 'Calculator', 'icon' => 'mdi:calculator'],
        ],
      ],
    ]);

    $this->assertNotNull($ctx);
    $this->assertSame([
      ['id' => 'wf:parent', 'label' => 'Calculator User'],
      ['id' => 'wf:child', 'label' => 'Calculator', 'icon' => 'mdi:calculator'],
    ], $ctx->getHierarchy());
  }

  /**
   * Malformed hierarchy entries are dropped silently, well-formed are kept.
   */
  public function testMalformedHierarchyItemsAreDropped(): void {
    $ctx = SessionContext::fromPipelineContext([
      'playground' => [
        'session_id' => 'sess-1',
        'hierarchy' => [
          ['id' => 'wf:ok', 'label' => 'Valid'],
          // Missing label.
          ['id' => 'wf:no-label'],
          // Empty label.
          ['id' => 'wf:empty', 'label' => ''],
          // Non-array entry.
          'just a string',
          // Non-string icon — entry survives, icon is omitted.
          ['id' => 'wf:noicon', 'label' => 'Kept', 'icon' => 42],
        ],
      ],
    ]);

    $this->assertNotNull($ctx);
    $this->assertSame([
      ['id' => 'wf:ok', 'label' => 'Valid'],
      ['id' => 'wf:noicon', 'label' => 'Kept'],
    ], $ctx->getHierarchy());
  }

  /**
   * A non-array hierarchy field is replaced with an empty list.
   */
  public function testNonArrayHierarchyIsIgnored(): void {
    $ctx = SessionContext::fromPipelineContext([
      'playground' => [
        'session_id' => 'sess-1',
        'hierarchy' => 'not an array',
      ],
    ]);

    $this->assertNotNull($ctx);
    $this->assertSame([], $ctx->getHierarchy());
  }

  /**
   * The new key is read, and wins over the legacy one.
   */
  public function testSessionKeyIsReadFirst(): void {
    $ctx = SessionContext::fromPipelineContext([
      'session' => ['session_id' => 'new', 'hierarchy' => [['id' => 'wf:a', 'label' => 'A']]],
      'playground' => ['session_id' => 'old'],
    ]);

    $this->assertNotNull($ctx);
    $this->assertSame('new', $ctx->getSessionId());
    $this->assertSame([['id' => 'wf:a', 'label' => 'A']], $ctx->getHierarchy());
  }

  /**
   * The raw bag resolves from options and contexts alike.
   */
  public function testBag(): void {
    $this->assertSame(['session_id' => '1'], SessionContext::bag(['session' => ['session_id' => '1']]));
    $this->assertSame(['session_id' => '2'], SessionContext::bag(['playground' => ['session_id' => '2']]));
    $scalarNewKey = ['session' => 'scalar', 'playground' => ['session_id' => '3']];
    $this->assertSame(['session_id' => '3'], SessionContext::bag($scalarNewKey));
    $this->assertNull(SessionContext::bag([]));
    $this->assertNull(SessionContext::bag(['session' => 'scalar']));
  }

}
