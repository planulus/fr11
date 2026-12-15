<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use Drupal\Core\Render\RendererInterface;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the workflow cell every admin list prints.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(ListCells::class)]
final class ListCellsWorkflowTest extends EntityKernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop_ui_components',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_workflow',
    'flowdrop',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_workflow');

    // Burn uid 1, which bypasses all access checks.
    $this->createUser();

    $this->entityTypeManager->getStorage('flowdrop_workflow')->create([
      'id' => 'cells_workflow',
      'label' => 'Cells & <Workflow>',
    ])->save();
  }

  /**
   * A viewer who may edit the workflow gets a link to its editor.
   */
  public function testLinksToTheEditorWithUpdateAccess(): void {
    $this->setCurrentUser($this->createUser(['edit flowdrop_workflow']));

    $html = $this->renderCell($this->cells()->workflow('cells_workflow'));

    $this->assertStringContainsString('href="/admin/flowdrop/workflows/cells_workflow/editor"', $html);
    $this->assertStringContainsString('Cells &amp; &lt;Workflow&gt;', $html);
  }

  /**
   * A viewer who may not edit it sees the label, not a link to a 403.
   */
  public function testPlainLabelWithoutUpdateAccess(): void {
    $this->setCurrentUser($this->createUser(['view flowdrop_workflow']));

    $html = $this->renderCell($this->cells()->workflow('cells_workflow'));

    $this->assertStringNotContainsString('<a ', $html);
    $this->assertSame('Cells &amp; &lt;Workflow&gt;', trim($html));
  }

  /**
   * No workflow prints the empty marker.
   */
  public function testEmptyId(): void {
    $this->assertSame('—', trim($this->renderCell($this->cells()->workflow(''))));
  }

  /**
   * A workflow that is gone prints a "Deleted" chip and its id.
   */
  public function testDeletedWorkflow(): void {
    $this->setCurrentUser($this->createUser(['edit flowdrop_workflow']));

    $html = $this->renderCell($this->cells()->workflow('gone_workflow'));

    $this->assertStringContainsString('Deleted', $html);
    $this->assertStringContainsString('fd-pill', $html);
    $this->assertStringContainsString('<code>gone_workflow</code>', $html);
    $this->assertStringNotContainsString('<a ', $html);
  }

  /**
   * Preloading reads every workflow of a page in one go.
   */
  public function testPreloadServesLaterCells(): void {
    $this->setCurrentUser($this->createUser(['edit flowdrop_workflow']));
    $cells = $this->cells();
    $cells->preload('flowdrop_workflow', ['cells_workflow', 'gone_workflow', '']);

    $this->assertStringContainsString('/editor"', $this->renderCell($cells->workflow('cells_workflow')));
    $this->assertStringContainsString('Deleted', $this->renderCell($cells->workflow('gone_workflow')));
  }

  /**
   * A date is formatted in the viewer's time zone, so the cell varies by it.
   */
  public function testDateBubblesTheTimezoneContext(): void {
    $cell = $this->cells()->date(1700000000);
    $data = $cell['data'];
    $this->assertIsArray($data);
    $this->assertSame(['timezone'], $this->contexts($data));

    $renderer = $this->container->get('renderer');
    $this->assertInstanceOf(RendererInterface::class, $renderer);
    $renderer->renderInIsolation($data);
    $this->assertContains('timezone', $this->contexts($data));
  }

  /**
   * The cache contexts declared on a render array.
   *
   * @param array<mixed> $data
   *   The render array.
   *
   * @return array<mixed>
   *   The contexts.
   */
  private function contexts(array $data): array {
    $cache = $data['#cache'] ?? [];
    $this->assertIsArray($cache);
    $contexts = $cache['contexts'] ?? [];
    $this->assertIsArray($contexts);
    return $contexts;
  }

  /**
   * Each consumer gets its own instance, and so its own memo.
   */
  public function testServiceIsNotShared(): void {
    $this->assertNotSame($this->cells(), $this->cells());
  }

  /**
   * A loaded entity is linked through entityLink(), and entity() finds it.
   */
  public function testEntityLinkAndEntity(): void {
    $this->setCurrentUser($this->createUser(['edit flowdrop_workflow']));
    $cells = $this->cells();

    $entity = $cells->entity('flowdrop_workflow', 'cells_workflow');
    $this->assertNotNull($entity);
    $this->assertNull($cells->entity('flowdrop_workflow', 'gone_workflow'));

    $html = $this->renderCell($cells->entityLink($entity, ListCells::WORKFLOW_ROUTE));
    $this->assertStringContainsString('/editor"', $html);
  }

  /**
   * Returns the cells service.
   */
  private function cells(): ListCells {
    $cells = $this->container->get('flowdrop.list_cells');
    $this->assertInstanceOf(ListCells::class, $cells);
    return $cells;
  }

  /**
   * Renders a table cell's data.
   *
   * @param array<string, mixed> $cell
   *   The cell.
   */
  private function renderCell(array $cell): string {
    $renderer = $this->container->get('renderer');
    $this->assertInstanceOf(RendererInterface::class, $renderer);
    $data = $cell['data'];
    $this->assertIsArray($data);
    return (string) $renderer->renderInIsolation($data);
  }

}
