<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_runtime\Controller\SnapshotController;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;

/**
 * Pins the render-array shape of the workflow-snapshot admin detail view.
 *
 * `SnapshotController` is the file the test-coverage plan names by
 * statement count (171, matching this class almost exactly) in its "fdnpm
 * JSON contract" wave — but reading the class shows that framing is wrong
 * for this specific file. `SnapshotController::view()` returns a Drupal
 * render array for `/admin/flowdrop/snapshots/{id}/view`; it is not JSON, it
 * has no fdnpm consumer, and no spec-registry rule (RT-PIPE or otherwise)
 * governs it. The actual JSON half of the snapshot surface —
 * `Controller\Api\SnapshotApiController` — sits one directory over, is
 * separately at 0% (92 statements), and IS referenced by the registry
 * (API-1, the JSON-body-decoder rule). That mismatch is reported alongside
 * these tests rather than silently "fixed" by testing the wrong file's
 * intent; this file is tested because it is the one actually named and
 * counted, with render-array structure assertions in place of payload-shape
 * ones since there is no JSON here to pin.
 *
 * SnapshotController::view() is deprecated in favour of the canonical page;
 * these tests keep pinning what it still renders until it is removed in 3.0.0.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SnapshotController::class)]
#[IgnoreDeprecations]
class SnapshotControllerRenderShapeTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The controller under test, built the way the router builds it.
   */
  protected SnapshotController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
    // The controller formats dates via date.formatter, which needs the
    // 'long' date format config entity installed.
    $this->installConfig(['system']);

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(SnapshotController::class);
    $this->assertInstanceOf(SnapshotController::class, $controller);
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
   * Creates and saves a snapshot entity.
   *
   * @param array<string, mixed> $values
   *   Field values overriding the defaults.
   *
   * @return \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface
   *   The saved snapshot.
   */
  private function createSnapshot(array $values = []): FlowDropWorkflowSnapshotInterface {
    /** @var \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $snapshot */
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create($values + [
        'label' => 'Test snapshot',
        'workflow_id' => 'test_workflow',
        'workflow_version' => '1.0',
        'snapshot_status' => WorkflowSnapshot::STATUS_COMPLETED,
        'execution_id' => 'exec_render_shape',
        'node_states' => json_encode([
          'sink' => ['status' => 'completed', 'injected' => FALSE, 'executionOrder' => 1, 'error' => NULL],
        ]),
        'initial_input' => json_encode(['message' => 'hello']),
        'snapshot_metadata' => json_encode(['orchestrator_type' => 'stategraph']),
      ]);
    $snapshot->save();

    return $snapshot;
  }

  /**
   * The full render array carries every documented top-level section.
   */
  public function testViewBuildsAllTopLevelSections(): void {
    $snapshot = $this->createSnapshot();

    $build = $this->controller->view($snapshot);

    foreach (['header', 'info', 'nodes', 'input', 'metadata', 'raw'] as $section) {
      $this->assertArrayHasKey($section, $build, "Missing render section '$section'.");
    }
    $this->assertArrayHasKey('#attached', $build);
  }

  /**
   * The general-information table carries all 11 documented rows.
   */
  public function testInfoTableHasAllDocumentedRows(): void {
    $snapshot = $this->createSnapshot(['thread_id' => 'thread_x', 'current_node_id' => 'sink']);

    $build = $this->controller->view($snapshot);

    $infoTable = $this->arr($this->arr($build['info'])['table']);
    $this->assertSame('table', $infoTable['#type']);
    $this->assertCount(11, $this->arr($infoTable['#rows']));
  }

  /**
   * Node states with data build a 5-column table, keyed off the snapshot.
   */
  public function testNodesSectionBuildsTableWhenStatesExist(): void {
    $snapshot = $this->createSnapshot();

    $build = $this->controller->view($snapshot);

    $nodesTable = $this->arr($this->arr($build['nodes'])['table']);
    $this->assertSame('table', $nodesTable['#type']);
    $this->assertCount(5, $this->arr($nodesTable['#header']));
    $rows = $this->arr($nodesTable['#rows']);
    $this->assertCount(1, $rows);
    $row = $this->arr($rows[0]);
    $this->assertSame('sink', $row[0]);
  }

  /**
   * With no node states, the section renders an empty-state message.
   */
  public function testNodesSectionEmptyState(): void {
    $snapshot = $this->createSnapshot(['node_states' => NULL]);

    $build = $this->controller->view($snapshot);

    $nodes = $this->arr($build['nodes']);
    $this->assertArrayHasKey('empty', $nodes);
    $this->assertArrayNotHasKey('table', $nodes);
  }

  /**
   * The raw-JSON section round-trips the DTO's `toArray()` shape.
   */
  public function testRawSectionCarriesTheWorkflowSnapshotDtoShape(): void {
    $snapshot = $this->createSnapshot();

    $build = $this->controller->view($snapshot);

    $expected = json_encode($snapshot->toWorkflowSnapshot()->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $rawData = $this->arr($this->arr($build['raw'])['data']);
    $this->assertSame($expected, $rawData['#value']);
  }

  /**
   * The status formatter colours completed/failed/running distinctly.
   */
  public function testStatusFormattingColourClasses(): void {
    $completed = $this->createSnapshot([
      'execution_id' => 'exec_completed',
      'snapshot_status' => WorkflowSnapshot::STATUS_COMPLETED,
    ]);
    $failed = $this->createSnapshot([
      'execution_id' => 'exec_failed',
      'snapshot_status' => WorkflowSnapshot::STATUS_FAILED,
    ]);
    $running = $this->createSnapshot([
      'execution_id' => 'exec_running',
      'snapshot_status' => WorkflowSnapshot::STATUS_RUNNING,
    ]);

    $this->assertStringContainsString('color-success', $this->statusMarkup($completed));
    $this->assertStringContainsString('color-error', $this->statusMarkup($failed));
    $this->assertStringContainsString('color-warning', $this->statusMarkup($running));
  }

  /**
   * Status text renders in the information table and in a node row.
   *
   * A render array placed straight in a table cell is read as cell
   * attributes, so asserting on the build array alone passed while the
   * rendered cell was empty. This renders the build and reads the HTML.
   */
  public function testStatusTextRendersInTheTables(): void {
    $snapshot = $this->createSnapshot([
      'execution_id' => 'exec_rendered',
      'snapshot_status' => WorkflowSnapshot::STATUS_COMPLETED,
      'node_states' => json_encode([
        'broken' => ['status' => 'failed', 'injected' => FALSE, 'executionOrder' => 1, 'error' => 'Boom'],
      ]),
    ]);

    $build = $this->controller->view($snapshot);

    $info = $this->renderHtml($this->arr($this->arr($build['info'])['table']));
    $this->assertMatchesRegularExpression('#<td[^>]*>Status</td>\s*<td[^>]*><span class="color-success">Completed</span>#', $info);

    $nodes = $this->renderHtml($this->arr($this->arr($build['nodes'])['table']));
    $this->assertMatchesRegularExpression('#<td[^>]*>broken</td>\s*<td[^>]*><span class="color-error">Failed</span>#', $nodes);
    $this->assertStringContainsString('Boom', $nodes);
  }

  /**
   * A structured node error renders as JSON text, not as cell attributes.
   */
  public function testStructuredNodeErrorRendersAsText(): void {
    $snapshot = $this->createSnapshot([
      'execution_id' => 'exec_structured_error',
      'node_states' => json_encode([
        'broken' => ['status' => 'failed', 'executionOrder' => 1, 'error' => ['class' => 'Oops']],
      ]),
    ]);

    $nodes = $this->renderHtml($this->arr($this->arr($this->controller->view($snapshot)['nodes'])['table']));

    $this->assertStringContainsString('{&quot;class&quot;:&quot;Oops&quot;}', $nodes);
    $this->assertStringNotContainsString('class="Oops"', $nodes);
  }

  /**
   * Extracts the formatted "Status" row markup from a snapshot's view.
   */
  private function statusMarkup(FlowDropWorkflowSnapshotInterface $snapshot): string {
    $infoTable = $this->arr($this->arr($this->controller->view($snapshot)['info'])['table']);
    $rows = $this->arr($infoTable['#rows']);
    $statusCell = $this->arr($this->arr($this->arr($rows[4])[1])['data']);

    return $this->str($statusCell['#markup']);
  }

  /**
   * Renders a render array in isolation and returns the HTML.
   *
   * @param array<array-key, mixed> $element
   *   The element to render.
   */
  private function renderHtml(array $element): string {
    return (string) $this->container->get('renderer')->renderInIsolation($element);
  }

}
