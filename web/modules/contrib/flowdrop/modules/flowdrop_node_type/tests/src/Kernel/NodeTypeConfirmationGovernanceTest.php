<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Covers the confirmation governance settings on node type config.
 *
 * Requiring confirmation is a governance decision, not a processor property:
 * the `confirmation` mapping stores a policy (`ask` / `skip` / unset =
 * derive from the plugin at gate time) plus per-mode allowed-control lists.
 * A node type that never stored the mapping resolves to the defaults; a
 * stored mapping is taken literally (an emptied control list means the admin
 * revoked everything, not "use the default").
 *
 * The two post_updates are the non-breaking upgrade path and must compose in
 * either execution order:
 * - the grandfather stamps `policy: skip` on exactly the node types whose
 *   behavior the fail-closed derived default would have flipped (policy
 *   undecided AND plugin side-effecting) — pre-update reality made explicit;
 * - the migrate pass carries a stored 2.1.x tri-state over: TRUE ("Always")
 *   becomes `ask` with the author `waive` control withheld, FALSE ("Never")
 *   becomes `skip` with the default controls, and the legacy key is shed.
 *
 * The post_updates run once; config imported after them (a 2.1-era export
 * onto a 2.2 site) is folded forward by FlowDropNodeType::preSave() with the
 * same translation, so no import path leaves an inert legacy value behind.
 *
 * Covers spec-registry: RT-GATE-7 (storage half: the unset policy is never
 * collapsed at rest, defaults resolve only for a never-stored mapping, and
 * revocation is representable — an emptied control list round-trips as
 * empty).
 * Covers spec-registry: RT-GATE-10 (upgrade fidelity: the grandfather and
 * the migrate pass preserve pre-update behavior, in either execution order;
 * the preSave() fold covers the same translation on the import path).
 * Covers spec-registry: RT-GATE-11 (post_update arm: an unresolvable plugin
 * is never stamped skip — the type keeps deriving, fail closed).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
