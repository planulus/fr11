<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\flowdrop_workflow\DTO\BundleImportResult;
use Drupal\flowdrop_workflow\Service\BundleExporter;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;

/**
 * Tests bundle export and the export -> import round trip.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(BundleExporter::class)]
class BundleExporterTest extends EntityKernelTestBase {

  use FlowDropArrayAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'entity_test',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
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
    $this->config('system.logging')->set('error_level', 'hide')->save();

    // The node type entity is the authoritative source for a node's executor
    // plugin now that slim storage no longer persists it; export re-resolves
    // `requires` from here. In production it always exists; create it here.
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'calculator',
        'label' => 'Calculator',
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_processor:calculator',
      ])->save();
  }

  /**
   * Returns the exporter service.
   */
  private function exporter(): BundleExporter {
    return $this->container->get('flowdrop_workflow.bundle_exporter');
  }

  /**
   * A calculator node with full metadata.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function calculatorNode(): array {
    return [
      'id' => 'calc.1',
      'data' => [
        'metadata' => [
          'node_type_id' => 'calculator',
          'executor_plugin' => 'flowdrop_node_processor:calculator',
          'name' => 'Calculator',
          'inputs' => [['id' => 'values', 'name' => 'Values', 'dataType' => 'array']],
          'configSchema' => [
            'type' => 'object',
            'properties' => [
              'operation' => ['type' => 'string', 'default' => 'add'],
              'precision' => ['type' => 'integer', 'default' => 2],
            ],
            'required' => [],
          ],
          'config' => ['operation' => 'add', 'precision' => 2],
          'outputs' => [['id' => 'result', 'name' => 'Result', 'dataType' => 'number']],
        ],
      ],
    ];
  }

  /**
   * Creates and saves a workflow with the given nodes.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The saved workflow.
   */
  private function createWorkflow(array $nodes): WorkflowDefinitionInterface {
    $workflow = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow')
      ->create([
        'id' => 'exported_flow',
        'label' => 'Exported Flow',
        'description' => 'A flow to export.',
        'nodes' => $nodes,
        'edges' => [],
      ]);
    $workflow->save();
    assert($workflow instanceof WorkflowDefinitionInterface);
    return $workflow;
  }

  /**
   * The exported envelope is unsigned and carries the flow plus requirements.
   */
  public function testExportProducesUnsignedEnvelope(): void {
    $workflow = $this->createWorkflow([$this->calculatorNode()]);

    $bundle = $this->exporter()->export($workflow);

    $this->assertSame(BundleExporter::FORMAT, $bundle['format']);
    $this->assertNull($bundle['signature']);
    $payload = $this->assertArrayPathArray($bundle, 'payload');
    $this->assertSame('', $payload['publisher']);
    $this->assertSame(['flowdrop_node_processor:calculator'], $payload['requires']);
    $this->assertSame('exported_flow', $this->assertArrayPath($payload, 'flow.id'));
    $this->assertCount(1, $this->assertArrayPathList($payload, 'flow.nodes'));
  }

  /**
   * An exported bundle re-imports cleanly once the original is removed.
   */
  public function testExportImportRoundTrip(): void {
    $workflow = $this->createWorkflow([$this->calculatorNode()]);
    $bundle = $this->exporter()->export($workflow);

    // Remove the original so the re-import does not collide on id.
    $workflow->delete();

    // The exported bundle is unsigned, so import requires the override.
    $result = $this->container->get('flowdrop_workflow.bundle_importer')
      ->import($bundle, FALSE, TRUE);

    $this->assertSame(BundleImportResult::APPLIED, $result->getStatus());
    $this->assertSame('exported_flow', $result->getWorkflowId());
    $this->assertNotNull(
      $this->container->get('entity_type.manager')
        ->getStorage('flowdrop_workflow')
        ->load('exported_flow')
    );
  }

  /**
   * Third-party settings travel with the flow; none, no key.
   */
  public function testThirdPartySettingsAreExportedOnlyWhenPresent(): void {
    $workflow = $this->createWorkflow([$this->calculatorNode()]);
    $plain = $this->exporter()->export($workflow);
    $this->assertIsArray($plain['payload']);
    $this->assertIsArray($plain['payload']['flow']);
    $this->assertArrayNotHasKey('third_party_settings', $plain['payload']['flow']);

    $this->assertInstanceOf(ThirdPartySettingsInterface::class, $workflow);
    $workflow->setThirdPartySetting('flowdrop_playground', 'chat', ['message' => 'question']);
    $bundle = $this->exporter()->export($workflow);
    $this->assertIsArray($bundle['payload']);
    $this->assertIsArray($bundle['payload']['flow']);
    $this->assertSame(
      ['flowdrop_playground' => ['chat' => ['message' => 'question']]],
      $bundle['payload']['flow']['third_party_settings'],
    );
  }

}
