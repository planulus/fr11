<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers delivery of the shipped confirmation policies to existing sites.
 *
 * `config/install` declares each node type's confirmation policy, but reaches
 * fresh installs only. On every existing site the declaration is inert and
 * the type keeps deriving from `HasSideEffectsInterface` — which fails closed
 * to "ask", so a memory write pauses for operator approval it was never meant
 * to need. The 2.2 grandfather sweep cannot fix that: it ran once, over the
 * node types that existed then, and `conversation_buffer` postdates it.
 *
 * The fixture reproduces a pre-upgrade site the same way MemoryUpgradePathTest
 * does — by removing from the imported config exactly what the release added,
 * here the `confirmation` mapping.
 *
 * What the pass must NOT do carries as much weight as what it must: an
 * undecided policy is the only thing it may write. A stored policy is an
 * admin's answer, a legacy tri-state is an admin's answer awaiting
 * translation, and a narrowed control list is an admin's revocation — none of
 * them may be reinstated by an update hook that ships a default.
 *
 * Covers spec-registry: RT-GATE-15 (an update hook never overwrites an answer).
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
class ShippedConfirmationPolicyTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_memory',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_node_category', 'flowdrop_node_type', 'flowdrop_memory']);
    $this->container->get('module_handler')->loadInclude('flowdrop_memory', 'post_update.php');
  }

  /**
   * Loads a node type, failing the test rather than returning NULL.
   */
  private function load(string $id): FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    return $entity;
  }

  /**
   * Reproduces a pre-upgrade site: the confirmation mapping never stored.
   *
   * @param string $id
   *   The node type to regress.
   */
  private function undecide(string $id): void {
    $nodeType = $this->load($id);
    $nodeType->setConfirmation(ConfirmationSettings::defaults());
    $nodeType->save();
    $this->assertNull($this->load($id)->getConfirmation()->policy);
  }

  /**
   * The shipped policy reaches an existing site's undecided node types.
   */
  public function testUndecidedTypesReceiveTheShippedPolicy(): void {
    foreach (['conversation_buffer', 'memory_write', 'memory_delete'] as $id) {
      $this->undecide($id);
    }

    $summary = flowdrop_memory_post_update_stamp_shipped_confirmation_policies();

    foreach (['conversation_buffer', 'memory_write', 'memory_delete'] as $id) {
      $this->assertSame(
        ConfirmationSettings::POLICY_SKIP,
        $this->load($id)->getConfirmation()->policy,
        "$id did not receive its shipped policy."
      );
      $this->assertStringContainsString($id, $summary);
    }
  }

  /**
   * A second run stamps nothing — the pass is idempotent.
   */
  public function testRerunStampsNothing(): void {
    $this->undecide('conversation_buffer');
    flowdrop_memory_post_update_stamp_shipped_confirmation_policies();

    $summary = flowdrop_memory_post_update_stamp_shipped_confirmation_policies();

    $this->assertStringNotContainsString('conversation_buffer', $summary);
  }

  /**
   * An admin's stored policy survives, and so does a narrowed control list.
   *
   * `ask` is the opposite of what the module ships, so a pass that reinstated
   * defaults would be unmistakable here. The emptied author-control list is
   * the sharper half: it is a revocation, and the pass writes a policy onto
   * settings it must otherwise leave alone.
   */
  public function testAnAdminChoiceIsNeverOverwritten(): void {
    $nodeType = $this->load('conversation_buffer');
    $nodeType->setConfirmation(new ConfirmationSettings(
      policy: ConfirmationSettings::POLICY_ASK,
      authorControls: [],
      dynamicControls: [],
    ));
    $nodeType->save();

    flowdrop_memory_post_update_stamp_shipped_confirmation_policies();

    $settings = $this->load('conversation_buffer')->getConfirmation();
    $this->assertSame(ConfirmationSettings::POLICY_ASK, $settings->policy);
    $this->assertSame([], $settings->authorControls);
  }

  /**
   * A control list narrowed while the policy stayed undecided is preserved.
   *
   * The pass delivers a policy, not a settings object: an admin who unchecked
   * the author waiver on a type whose policy still derived must not have it
   * handed back by an update.
   */
  public function testNarrowedControlsSurviveTheStamp(): void {
    $nodeType = $this->load('conversation_buffer');
    $nodeType->setConfirmation(new ConfirmationSettings(
      policy: NULL,
      authorControls: [ConfirmationSettings::CONTROL_REQUIRE],
      dynamicControls: [],
    ));
    $nodeType->save();

    flowdrop_memory_post_update_stamp_shipped_confirmation_policies();

    $settings = $this->load('conversation_buffer')->getConfirmation();
    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $settings->policy);
    $this->assertSame([ConfirmationSettings::CONTROL_REQUIRE], $settings->authorControls);
  }

  /**
   * A stored 2.1.x tri-state is left for the migrate pass to translate.
   *
   * The tri-state IS an admin's answer, just in the pre-2.2 shape. Stamping a
   * shipped default over it would discard the answer and, on a site whose
   * value was TRUE ("Always"), silently ungate a node the admin had locked.
   *
   * The fixture is written as raw config, not through the entity: a 2.1-era
   * shape is a legacy value with NO confirmation mapping, and saving the
   * entity is precisely what folds it forward (`preSave()`), so an entity API
   * fixture cannot express the state this pass has to tolerate.
   */
  public function testLegacyTriStateIsLeftAlone(): void {
    $config = $this->config('flowdrop_node_type.flowdrop_node_type.conversation_buffer');
    $config->clear('confirmation')->set('requires_confirmation', TRUE)->save();

    flowdrop_memory_post_update_stamp_shipped_confirmation_policies();

    $reloaded = $this->load('conversation_buffer');
    $this->assertNull($reloaded->getConfirmation()->policy);
    $this->assertTrue($reloaded->getRequiresConfirmation());
  }

}
