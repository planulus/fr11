<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;

/**
 * Pins the node type form's "exposed by default" checkboxes.
 *
 * The form is the one place the plugin's `x-exposed-by-default` suggestion is
 * allowed to influence anything: it seeds the checkbox when config carries no
 * saved value yet (a new node type, or a parameter the plugin added since the
 * last save), and the author's save then freezes the answer into config, which
 * is what execution reads. Three properties are load-bearing:
 *
 * - A saved value always wins over the suggestion.
 * - The suggestion is consulted only while the port actually exists — an
 *   un-ticked Connectable (inputs) or Exposed (outputs) reads unchecked, so a
 *   disabled row never shows a greyed-out tick for a port that is not there.
 * - The checkbox is `#states`-gated to that same sibling checkbox, so it is
 *   editable only while the port exists. A disabled checkbox is not submitted,
 *   which is what clears the value.
 *
 * Covers spec-registry: EXPO-16 (form seeding and #states gating).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
class NodeTypeFormExposureSeedingTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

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
  }

  /**
   * Builds the edit form of a node type on the exposure probe.
   *
   * The probe declares `visible_in`/`visible_out` with no suggestion and
   * `hidden_in`/`hidden_out` with `x-exposed-by-default: false`.
   *
   * @param string $id
   *   The node type ID.
   * @param array<string, array<string, mixed>> $parameters
   *   The parameter config map.
   * @param array<string, array<string, mixed>> $outputs
   *   The output config map.
   *
   * @return array<string, mixed>
   *   The built form render array.
   */
  private function buildForm(string $id, array $parameters, array $outputs): array {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_type_test:exposure_probe',
        'parameters' => $parameters,
        'outputs' => $outputs,
      ]);
    $entity->save();

    /** @var array<string, mixed> $form */
    $form = $this->container->get('entity.form_builder')->getForm($entity, 'edit');
    return $form;
  }

  /**
   * A parameter row's exposure checkbox from a built form.
   *
   * @param array<string, mixed> $form
   *   The built form.
   * @param string $name
   *   The parameter name.
   *
   * @return array<string, mixed>
   *   The checkbox element.
   */
  private function parameterCheckbox(array $form, string $name): array {
    return $this->assertArrayPathArray($form, "parameters_section.parameters.{$name}.exposed_by_default");
  }

  /**
   * An output row's exposure checkbox from a built form.
   *
   * @param array<string, mixed> $form
   *   The built form.
   * @param string $name
   *   The output name.
   *
   * @return array<string, mixed>
   *   The checkbox element.
   */
  private function outputCheckbox(array $form, string $name): array {
    return $this->assertArrayPathArray($form, "outputs_section.outputs.{$name}.exposed_by_default");
  }

  /**
   * With no saved value, a shown port seeds from the plugin suggestion.
   */
  public function testShownPortSeedsFromThePluginSuggestion(): void {
    $form = $this->buildForm('seed_shown', [
      'visible_in' => ['connectable' => TRUE],
      'hidden_in' => ['connectable' => TRUE],
    ], [
      'visible_out' => ['exposed' => TRUE],
      'hidden_out' => ['exposed' => TRUE],
    ]);

    $this->assertTrue((bool) $this->parameterCheckbox($form, 'visible_in')['#default_value'],
      'A parameter the plugin says nothing about seeds exposed.');
    $this->assertFalse((bool) $this->parameterCheckbox($form, 'hidden_in')['#default_value'],
      'A parameter the plugin declares hidden seeds unchecked.');

    $this->assertTrue((bool) $this->outputCheckbox($form, 'visible_out')['#default_value'],
      'An output the plugin says nothing about seeds exposed.');
    $this->assertFalse((bool) $this->outputCheckbox($form, 'hidden_out')['#default_value'],
      'An output the plugin declares hidden seeds unchecked.');
  }

  /**
   * A port that does not exist reads unchecked, whatever the plugin says.
   */
  public function testPortThatDoesNotExistReadsUnchecked(): void {
    $form = $this->buildForm('seed_absent', [
      // No input port at all: exposure is meaningless here.
      'visible_in' => ['connectable' => FALSE, 'configurable' => TRUE],
    ], [
      // The node type removed the output port.
      'visible_out' => ['exposed' => FALSE],
    ]);

    $this->assertFalse((bool) $this->parameterCheckbox($form, 'visible_in')['#default_value'],
      'A non-connectable parameter must not show a tick for a port that does not exist.');
    $this->assertFalse((bool) $this->outputCheckbox($form, 'visible_out')['#default_value'],
      'An un-exposed output must not show a tick for a port that does not exist.');
  }

  /**
   * A saved config value wins over the plugin suggestion, both ways.
   */
  public function testSavedValueWinsOverTheSuggestion(): void {
    $form = $this->buildForm('seed_saved', [
      // Plugin: silent. Config: hidden.
      'visible_in' => ['connectable' => TRUE, 'exposed_by_default' => FALSE],
      // Plugin: hidden. Config: exposed.
      'hidden_in' => ['connectable' => TRUE, 'exposed_by_default' => TRUE],
    ], [
      'visible_out' => ['exposed' => TRUE, 'exposed_by_default' => FALSE],
      'hidden_out' => ['exposed' => TRUE, 'exposed_by_default' => TRUE],
    ]);

    $this->assertFalse((bool) $this->parameterCheckbox($form, 'visible_in')['#default_value']);
    $this->assertTrue((bool) $this->parameterCheckbox($form, 'hidden_in')['#default_value']);
    $this->assertFalse((bool) $this->outputCheckbox($form, 'visible_out')['#default_value']);
    $this->assertTrue((bool) $this->outputCheckbox($form, 'hidden_out')['#default_value']);
  }

  /**
   * Each checkbox is enabled only while its port exists.
   */
  public function testCheckboxIsStatesGatedOnThePortExisting(): void {
    $form = $this->buildForm('seed_states', [
      'visible_in' => ['connectable' => TRUE],
    ], [
      'visible_out' => ['exposed' => TRUE],
    ]);

    $this->assertSame(
      ['enabled' => [':input[name="parameters[visible_in][connectable]"]' => ['checked' => TRUE]]],
      $this->parameterCheckbox($form, 'visible_in')['#states'],
      'The input exposure checkbox must be gated on its Connectable sibling.',
    );
    $this->assertSame(
      ['enabled' => [':input[name="outputs[visible_out][exposed]"]' => ['checked' => TRUE]]],
      $this->outputCheckbox($form, 'visible_out')['#states'],
      'The output exposure checkbox must be gated on its Exposed sibling.',
    );
  }

}
