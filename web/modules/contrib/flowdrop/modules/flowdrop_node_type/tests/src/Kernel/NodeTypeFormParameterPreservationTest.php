<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Constants\WhenMissing;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Pins that a node type save never silently drops its stored parameters.
 *
 * The submit path reclassifies every row of the parameters table against the
 * plugin's LIVE parameter schema: which rows are ordinary plugin parameters,
 * which are reserved ports stored in `reserved_port_exposure` instead, and how
 * each default value is typed. That classification is only sound while the
 * schema is readable — and the loader used to answer a transient failure with
 * `["properties" => []]`, which is indistinguishable from a plugin declaring
 * no parameters at all. A plugin that declares its own `loop_back` (foreach,
 * reason, memory_read) therefore had its row filed as the reserved port and
 * skipped, and the save wrote a parameters map missing it — permanent config
 * loss from a momentary plugin failure, surfacing much later as a broken
 * loopback edge.
 *
 * Covers spec-registry: SCH-33
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
class NodeTypeFormParameterPreservationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_type_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');

    // The form's Category select validates against the existing categories.
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_category')
      ->create([
        'id' => 'processing',
        'label' => 'Processing',
        'icon' => 'mdi:cog',
        'color' => '#000000',
        'enabled' => TRUE,
      ])
      ->save();
  }

  /**
   * Creates and saves a node type.
   *
   * @param string $id
   *   The node type ID.
   * @param string $plugin
   *   The executor plugin ID.
   * @param array<string, array<string, mixed>> $parameters
   *   The stored parameter map.
   * @param array<string, bool> $reservedExposure
   *   The stored reserved-port exposure map.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   *   The saved node type.
   */
  private function createNodeType(string $id, string $plugin, array $parameters, array $reservedExposure = []): FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => $plugin,
        'parameters' => $parameters,
        'outputs' => [],
        'reserved_port_exposure' => $reservedExposure,
      ]);
    $entity->save();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    return $entity;
  }

  /**
   * Submits the node type edit form with the given table values.
   *
   * @param \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $entity
   *   The node type to edit.
   * @param array<string, array<string, mixed>> $parameters
   *   The `parameters` table values, as the form would submit them.
   * @param array<string, array<string, mixed>> $outputs
   *   The `outputs` table values.
   * @param string|null $plugin
   *   An executor plugin id to submit INSTEAD of the entity's stored one —
   *   the plugin-switch case. NULL keeps the stored plugin.
   *
   * @return \Drupal\Core\Form\FormStateInterface
   *   The form state after the submit, so callers can read its errors.
   */
  private function submitEditForm(FlowDropNodeTypeInterface $entity, array $parameters, array $outputs = [], ?string $plugin = NULL): FormStateInterface {
    $formObject = $this->container->get('entity_type.manager')
      ->getFormObject('flowdrop_node_type', 'edit');
    $formObject->setEntity($entity);

    $form_state = new FormState();
    $form_state->setValues([
      'id' => (string) $entity->id(),
      'label' => (string) $entity->label(),
      'description' => 'Edited by the test.',
      'category' => 'processing',
      'icon' => 'mdi:cog',
      'visual_type' => 'default',
      'supported_visual_types' => ['default' => 'default'],
      'enabled' => 1,
      'executor_plugin' => $plugin ?? $entity->getExecutorPlugin(),
      'parameters' => $parameters,
      'outputs' => $outputs,
      'tags_csv' => '',
    ]);

    $this->container->get('form_builder')->submitForm($formObject, $form_state);

    return $form_state;
  }

  /**
   * Reloads a node type from storage.
   *
   * @param string $id
   *   The node type ID.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   *   The stored node type.
   */
  private function reload(string $id): FlowDropNodeTypeInterface {
    $stored = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->loadUnchanged($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $stored);
    return $stored;
  }

  /**
   * A plugin-declared `loop_back` survives a round-trip through the form.
   *
   * The row belongs to the parameters table, not to `reserved_port_exposure`,
   * in both directions.
   *
   * Covers spec-registry: SCH-33
   */
  public function testDeclaredLoopBackRoundTripsThroughSave(): void {
    $entity = $this->createNodeType(
      'declared_lb',
      'flowdrop_node_type_test:declared_loop_back_probe',
      [
        ReservedName::PORT_LOOPBACK => [
          'configurable' => FALSE,
          'connectable' => TRUE,
          'required' => FALSE,
          'exposed_by_default' => TRUE,
        ],
      ],
    );

    $form_state = $this->submitEditForm($entity, [
      ReservedName::PORT_LOOPBACK => [
        'configurable' => 0,
        'connectable' => 1,
        'exposed_by_default' => 1,
        'required' => 0,
        'default' => '',
      ],
      ReservedName::PORT_INPUT => ['connectable' => 0, 'exposed_by_default' => 0],
      ReservedName::PORT_TRIGGER => ['connectable' => 1, 'exposed_by_default' => 1],
    ]);

    $this->assertSame([], $form_state->getErrors(), 'A readable schema saves without error.');

    $stored = $this->reload('declared_lb');
    $this->assertArrayHasKey(
      ReservedName::PORT_LOOPBACK,
      $stored->getParameters(),
      'The plugin-declared loop_back must survive the save as an ordinary parameter.',
    );
    $this->assertTrue($stored->getParameters()[ReservedName::PORT_LOOPBACK]['connectable']);
    $this->assertTrue($stored->getParameters()[ReservedName::PORT_LOOPBACK]['exposed_by_default']);
    $this->assertArrayNotHasKey(
      'loop_back_input',
      $stored->getReservedPortExposure(),
      'A declared loop_back never stores through the reserved-exposure map.',
    );
  }

  /**
   * A node type whose loopback IS reserved round-trips its exposure.
   *
   * The mirror of the case above: with the plugin declaring no `loop_back`,
   * the row is the injected reserved port and stores through
   * `reserved_port_exposure` instead of the parameters map.
   *
   * Covers spec-registry: SCH-33
   */
  public function testReservedLoopBackRowRoundTripsItsExposure(): void {
    $entity = $this->createNodeType(
      'reserved_lb',
      'flowdrop_node_type_test:exposure_probe',
      ['visible_in' => ['connectable' => TRUE, 'configurable' => TRUE, 'required' => FALSE]],
      ['loop_back_input' => TRUE],
    );

    $form_state = $this->submitEditForm($entity, [
      'visible_in' => [
        'configurable' => 1,
        'connectable' => 1,
        'exposed_by_default' => 1,
        'required' => 0,
        'default' => '',
      ],
      ReservedName::PORT_INPUT => ['connectable' => 0, 'exposed_by_default' => 0],
      ReservedName::PORT_TRIGGER => ['connectable' => 1, 'exposed_by_default' => 1],
      ReservedName::PORT_LOOPBACK => ['connectable' => 1, 'exposed_by_default' => 1],
    ]);

    $this->assertSame([], $form_state->getErrors());

    $stored = $this->reload('reserved_lb');
    $this->assertArrayNotHasKey(
      ReservedName::PORT_LOOPBACK,
      $stored->getParameters(),
      'The reserved loopback row is not a plugin parameter.',
    );
    // TRUE diverges from the FALSE default (SCH-16), so it is stored.
    $this->assertTrue(
      $stored->getReservedPortExposure()['loop_back_input'] ?? NULL,
      'The reserved loopback exposure round-trips through reserved_port_exposure.',
    );
  }

  /**
   * A schema that will not load refuses the save instead of dropping config.
   *
   * The probe throws from `getParameterSchema()`, which is exactly the
   * transient plugin failure the old loader answered with an empty schema.
   *
   * Covers spec-registry: SCH-33
   */
  public function testSchemaLoadFailureDoesNotLoseStoredParameters(): void {
    $storedParameters = [
      ReservedName::PORT_LOOPBACK => [
        'configurable' => FALSE,
        'connectable' => TRUE,
        'required' => FALSE,
        'exposed_by_default' => TRUE,
      ],
      'query' => [
        'configurable' => TRUE,
        'connectable' => TRUE,
        'required' => TRUE,
        'exposed_by_default' => TRUE,
        'default' => 'cats',
      ],
    ];
    $entity = $this->createNodeType(
      'broken_schema',
      'flowdrop_node_type_test:throwing_probe',
      $storedParameters,
    );

    $form_state = $this->submitEditForm($entity, [
      // The rendered table has no rows to offer (the schema never loaded), but
      // a stale/cached page could still post them; either way the stored map
      // must come through untouched.
      ReservedName::PORT_INPUT => ['connectable' => 0, 'exposed_by_default' => 0],
      ReservedName::PORT_TRIGGER => ['connectable' => 1, 'exposed_by_default' => 1],
    ]);

    $this->assertNotSame([], $form_state->getErrors(), 'An unreadable schema must block the save.');

    $stored = $this->reload('broken_schema');
    $this->assertEquals(
      $storedParameters,
      $stored->getParameters(),
      'A schema-load failure must leave the stored parameters byte-identical.',
    );
  }

  /**
   * A degraded schema — loads, but no properties map — refuses the save too.
   *
   * The non-throwing sibling of the case above: `getParameterSchema()`
   * returns an array without `properties`. The old guard only caught
   * exceptions, so this shape sailed through as an empty schema and
   * reclassified (lost) the stored rows exactly like a throw did.
   *
   * Covers spec-registry: SCH-33
   */
  public function testMalformedSchemaDoesNotLoseStoredParameters(): void {
    $storedParameters = [
      ReservedName::PORT_LOOPBACK => [
        'configurable' => FALSE,
        'connectable' => TRUE,
        'required' => FALSE,
        'exposed_by_default' => TRUE,
      ],
    ];
    $entity = $this->createNodeType(
      'degraded_schema',
      'flowdrop_node_type_test:malformed_schema_probe',
      $storedParameters,
    );

    $form_state = $this->submitEditForm($entity, [
      ReservedName::PORT_INPUT => ['connectable' => 0, 'exposed_by_default' => 0],
      ReservedName::PORT_TRIGGER => ['connectable' => 1, 'exposed_by_default' => 1],
    ]);

    $this->assertNotSame([], $form_state->getErrors(), 'A schema without a properties map must block the save.');

    $stored = $this->reload('degraded_schema');
    $this->assertEquals(
      $storedParameters,
      $stored->getParameters(),
      'A degraded schema must leave the stored parameters byte-identical.',
    );
  }

  /**
   * A submitted plugin switch on the edit form is ignored — stored wins.
   *
   * The edit form renders `executor_plugin` as a hidden element with
   * `#value` set from the ENTITY, so whatever a stale or hostile POST
   * submits, classification always runs against the STORED plugin's schema.
   * That clamp is what makes the old-parameters/new-schema mismatch
   * impossible through the form; this pins it via the sharpest row, the
   * declared `loop_back` that a foreign plugin's schema would misfile as
   * the reserved port.
   *
   * Covers spec-registry: SCH-33
   */
  public function testSubmittedPluginSwitchIsIgnoredOnTheEditForm(): void {
    $entity = $this->createNodeType(
      'switched_plugin',
      'flowdrop_node_type_test:declared_loop_back_probe',
      [
        ReservedName::PORT_LOOPBACK => [
          'configurable' => FALSE,
          'connectable' => TRUE,
          'required' => FALSE,
          'exposed_by_default' => TRUE,
        ],
      ],
    );

    $form_state = $this->submitEditForm(
      $entity,
      [
        'visible_in' => [
          'configurable' => 1,
          'connectable' => 1,
          'exposed_by_default' => 1,
          'required' => 0,
          'default' => '',
        ],
        ReservedName::PORT_INPUT => ['connectable' => 0, 'exposed_by_default' => 0],
        ReservedName::PORT_TRIGGER => ['connectable' => 1, 'exposed_by_default' => 1],
        ReservedName::PORT_LOOPBACK => ['connectable' => 1, 'exposed_by_default' => 1],
      ],
      [],
      'flowdrop_node_type_test:exposure_probe',
    );

    $this->assertSame([], $form_state->getErrors());

    $stored = $this->reload('switched_plugin');
    $this->assertSame(
      'flowdrop_node_type_test:declared_loop_back_probe',
      $stored->getExecutorPlugin(),
      'The hidden #value clamps the plugin to the stored one.',
    );
    $this->assertArrayHasKey(
      ReservedName::PORT_LOOPBACK,
      $stored->getParameters(),
      'Classified against the STORED schema, loop_back stays a declared parameter.',
    );
    $this->assertArrayNotHasKey(
      'loop_back_input',
      $stored->getReservedPortExposure(),
      'The foreign plugin\'s reserved reading of the row never lands.',
    );
  }

  /**
   * The submit path alone preserves them, even with validation bypassed.
   *
   * `validateForm()` is the primary seam, but a programmatic caller invoking
   * the submit handler directly must not be able to write the accidental
   * empty map either.
   *
   * Covers spec-registry: SCH-33
   */
  public function testSubmitHandlerPreservesStoredParametersWithoutValidation(): void {
    $storedParameters = [
      'query' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE],
    ];
    $entity = $this->createNodeType(
      'broken_schema_submit',
      'flowdrop_node_type_test:throwing_probe',
      $storedParameters,
    );

    $formObject = $this->container->get('entity_type.manager')
      ->getFormObject('flowdrop_node_type', 'edit');
    $formObject->setEntity($entity);

    $form_state = new FormState();
    $form_state->setValues([
      'description' => '',
      'category' => 'processing',
      'icon' => 'mdi:cog',
      'visual_type' => 'default',
      'supported_visual_types' => ['default' => 'default'],
      'enabled' => 1,
      'executor_plugin' => 'flowdrop_node_type_test:throwing_probe',
      'parameters' => ['query' => ['configurable' => 1, 'connectable' => 1, 'required' => 0, 'default' => '']],
      'outputs' => [],
      'tags_csv' => '',
    ]);

    $form = [];
    $formObject->submitForm($form, $form_state);

    $built = $formObject->getEntity();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $built);
    $this->assertEquals(
      $storedParameters,
      $built->getParameters(),
      'The submit handler writes the stored map back rather than an accidental empty one.',
    );
  }

  /**
   * The `when_missing` flag saves as `skip` only on a required parameter.
   *
   * The select is disabled (and so not submitted) while Req'd is off, and a
   * `fail` choice is the default, so neither is written: a node type that
   * never opts in keeps the exact parameter map it had before the flag.
   *
   * Covers spec-registry: CFG-20
   */
  public function testWhenMissingIsStoredOnlyAsSkipWhenRequired(): void {
    $entity = $this->createNodeType(
      'when_missing_probe',
      'flowdrop_node_type_test:exposure_probe',
      [
        'visible_in' => ['configurable' => FALSE, 'connectable' => TRUE, 'required' => TRUE],
        'hidden_in' => ['configurable' => FALSE, 'connectable' => TRUE, 'required' => FALSE],
      ],
    );

    $built = $this->runSubmitHandler($entity, [
      'visible_in' => $this->row(1, WhenMissing::SKIP),
      // Not required: a submitted `skip` (a programmatic submit can send one
      // the disabled select would not) has no effect and is not stored.
      'hidden_in' => $this->row(0, WhenMissing::SKIP),
    ]);
    $this->assertSame(WhenMissing::SKIP, $built->getParameters()['visible_in'][WhenMissing::KEY] ?? NULL);
    $this->assertArrayNotHasKey(WhenMissing::KEY, $built->getParameters()['hidden_in']);

    // The flag passes the strict config schema check on save.
    $built->save();
    $this->assertSame(WhenMissing::SKIP, $this->reload('when_missing_probe')->getParameters()['visible_in'][WhenMissing::KEY] ?? NULL);

    // Back to `fail`: the key goes, rather than being stored as the default.
    $built = $this->runSubmitHandler($this->reload('when_missing_probe'), [
      'visible_in' => $this->row(1, WhenMissing::FAIL),
      'hidden_in' => $this->row(0),
    ]);
    $this->assertArrayNotHasKey(WhenMissing::KEY, $built->getParameters()['visible_in']);
  }

  /**
   * Runs the edit form's submit handler and returns the entity it built.
   *
   * @param \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $entity
   *   The node type to edit.
   * @param array<string, array<string, mixed>> $parameters
   *   The `parameters` table values.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   *   The entity as the submit handler left it (unsaved).
   */
  private function runSubmitHandler(FlowDropNodeTypeInterface $entity, array $parameters): FlowDropNodeTypeInterface {
    $formObject = $this->container->get('entity_type.manager')
      ->getFormObject('flowdrop_node_type', 'edit');
    $formObject->setEntity($entity);

    $form_state = new FormState();
    $form_state->setValues([
      'description' => '',
      'category' => 'processing',
      'icon' => 'mdi:cog',
      'visual_type' => 'default',
      'supported_visual_types' => ['default' => 'default'],
      'enabled' => 1,
      'executor_plugin' => $entity->getExecutorPlugin(),
      'parameters' => $parameters,
      'outputs' => [],
      'tags_csv' => '',
    ]);
    $form = [];
    $formObject->submitForm($form, $form_state);

    $built = $formObject->getEntity();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $built);
    return $built;
  }

  /**
   * One parameters-table row of a connectable, non-configurable parameter.
   *
   * @param int $required
   *   The Req'd checkbox value.
   * @param string|null $whenMissing
   *   The If missing select value, or NULL when the select is not submitted.
   *
   * @return array<string, mixed>
   *   The row values.
   */
  private function row(int $required, ?string $whenMissing = NULL): array {
    $row = [
      'configurable' => 0,
      'connectable' => 1,
      'exposed_by_default' => 1,
      'required' => $required,
      'default' => '',
    ];
    if ($whenMissing !== NULL) {
      $row[WhenMissing::KEY] = $whenMissing;
    }
    return $row;
  }

}
