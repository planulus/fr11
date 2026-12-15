<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel\Form;

use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Form\FlowDropWorkflowForm;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the exposure picker never offers an instance-hidden port.
 *
 * The picker is fddo's own: FlowDropWorkflowForm::getAvailableNodePorts(), the
 * source of the (node, port) options on the workflow Schema fieldset. It used
 * to offer every metadata-declared port, so an author could pick a port the
 * save boundary then refused (R10) — the picker and the validator now resolve
 * exposure through the same chain, so what is offered is what saves.
 *
 * Driven through the real node-type metadata build (not a mock), because the
 * agreement being pinned is precisely that the picker's metadata read and the
 * validator's exposure defaults come from the same build.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
class ExposurePickerHiddenPortTest extends EntityKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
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
  }

  /**
   * A default-hidden input port is not offered; a visible one is.
   *
   * Covers spec-registry: MAN-3 (picker filters instance-hidden ports).
   */
  public function testHiddenInputPortIsNotOffered(): void {
    $options = $this->pickerOptions('input', []);

    $this->assertArrayHasKey('calc:values', $options, 'An exposed input port must be offered.');
    $this->assertArrayNotHasKey('calc:operation', $options, 'A default-hidden input port must not be offered.');
  }

  /**
   * The reserved error output ships hidden, so it is not offered either.
   *
   * Covers spec-registry: MAN-3 (picker filters instance-hidden ports).
   */
  public function testHiddenOutputPortIsNotOffered(): void {
    $options = $this->pickerOptions('output', []);

    $this->assertArrayHasKey('calc:result', $options, 'An exposed output port must be offered.');
    $this->assertArrayNotHasKey('calc:error', $options, 'The default-hidden error output must not be offered.');
  }

  /**
   * The instance override legalizes the port, so the picker offers it again.
   *
   * Same resolution as R10/R7: `data.config.ports[].exposed` beats the metadata
   * default, in both directions.
   *
   * Covers spec-registry: MAN-3 (instance override resolved, not just default).
   */
  public function testInstanceOverrideRestoresTheOption(): void {
    $options = $this->pickerOptions('input', [], [
      'ports' => ['inputs' => [['id' => 'operation', 'exposed' => TRUE]]],
    ]);

    $this->assertArrayHasKey('calc:operation', $options, 'An instance-exposed port must be offered.');
  }

  /**
   * Hiding a default-exposed port on the instance withdraws the option.
   *
   * Covers spec-registry: MAN-3 (picker filters instance-hidden ports).
   */
  public function testInstanceHiddenPortIsWithdrawn(): void {
    $options = $this->pickerOptions('input', [], [
      'ports' => ['inputs' => [['id' => 'values', 'exposed' => FALSE]]],
    ]);

    $this->assertArrayNotHasKey('calc:values', $options, 'A port hidden on the instance must not be offered.');
  }

  /**
   * An already-exposed pair stays excluded (pre-existing behaviour).
   */
  public function testAlreadyExposedPairIsStillExcluded(): void {
    $options = $this->pickerOptions('input', [
      ['node_id' => 'calc', 'port' => 'values'],
    ]);

    $this->assertArrayNotHasKey('calc:values', $options);
  }

  /**
   * Builds the picker options for one side, flattened across node groups.
   *
   * @param 'input'|'output' $side
   *   The exposure side.
   * @param list<array{node_id: string, port: string}> $entries
   *   The exposure entries already declared on that side.
   * @param array<string, mixed> $config
   *   The node instance's `data.config`.
   *
   * @return array<string, string>
   *   Map of "node_id:port_id" => option label.
   */
  private function pickerOptions(string $side, array $entries, array $config = []): array {
    $this->createCalculatorNodeType();

    $storage = $this->entityTypeManager->getStorage('flowdrop_workflow');
    $entity = $storage->create(['id' => 'picker_wf', 'label' => 'Picker WF']);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $entity);
    $entity->setNodes([
      [
        'id' => 'calc',
        'data' => [
          'label' => 'Calc',
          'metadata' => ['node_type_id' => 'calculator'],
          'config' => $config,
        ],
      ],
    ]);
    $entity->save();

    $form = new FlowDropWorkflowForm();
    $form->setEntity($entity);
    $method = new \ReflectionMethod(FlowDropWorkflowForm::class, 'getAvailableNodePorts');
    $grouped = $method->invoke($form, $side, $entries);
    $this->assertIsArray($grouped);

    $flat = [];
    foreach ($grouped as $group) {
      $this->assertIsArray($group);
      foreach ($group as $key => $label) {
        $this->assertIsString($label);
        $flat[(string) $key] = $label;
      }
    }
    return $flat;
  }

  /**
   * Creates a 'calculator' node type with one hidden and one exposed input.
   *
   * `operation` is connectable but not exposed by default; `values` is
   * connectable and exposed. The reserved `error` output is added by the
   * metadata build and ships hidden.
   */
  private function createCalculatorNodeType(): void {
    $this->entityTypeManager->getStorage('flowdrop_node_type')->create([
      'id' => 'calculator',
      'label' => 'Calculator',
      'enabled' => TRUE,
      'executor_plugin' => 'flowdrop_node_processor:calculator',
      'parameters' => [
        'values' => ['configurable' => TRUE, 'connectable' => TRUE],
        'operation' => [
          'configurable' => TRUE,
          'connectable' => TRUE,
          'exposed_by_default' => FALSE,
        ],
      ],
      'outputs' => [
        'result' => ['exposed' => TRUE],
      ],
    ])->save();
  }

}