class NodeTypeConfirmationGovernanceTest extends KernelTestBase {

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
    $this->container->get('module_handler')
      ->loadInclude('flowdrop_node_type', 'php', 'flowdrop_node_type.post_update');
  }

  /**
   * Creates and reloads a node type, optionally with stored settings.
   */
  private function createNodeType(string $id, ?ConfirmationSettings $confirmation = NULL, string $plugin = 'flowdrop_node_type_test:exposure_probe'): FlowDropNodeTypeInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type');
    $values = [
      'id' => $id,
      'label' => ucfirst($id),
      'enabled' => TRUE,
      'executor_plugin' => $plugin,
    ];
    if ($confirmation !== NULL) {
      $values['confirmation'] = $confirmation->toArray();
    }
    $storage->create($values)->save();
    return $this->reload($id);
  }

  /**
   * Stamps a legacy 2.1.x tri-state value into raw active config.
   *
   * The key is no longer exported, so a save sheds it — exactly like a real
   * upgraded site, whose active config still carries the key until the
   * migrate pass resaves. Writing raw config reproduces that state.
   */
  private function stampLegacy(string $id, bool $value): void {
    $this->container->get('config.factory')
      ->getEditable("flowdrop_node_type.flowdrop_node_type.$id")
      ->set('requires_confirmation', $value)
      ->save();
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->resetCache([$id]);
  }

  /**
   * Reloads a node type fresh from storage.
   */
  private function reload(string $id): FlowDropNodeTypeInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type');
    $storage->resetCache([$id]);
    $entity = $storage->load($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    return $entity;
  }

  /**
   * A node type that never stored the mapping resolves to the defaults.
   */
  public function testAbsentMappingResolvesToDefaults(): void {
    $settings = $this->createNodeType('unset_type')->getConfirmation();
    $this->assertNull($settings->policy);
    $this->assertSame([ConfirmationSettings::CONTROL_WAIVE, ConfirmationSettings::CONTROL_REQUIRE], $settings->authorControls);
    $this->assertSame([], $settings->dynamicControls);
  }

  /**
   * Stored settings survive the round-trip literally, revocation included.
   */
  public function testStoredSettingsRoundTrip(): void {
    $stored = $this->createNodeType('locked_on', new ConfirmationSettings(
      policy: ConfirmationSettings::POLICY_ASK,
      authorControls: [ConfirmationSettings::CONTROL_REQUIRE],
      dynamicControls: [ConfirmationSettings::CONTROL_REQUIRE],
    ))->getConfirmation();
    $this->assertSame(ConfirmationSettings::POLICY_ASK, $stored->policy);
    $this->assertSame([ConfirmationSettings::CONTROL_REQUIRE], $stored->authorControls);
    $this->assertTrue($stored->dynamicMay(ConfirmationSettings::CONTROL_REQUIRE));
    $this->assertFalse($stored->authorMay(ConfirmationSettings::CONTROL_WAIVE));

    // A stored mapping with everything revoked stays revoked — it must not
    // fall back to the defaults, which would silently re-grant controls.
    $revoked = $this->createNodeType('revoked', new ConfirmationSettings(
      policy: NULL,
      authorControls: [],
      dynamicControls: [],
    ))->getConfirmation();
    $this->assertSame([], $revoked->authorControls);

    // Clearing restores the defaults.
    $entity = $this->reload('locked_on');
    $entity->setConfirmation(NULL)->save();
    $this->assertSame(ConfirmationSettings::defaults()->authorControls, $this->reload('locked_on')->getConfirmation()->authorControls);
  }

  /**
   * The grandfather stamps skip only where behavior would have flipped.
   *
   * Covers spec-registry: RT-GATE-11 (post_update arm: a type whose plugin
   * cannot be resolved is never stamped skip — skipping the stamp keeps it
   * deriving, which fails closed at the gate).
   */
  public function testGrandfatherStampsSkipOnlyWhereBehaviorWouldFlip(): void {
    $this->createNodeType('flips', NULL, 'flowdrop_node_type_test:side_effect_probe');
    $this->createNodeType('derives');
    $this->createNodeType('chosen_ask', new ConfirmationSettings(ConfirmationSettings::POLICY_ASK, [], []), 'flowdrop_node_type_test:side_effect_probe');
    $this->createNodeType('ghost', NULL, 'flowdrop_node_type_test:never_existed');

    $summary = flowdrop_node_type_post_update_grandfather_requires_confirmation();

    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $this->reload('flips')->getConfirmation()->policy,
      'A side-effecting type with no policy is grandfathered to an explicit skip.');
    $this->assertNull($this->reload('derives')->getConfirmation()->policy,
      'A side-effect-free type keeps deriving — nothing gets baked.');
    $this->assertSame(ConfirmationSettings::POLICY_ASK, $this->reload('chosen_ask')->getConfirmation()->policy,
      "An explicit 2.2 policy is the admin's choice and is untouched.");
    $this->assertNull($this->reload('ghost')->getConfirmation()->policy,
      'A type whose plugin cannot be resolved is NOT stamped skip — it keeps deriving, fail closed.');
    $this->assertStringContainsString('1 node type(s)', $summary,
      'Only the flipping type was touched; everything else was not even resaved.');
  }

  /**
   * The migrate pass carries the 2.1.x tri-state over, meaning preserved.
   */
  public function testMigrateCarriesLegacyTriStateOver(): void {
    $this->createNodeType('was_always', NULL, 'flowdrop_node_type_test:side_effect_probe');
    $this->stampLegacy('was_always', TRUE);
    $this->createNodeType('was_never');
    $this->stampLegacy('was_never', FALSE);

    flowdrop_node_type_post_update_migrate_confirmation_governance();

    $always = $this->reload('was_always');
    $this->assertSame(ConfirmationSettings::POLICY_ASK, $always->getConfirmation()->policy);
    $this->assertFalse($always->getConfirmation()->authorMay(ConfirmationSettings::CONTROL_WAIVE),
      'The 2.1.x lock survives: Always becomes ask with the waive control withheld.');
    $this->assertTrue($always->getConfirmation()->authorMay(ConfirmationSettings::CONTROL_REQUIRE));

    $never = $this->reload('was_never');
    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $never->getConfirmation()->policy);
    $this->assertTrue($never->getConfirmation()->authorMay(ConfirmationSettings::CONTROL_WAIVE),
      'Never becomes skip with the default controls — instances kept the full choice on 2.1.x.');

    foreach (['was_always', 'was_never'] as $id) {
      $this->assertNull(
        $this->container->get('config.factory')->get("flowdrop_node_type.flowdrop_node_type.$id")->get('requires_confirmation'),
        'The legacy key is shed by the migrating save.'
      );
    }
  }

  /**
   * Saving a 2.1-shaped entity folds the legacy tri-state forward.
   *
   * The post_updates never re-run, so a 2.1-era export imported onto an
   * already-updated site (new environment builds, site copies) reaches
   * storage only through an entity save — config import creates the entity
   * from the sync data and saves it, which is exactly what creating the
   * entity with the legacy key reproduces. preSave() must apply the same
   * translation the migrate pass uses and shed the legacy key, so the value
   * governs instead of hydrating silently inert.
   *
   * Covers spec-registry: RT-GATE-10 (import path: existing boolean values
   * keep working when they arrive via import, not just via the post_update).
   */
  public function testPreSaveFoldsLegacyTriStateForwardOnImport(): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type');

    foreach (['imported_always' => TRUE, 'imported_never' => FALSE] as $id => $legacy) {
      $storage->create([
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_type_test:exposure_probe',
        'requires_confirmation' => $legacy,
      ])->save();
    }

    $always = $this->reload('imported_always')->getConfirmation();
    $this->assertSame(ConfirmationSettings::POLICY_ASK, $always->policy);
    $this->assertFalse($always->authorMay(ConfirmationSettings::CONTROL_WAIVE),
      'The 2.1.x lock survives the import path: Always becomes ask with the waive control withheld.');
    $this->assertTrue($always->authorMay(ConfirmationSettings::CONTROL_REQUIRE));

    $never = $this->reload('imported_never')->getConfirmation();
    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $never->policy);
    $this->assertTrue($never->authorMay(ConfirmationSettings::CONTROL_WAIVE),
      'Never becomes skip with the default controls on the import path too.');

    foreach (['imported_always', 'imported_never'] as $id) {
      $this->assertNull(
        $this->container->get('config.factory')->get("flowdrop_node_type.flowdrop_node_type.$id")->get('requires_confirmation'),
        'The legacy key is shed by the folding save.'
      );
    }

    // A present confirmation map always wins: the legacy value is inert next
    // to it and is only dropped, never folded over the map.
    $storage->create([
      'id' => 'imported_both',
      'label' => 'Imported both',
      'enabled' => TRUE,
      'executor_plugin' => 'flowdrop_node_type_test:exposure_probe',
      'requires_confirmation' => TRUE,
      'confirmation' => (new ConfirmationSettings(
        policy: ConfirmationSettings::POLICY_SKIP,
        authorControls: [],
        dynamicControls: [],
      ))->toArray(),
    ])->save();
    $both = $this->reload('imported_both')->getConfirmation();
    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $both->policy,
      'A stored governance map is not overwritten by a stray legacy value.');
    $this->assertSame([], $both->authorControls);
  }

  /**
   * The two upgrade passes compose in either execution order.
   *
   * Their targets are disjoint by construction — the grandfather only
   * touches node types WITHOUT a stored legacy value or policy, the migrate
   * pass only those WITH a legacy value — so a 2.0.x site (both pending, in
   * whatever order the update runner picks) converges on the same state.
   */
  public function testUpgradePassesAreOrderIndependent(): void {
    $this->createNodeType('flips', NULL, 'flowdrop_node_type_test:side_effect_probe');
    $this->createNodeType('legacy_on', NULL, 'flowdrop_node_type_test:side_effect_probe');
    $this->stampLegacy('legacy_on', TRUE);

    // Reverse order: migrate first, then grandfather.
    flowdrop_node_type_post_update_migrate_confirmation_governance();
    flowdrop_node_type_post_update_grandfather_requires_confirmation();

    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $this->reload('flips')->getConfirmation()->policy);
    $this->assertSame(ConfirmationSettings::POLICY_ASK, $this->reload('legacy_on')->getConfirmation()->policy,
      'A migrated ask is not overwritten by a later grandfather run.');
  }

}
