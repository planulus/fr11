<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Unit\Constants;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop_pipeline\Constants\ExecutionContextKeys;
use Drupal\flowdrop_pipeline\Service\WorkflowStamp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the execution-context allow-list the pipeline payload serves.
 *
 * Covers spec-registry: PIPE-8 (allow-list: unlisted keys are dropped,
 * listed keys are served whole except `playground` and `stategraph_config`,
 * which are narrowed to their nested lists)
 *
 * @group flowdrop_pipeline
 */
#[CoversClass(ExecutionContextKeys::class)]
#[Group('flowdrop_pipeline')]
class ExecutionContextKeysTest extends UnitTestCase {

  /**
   * The published set is exactly what was served before the allow-list.
   *
   * Changing this list changes the RT-PIPE wire: adding a key publishes it,
   * removing one withdraws it from every consumer. Either is a deliberate
   * contract decision, so the list is pinned literally.
   */
  public function testThePublishedSetIsPinned(): void {
    $this->assertSame([
      'orchestrator_type',
      'stategraph_config',
      'session',
      'playground',
      'execution_time_us',
      'paused_reason',
      'rerun_of',
      'session_id',
    ], ExecutionContextKeys::PUBLISHED);
    $this->assertSame([LoopMap::CONTEXT_KEY, WorkflowStamp::CONTEXT_KEY, ExecutionContextKeys::CONTINUATION_QUEUED], ExecutionContextKeys::INTERNAL);
  }

  /**
   * No key is both published and internal.
   */
  public function testTheListsAreDisjoint(): void {
    $this->assertSame([], array_values(array_intersect(ExecutionContextKeys::PUBLISHED, ExecutionContextKeys::INTERNAL)));
  }

  /**
   * The nested lists are pinned literally, like the top-level one.
   *
   * `playground.user_id` and `stategraph_config.metadata` were withdrawn
   * (#3592400); putting either back republishes it to every poller.
   */
  public function testTheNestedListsArePinned(): void {
    $this->assertSame([
      'session' => ['session_id', 'message_id', 'sequence_number', 'hierarchy'],
      'playground' => ['session_id', 'message_id', 'sequence_number', 'hierarchy'],
      'stategraph_config' => [
        'checkpointerType',
        'maxIterations',
        'threadId',
        'resumeFromCheckpoint',
        'debugMode',
        'createCheckpoints',
        'maxExecutionTime',
      ],
    ], ExecutionContextKeys::PUBLISHED_NESTED);
    $this->assertSame([], array_values(array_diff(array_keys(ExecutionContextKeys::PUBLISHED_NESTED), ExecutionContextKeys::PUBLISHED)),
      'Only a published key can be narrowed.');
  }

  /**
   * Unlisted and internal keys are dropped; flat listed keys survive whole.
   */
  public function testPublishKeepsOnlyListedKeys(): void {
    $published = [];
    foreach (array_diff(ExecutionContextKeys::PUBLISHED, array_keys(ExecutionContextKeys::PUBLISHED_NESTED)) as $i => $key) {
      $published[$key] = ['nested' => ['value' => $i]];
    }
    $stored = ['unclassified_probe' => 'x', LoopMap::CONTEXT_KEY => ['bodies' => ['a' => ['b']]]] + $published;

    $this->assertSame($published, ExecutionContextKeys::publish($stored));
    $this->assertSame([], ExecutionContextKeys::publish(['unclassified_probe' => 1, LoopMap::CONTEXT_KEY => []]));
    $this->assertSame([], ExecutionContextKeys::publish([]));
  }

  /**
   * The playground map keeps its listed keys; owner uid and extras go.
   */
  public function testPlaygroundIsNarrowed(): void {
    $stored = [
      'playground' => [
        'session_id' => '7',
        'user_id' => '3',
        'message_id' => '12',
        'injected' => ['secret' => 'x'],
        'sequence_number' => 4,
      ],
    ];

    $this->assertSame([
      'playground' => ['session_id' => '7', 'message_id' => '12', 'sequence_number' => 4],
    ], ExecutionContextKeys::publish($stored), 'Listed nested keys are served as stored, in stored order.');
  }

