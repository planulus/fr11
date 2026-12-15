<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the dedicated permission gating confirmation governance.
 *
 * Confirmation governance carries its own grant, `administer flowdrop
 * confirmation policy`: being able to rename a node type must not imply
 * being able to disarm its confirmation gate. The fieldset is hidden via
 * #access for editors without the grant, and — the Drupal classic this test
 * exists to pin — a save through the access-denied form preserves the stored
 * `confirmation` mapping byte-identical instead of clobbering it with
 * form-state defaults.
 *
 * Covers spec-registry: RT-GATE-14 (permission-gated governance fieldset).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
class NodeTypeConfirmationPermissionTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_node_type', 'flowdrop_node_type_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The id of the node type under test.
   */
  private const NODE_TYPE_ID = 'gated_type';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // A stored mapping whose shape differs from the form defaults on every
    // axis that matters: policy set, the author `waive` control revoked. Any
    // clobber by unseen form-state defaults changes these bytes.
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
    $nodeType = $storage->create([
      'id' => self::NODE_TYPE_ID,
      'label' => 'Gated Type',
      'category' => 'data',
      'executor_plugin' => 'exposure_probe',
    ]);
    \assert($nodeType instanceof FlowDropNodeTypeInterface);
    $nodeType->setConfirmation(new ConfirmationSettings(
      policy: ConfirmationSettings::POLICY_ASK,
      authorControls: [ConfirmationSettings::CONTROL_REQUIRE],
      dynamicControls: [ConfirmationSettings::CONTROL_REQUIRE],
    ));
    $nodeType->save();
  }

  /**
   * Without the grant the fieldset is hidden and a save never clobbers.
   */
  public function testSaveWithoutGrantPreservesStoredMapByteIdentical(): void {
    $before = $this->rawConfirmation();
    $this->assertNotSame([], $before);

    $this->drupalLogin($this->drupalCreateUser(['administer flowdrop_node_type']));
    $this->drupalGet($this->editUrl());

    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    // The governance fieldset is not rendered.
    $assert->fieldNotExists('confirmation[policy]');
    $assert->fieldNotExists('confirmation[author_controls][waive]');
    $assert->fieldNotExists('confirmation[dynamic_controls][require]');

    // The save itself must go through — only the governance map is off
    // limits, not the rest of the node type.
    $this->submitForm(['label' => 'Renamed Gated Type'], 'Save');
    $assert->pageTextContains('Updated Renamed Gated Type.');
    $this->assertSame('Renamed Gated Type', (string) $this->reloadNodeType()->label());

    // The stored mapping survives byte-identical: same keys, same order,
    // same list shapes.
    $this->assertSame($before, $this->rawConfirmation());
  }

  /**
   * With the grant the fieldset renders and its choices are stored.
   */
  public function testSaveWithGrantWritesGovernance(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer flowdrop_node_type',
      'administer flowdrop confirmation policy',
    ]));
    $this->drupalGet($this->editUrl());

    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->fieldExists('confirmation[policy]');
    $assert->fieldValueEquals('confirmation[policy]', ConfirmationSettings::POLICY_ASK);

    $this->submitForm([
      'confirmation[policy]' => ConfirmationSettings::POLICY_SKIP,
      'confirmation[author_controls][waive]' => TRUE,
    ], 'Save');
    $assert->pageTextContains('Updated Gated Type.');

    $confirmation = $this->reloadNodeType()->getConfirmation();
    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $confirmation->policy);
    $this->assertContains(ConfirmationSettings::CONTROL_WAIVE, $confirmation->authorControls);
  }

  /**
   * The raw stored `confirmation` mapping, as exported.
   *
   * @return array<string, mixed>
   *   The raw mapping.
   */
  private function rawConfirmation(): array {
    $raw = $this->config('flowdrop_node_type.flowdrop_node_type.' . self::NODE_TYPE_ID)
      ->get('confirmation');
    $confirmation = [];
    if (is_array($raw)) {
      foreach ($raw as $key => $value) {
        $confirmation[(string) $key] = $value;
      }
    }
    return $confirmation;
  }

  /**
   * Reloads the node type fresh from storage.
   */
  private function reloadNodeType(): FlowDropNodeTypeInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
    $storage->resetCache([self::NODE_TYPE_ID]);
    $nodeType = $storage->load(self::NODE_TYPE_ID);
    \assert($nodeType instanceof FlowDropNodeTypeInterface);
    return $nodeType;
  }

  /**
   * The edit-form URL of the node type under test.
   */
  private function editUrl(): string {
    return '/admin/flowdrop/config/node-types/' . self::NODE_TYPE_ID;
  }

}
