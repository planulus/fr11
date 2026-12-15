<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration_connector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that an orchestration trigger config passes strict schema validation.
 *
 * Strict config schema checking is on by default for kernel and functional
 * tests, so a trigger config carrying undeclared keys fails before a test can
 * assert anything. flowdrop_trigger.conditions is a closed mapping whose only
 * extension point is the "custom" key, so every event-type-specific condition
 * this module writes has to live there.
 *
 * spec-registry: OCX-5
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class OrchestrationTriggerConfigSchemaTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'orchestration',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_trigger',
    'flowdrop_orchestration_connector',
  ];

  /**
   * Tests a trigger config with orchestration conditions validates cleanly.
   */
  public function testOrchestrationTriggerConfigIsSchemaValid(): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_trigger_config');

    $config = $storage->create([
      'id' => 'schema_probe__orchestration_trigger_1',
      'label' => 'Schema probe',
      'workflow_id' => 'schema_probe',
      'node_id' => 'orchestration_trigger.1',
      'event_type' => 'orchestration.invoke',
      'conditions' => [
        'custom' => [
          'payload_schema' => [
            'type' => 'object',
            'additionalProperties' => TRUE,
            'properties' => [
              'title' => ['type' => 'string', 'title' => 'Title'],
            ],
          ],
          'required_fields' => ['title'],
        ],
      ],
    ]);
    $config->save();

    $name = 'flowdrop_trigger.trigger_config.schema_probe__orchestration_trigger_1';
    $data = $this->config($name)->get();
    $this->assertIsArray($data);
    $violations = $this->container->get('config.typed')
      ->createFromNameAndData($name, $data)
      ->validate();

    $messages = [];
    foreach ($violations as $violation) {
      $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
    }

    $this->assertSame([], $messages, 'Orchestration trigger config has no schema violations.');
  }

  /**
   * Tests the event type declares its conditions under the "custom" key.
   *
   * Guards the regression directly: a future edit that moves payload_schema
   * back alongside entity_types / form_ids would validate here, not in the
   * wild.
   */
  public function testParameterSchemaDeclaresConditionsUnderCustom(): void {
    $schema = $this->container->get('plugin.manager.flowdrop_event_type')
      ->createInstance('orchestration.invoke')
      ->getParameterSchema();

    $properties = $schema['properties'];
    $this->assertIsArray($properties);
    $this->assertArrayHasKey('custom', $properties);

    $customProperty = $properties['custom'];
    $this->assertIsArray($customProperty);
    $custom = $customProperty['properties'] ?? NULL;
    $this->assertIsArray($custom);
    $this->assertArrayHasKey('payload_schema', $custom);
    $this->assertArrayHasKey('required_fields', $custom);

    // Nothing may be declared at the top level of conditions: the mapping is
    // closed and those keys would not validate.
    $this->assertSame(['custom'], array_keys($properties));
  }

}