  /**
   * The session map is narrowed and hierarchy-checked like the legacy one.
   *
   * `session` is where the bag is written since 2.7.0; `playground` is the
   * same bag on pipelines stored before it, and both are served.
   */
  public function testSessionIsNarrowedLikePlayground(): void {
    $stored = [
      'session' => [
        'session_id' => '7',
        'user_id' => '3',
        'message_id' => '12',
        'injected' => ['secret' => 'x'],
        'hierarchy' => [['id' => 'wf:a', 'label' => 'A'], ['label' => 'no id']],
      ],
    ];

    $this->assertSame([
      'session' => ['session_id' => '7', 'message_id' => '12', 'hierarchy' => [['id' => 'wf:a', 'label' => 'A']]],
    ], ExecutionContextKeys::publish($stored));
  }

  /**
   * The stategraph config keeps its structural fields, loses metadata.
   */
  public function testStateGraphConfigLosesMetadata(): void {
    $structural = [
      'checkpointerType' => 'memory',
      'maxIterations' => 20,
      'threadId' => NULL,
      'resumeFromCheckpoint' => NULL,
      'debugMode' => FALSE,
      'createCheckpoints' => TRUE,
      'maxExecutionTime' => 300.0,
    ];
    $stored = ['stategraph_config' => $structural + ['metadata' => ['tenant' => 'acme']]];

    $this->assertSame(['stategraph_config' => $structural], ExecutionContextKeys::publish($stored),
      'NULL-valued structural fields are still served; only metadata is withdrawn.');
  }

  /**
   * The playground hierarchy is served shape-checked, item by item.
   */
  public function testHierarchyIsShapeChecked(): void {
    $stored = [
      'playground' => [
        'session_id' => '7',
        'hierarchy' => [
          ['id' => 'wf:parent', 'label' => 'Parent', 'icon' => 'mdi:robot', 'owner' => '3'],
          ['id' => 'wf:no-label'],
          ['id' => '', 'label' => 'Empty id'],
          ['id' => 5, 'label' => 'Numeric id'],
          'not an item',
          ['id' => 'wf:child', 'label' => 'Child', 'icon' => ''],
        ],
      ],
    ];

    $this->assertSame([
      'playground' => [
        'session_id' => '7',
        'hierarchy' => [
          ['id' => 'wf:parent', 'label' => 'Parent', 'icon' => 'mdi:robot'],
          ['id' => 'wf:child', 'label' => 'Child'],
        ],
      ],
    ], ExecutionContextKeys::publish($stored));

    // A hierarchy with no well-formed item, or one that is not a list, is
    // not served; the rest of `playground` is.
    foreach ([[['label' => 'x']], 'wf:parent', NULL] as $malformed) {
      $this->assertSame(['playground' => ['session_id' => '7']],
        ExecutionContextKeys::publish(['playground' => ['session_id' => '7', 'hierarchy' => $malformed]]));
    }
  }

  /**
   * A narrowed key that is not a map, or narrows to nothing, is not served.
   */
  public function testNarrowedKeysThatAreNotMapsAreDropped(): void {
    foreach (['a string', 42, TRUE, NULL] as $scalar) {
      $this->assertSame(['orchestrator_type' => 'stategraph'], ExecutionContextKeys::publish([
        'orchestrator_type' => 'stategraph',
        'playground' => $scalar,
        'stategraph_config' => $scalar,
      ]));
    }
    $this->assertSame([], ExecutionContextKeys::publish([
      'playground' => ['user_id' => '3'],
      'stategraph_config' => ['metadata' => ['a' => 1]],
    ]), 'A map left empty by the narrowing is dropped, not served as an empty list.');
  }

}
