<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use Drupal\Core\Render\Element;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_stategraph\Controller\CheckpointController;
use Drupal\flowdrop_stategraph\Entity\FlowDropStateCheckpointInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the render-array shape of the StateGraph checkpoint admin views.
 *
 * `CheckpointController` was named alongside `JobApiController` and
 * `SnapshotController` in the test-coverage plan's "fdnpm JSON contract"
 * wave, on statement count alone. Reading the class shows it is NOT part of
 * that contract: both its public methods return Drupal render arrays for
 * `/admin/flowdrop/stategraph/checkpoints[...]`, not JSON, there is no fdnpm
 * consumer, and no RT-PIPE (or any other) spec-registry rule governs it — so
 * these tests pin render-array *structure* (the thing that actually breaks
 * on a regression here: the admin page silently rendering nothing useful),
 * not a JSON payload shape. That absence of a governing rule is itself the
 * finding, reported alongside these tests rather than invented as a new one.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[RunTestsInSeparateProcesses]
#[CoversClass(CheckpointController::class)]
class CheckpointControllerRenderShapeTest extends KernelTestBase {

  use FlowDropKernelTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'text',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_job',
    'flowdrop_workflow',
    'flowdrop_pipeline',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_stategraph',
  ];

  /**
   * The controller under test, built the way the router builds it.
   */
  protected CheckpointController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('state_checkpoint');
    $this->installConfig(['system', 'flowdrop_stategraph']);

    // Lists show the rows the viewer may view: view as a user who may view all.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view any state_checkpoint']));

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(CheckpointController::class);
    $this->assertInstanceOf(CheckpointController::class, $controller);
    $this->controller = $controller;
  }

  /**
   * Narrows a mixed render-array value to an array, asserting the shape.
   *
   * @return array<array-key, mixed>
   *   The same value, narrowed.
   */
  private function arr(mixed $value): array {
    $this->assertIsArray($value);
    return $value;
  }

  /**
   * Narrows a mixed markup value to a string, asserting the type.
   */
  private function str(mixed $value): string {
    $this->assertIsString($value);
    return $value;
  }

  /**
   * Creates and saves a checkpoint entity.
   *
   * @param string $threadId
   *   The thread id.
   * @param string $nodeId
   *   The node id.
   * @param array<string, mixed> $stateData
   *   The checkpoint's state data.
   * @param array<string, mixed> $metadata
   *   The checkpoint's metadata.
   */
  private function createCheckpoint(
    string $threadId,
    string $nodeId,
    array $stateData = ['data' => ['step' => 1]],
    array $metadata = ['iteration_count' => 1],
  ): FlowDropStateCheckpointInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('state_checkpoint');
    /** @var \Drupal\flowdrop_stategraph\Entity\FlowDropStateCheckpointInterface $checkpoint */
    $checkpoint = $storage->create([
      'checkpoint_id' => $threadId . ':' . $nodeId,
      'thread_id' => $threadId,
      'node_id' => $nodeId,
      'state_data' => json_encode($stateData),
      'metadata' => json_encode($metadata),
    ]);
    $checkpoint->save();

    return $checkpoint;
  }

  /**
   * With no checkpoints stored, the list shows the empty-state markup.
   */
  public function testListCheckpointsEmptyState(): void {
    $build = $this->controller->listCheckpoints();

    $this->assertSame(['description', 'empty', 'memory_note'], Element::children($build));
    $this->assertArrayNotHasKey('table', $build);
    // The empty state must clear once checkpoints are stored.
    $this->assertSame(['state_checkpoint_list'], $this->arr($this->arr($build['#cache'])['tags']));
  }

  /**
   * With checkpoints stored, the list renders the list builder's table.
   */
  public function testListCheckpointsTableShape(): void {
    $first = $this->createCheckpoint('thread_a', 'node_a');
    $second = $this->createCheckpoint('thread_b', 'node_b');

    $build = $this->controller->listCheckpoints();

    $this->assertSame(['description', 'table'], Element::children($build));
    $list = $this->arr($build['table']);
    $this->assertArrayHasKey('filter_form', $list);
    $table = $this->arr($list['table']);
    $this->assertSame(['id', 'thread_id', 'node_id', 'created', 'operations'], array_keys($this->arr($table['#header'])));
    $rows = $this->arr($table['#rows']);
    $this->assertCount(2, $rows);

    // Newest first: the id tiebreak puts the second checkpoint on top.
    $this->assertSame([(int) $second->id(), (int) $first->id()], array_keys($rows));
    $row = $this->arr($rows[$second->id()]);
    $this->assertSame('thread_b', $row['thread_id']);
    $this->assertSame('node_b', $row['node_id']);
  }

  /**
   * Injects a mock `entity_type.manager` that throws on `getStorage()`.
   *
   * Reproduces "the entity type is not available yet" — the branch the
   * try/catch in both controller methods exists for — without depending on
   * uninstalling a real entity type.
   */
  private function breakEntityTypeManager(): void {
    $broken = $this->createMock(EntityTypeManagerInterface::class);
    $broken->method('getStorage')
      ->willThrowException(new \RuntimeException('state_checkpoint entity type not available'));
    $property = new \ReflectionProperty($this->controller, 'entityTypeManager');
    $property->setValue($this->controller, $broken);
  }

  /**
   * A broken entity type manager is reported via the `error` slot.
   */
  public function testListCheckpointsStorageFailureFallsBackToErrorSlot(): void {
    $this->breakEntityTypeManager();

    $build = $this->controller->listCheckpoints();

    $this->assertArrayHasKey('error', $build);
    $this->assertSame('inline_template', $this->arr($build['error'])['#type']);
  }

  /**
   * Viewing a real checkpoint builds the full details/state/metadata shape.
   */
  public function testViewCheckpointFullShape(): void {
    $checkpoint = $this->createCheckpoint(
      'thread_view',
      'node_view',
      ['data' => ['value' => 'preserved']],
      ['custom' => 'meta'],
    );

    $build = $this->controller->viewCheckpoint((string) $checkpoint->id());

    $this->assertSame(['details', 'state', 'metadata', 'back'], array_keys($build));
    $details = $this->arr($build['details']);
    $this->assertSame(['#type', '#title', 'id', 'thread_id', 'node_id', 'created'], array_keys($details));
    $this->assertStringContainsString('thread_view', $this->str($this->arr($details['thread_id'])['#markup']));
    $this->assertStringContainsString('node_view', $this->str($this->arr($details['node_id'])['#markup']));
    $this->assertStringContainsString('preserved', $this->str($this->arr($this->arr($build['state'])['content'])['#markup']));
    $this->assertStringContainsString('meta', $this->str($this->arr($this->arr($build['metadata'])['content'])['#markup']));
    $this->assertSame('link', $this->arr($build['back'])['#type']);
  }

  /**
   * A non-existent checkpoint id yields only the `not_found` slot.
   */
  public function testViewCheckpointNotFound(): void {
    $build = $this->controller->viewCheckpoint('999999');

    $this->assertSame(['not_found'], array_keys($build));
    $this->assertStringContainsString('999999', $this->str($this->arr($build['not_found'])['#markup']));
  }

  /**
   * A storage failure while viewing is reported via the `error` slot.
   */
  public function testViewCheckpointStorageFailureFallsBackToErrorSlot(): void {
    $this->breakEntityTypeManager();

    $build = $this->controller->viewCheckpoint('1');

    $this->assertSame(['error'], array_keys($build));
  }

}
