<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the flowdrop_memory upgrade path for this release's config.
 *
 * `config/install` runs on module INSTALL only, so a config-affecting change
 * shipped in an update reaches fresh installs and skips every existing site.
 * `appended` is the first output port this module has added since its node
 * type shipped, and the first post_update hook the module has ever carried —
 * neither has any prior test to inherit from, which is the whole reason this
 * class exists. An update hook runs once, unattended, on every adopter's
 * production site and cannot be re-run to correct a mistake.
 *
 * The fixture reproduces a pre-upgrade site by removing from the imported
 * config exactly what the release added: the `appended` entry on
 * conversation_buffer's outputs.
 *
 * Covers spec-registry: MEM-14
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
class MemoryUpgradePathTest extends KernelTestBase {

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
   * The missing appended entry is written as shipped-hidden.
   *
   * A missing output entry resolves to exposed (`filterOutputSchema()`
   * defaults both flags to TRUE), so without this the port shows on every
   * upgraded site and hides on every fresh one.
   */
  public function testAppendedExposureDriftIsRepaired(): void {
    $this->dropAppendedEntry();

    flowdrop_memory_post_update_hide_appended_output();

    $this->assertSame(
      ['exposed' => TRUE, 'exposed_by_default' => FALSE],
      $this->nodeType()->getOutputs()['appended'],
    );
  }

  /**
   * A stored entry is the site's decision and survives.
   */
  public function testAppendedRepairRespectsAnAuthorOverride(): void {
    $nodeType = $this->nodeType();
    $outputs = $nodeType->getOutputs();
    $outputs['appended'] = ['exposed' => TRUE, 'exposed_by_default' => TRUE];
    $nodeType->setOutputs($outputs);
    $nodeType->save();

    flowdrop_memory_post_update_hide_appended_output();

    $this->assertTrue($this->nodeType()->getOutputs()['appended']['exposed_by_default'],
      'An author who exposed the port by default keeps that choice.');
  }

  /**
   * Re-running the repair changes nothing.
   */
  public function testAppendedRepairIsIdempotent(): void {
    $this->dropAppendedEntry();

    flowdrop_memory_post_update_hide_appended_output();
    $after = $this->nodeType()->getOutputs();

    flowdrop_memory_post_update_hide_appended_output();
    $this->assertSame($after, $this->nodeType()->getOutputs());
  }

  /**
   * The hook is a no-op rather than a fatal when the node type is absent.
   *
   * A site can legitimately have deleted the node type it never used. The
   * hook must not take the update batch down with it.
   */
  public function testRepairSurvivesMissingNodeType(): void {
    $this->nodeType()->delete();

    flowdrop_memory_post_update_hide_appended_output();

    $this->assertNull($this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load('conversation_buffer'));
  }

  /**
   * The companion appended_any port is deliberately left to the hook-free path.
   *
   * It is exposed by default, which is exactly what a missing entry already
   * resolves to — so no hook is needed and none should be added. Pinned
   * because the reasoning is invisible in the code: the absence of a second
   * hook reads as an oversight otherwise.
   */
  public function testAppendedAnyNeedsNoRepairBecauseAbsentReadsExposed(): void {
    $nodeType = $this->nodeType();
    $outputs = $nodeType->getOutputs();
    $this->assertArrayNotHasKey('exposed_by_default', $outputs['appended_any'],
      'Shipped config leaves the flag off, so it resolves the same as an absent entry.');

    unset($outputs['appended_any']);
    $nodeType->setOutputs($outputs);
    $nodeType->save();

    $metadata = $this->container->get('flowdrop_node_type.metadata_resolver')
      ->buildForNodeTypeId('conversation_buffer');
    $this->assertNotNull($metadata);
    $ports = [];
    foreach ($metadata->outputs as $port) {
      $ports[$port->id] = $port;
    }

    $this->assertArrayHasKey('appended_any', $ports,
      'An upgraded site with no stored entry still gets the port.');
    $this->assertTrue($ports['appended_any']->exposedByDefault,
      'And gets it exposed, matching a fresh install — which is why no hook is needed.');
  }

  /**
   * The stored plugin version advances to match the bumped plugin.
   */
  public function testPluginVersionIsAdvanced(): void {
    $nodeType = $this->nodeType();
    $nodeType->setPluginVersion('1.0.0');
    $nodeType->save();

    flowdrop_memory_post_update_bump_conversation_buffer_version();

    $this->assertSame('1.1.0', $this->nodeType()->getPluginVersion(),
      'A site left on the predecessor converges, so the form warning stays quiet.');
  }

  /**
   * A version this release did not ship is the site's own and is left alone.
   */
  public function testPluginVersionBumpOnlyTouchesThePredecessor(): void {
    $nodeType = $this->nodeType();
    $nodeType->setPluginVersion('3.0.0-site');
    $nodeType->save();

    flowdrop_memory_post_update_bump_conversation_buffer_version();

    $this->assertSame('3.0.0-site', $this->nodeType()->getPluginVersion(),
      'A hand-built or differently-generated node type keeps its version.');
  }

  /**
   * Re-running the version bump changes nothing.
   */
  public function testPluginVersionBumpIsIdempotent(): void {
    $nodeType = $this->nodeType();
    $nodeType->setPluginVersion('1.0.0');
    $nodeType->save();

    flowdrop_memory_post_update_bump_conversation_buffer_version();
    $after = $this->nodeType()->toArray();

    flowdrop_memory_post_update_bump_conversation_buffer_version();
    $this->assertSame($after, $this->nodeType()->toArray());
  }

  /**
   * The shipped node type already carries the bumped version.
   *
   * The half the hook cannot cover: a fresh install must not need it, or the
   * two sides disagree the moment the module is installed.
   */
  public function testShippedConfigCarriesTheBumpedVersion(): void {
    $this->assertSame('1.1.0', $this->nodeType()->getPluginVersion());
  }

  /**
   * The shipped config already carries the default.
   *
   * No post_update hook stamps `max_value_bytes` on upgraded sites: a
   * pre-upgrade site with no value for the key already falls back to
   * `MemoryManager::MAX_VALUE_BYTES` at read time
   * (`MemoryManager::getMaxValueBytes()`), so a hook that only wrote that
   * same constant into config would change no observable behaviour — it
   * existed briefly (#3592436) before being removed as a no-op, unreleased
   * and never pushed, before any site ever ran it.
   */
  public function testShippedConfigAlreadyCarriesMaxValueBytes(): void {
    $this->assertSame(
      MemoryManager::MAX_VALUE_BYTES,
      \Drupal::config('flowdrop_memory.settings')->get('max_value_bytes'),
    );
  }

  /**
   * Removes the appended output entry, reproducing a pre-upgrade site.
   */
  private function dropAppendedEntry(): void {
    $nodeType = $this->nodeType();
    $outputs = $nodeType->getOutputs();
    $this->assertArrayHasKey('appended', $outputs,
      'Shipped config must carry the entry for the fixture to remove it.');
    unset($outputs['appended']);
    $nodeType->setOutputs($outputs);
    $nodeType->save();
  }

  /**
   * Loads the installed node type.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   *   The conversation_buffer node type.
   */
  private function nodeType(): FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load('conversation_buffer');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity,
      'The conversation_buffer node type must ship in config/install.');
    return $entity;
  }

}
