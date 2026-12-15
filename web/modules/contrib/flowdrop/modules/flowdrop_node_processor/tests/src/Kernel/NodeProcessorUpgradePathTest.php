<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Covers the flowdrop_node_processor upgrade path for this release's config.
 *
 * Both hooks close the same class of gap: `config/install` runs on module
 * INSTALL only, so config-affecting changes shipped in an update reach fresh
 * installs and skip every existing site. That drift is invisible until an
 * author compares two canvases, which is why update_10004/10005 exist and why
 * these get a test rather than the benefit of the doubt — this repo has already
 * shipped an update hook whose guard always short-circuited.
 *
 * The fixtures reproduce a pre-upgrade site by removing from the imported
 * config exactly what the release added: the two new node type entities, and
 * the `tool_artifacts` entry on tool_invoke's outputs.
 *
 * Covers spec-registry: EXPO-18 (new-port exposure reaches existing sites).
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
class NodeProcessorUpgradePathTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['flowdrop_node_processor']);
    $this->container->get('module_handler')->loadInclude('flowdrop_node_processor', 'post_update.php');
  }

  /**
   * Loads a node type entity, or NULL when the site has none.
   *
   * @param string $id
   *   The node type id.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface|null
   *   The entity, or NULL.
   */
  private function nodeType(string $id): ?FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load($id);
    return $entity instanceof FlowDropNodeTypeInterface ? $entity : NULL;
  }

  /**
   * Deletes a node type, reproducing a site that upgraded into it.
   *
   * @param string $id
   *   The node type id.
   */
  private function deleteNodeType(string $id): void {
    $entity = $this->nodeType($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity,
      sprintf('The %s node type must ship in config/install for the fixture to remove it.', $id));
    $entity->delete();
  }

  /**
   * The two new node types are created from the shipped config.
   */
  public function testMissingNodeTypesAreInstalled(): void {
    $this->deleteNodeType('message_assemble');
    $this->deleteNodeType('conversation_normalize');

    flowdrop_node_processor_post_update_install_message_node_types();

    $assemble = $this->nodeType('message_assemble');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $assemble);
    $this->assertSame('flowdrop_node_processor:message_assemble', $assemble->getExecutorPlugin());
    $this->assertSame(['messages' => ['exposed' => TRUE]], $assemble->getOutputs());

    $normalize = $this->nodeType('conversation_normalize');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $normalize);
    $this->assertSame('flowdrop_node_processor:conversation_normalize', $normalize->getExecutorPlugin());
    $this->assertArrayHasKey('messages', $normalize->getParameters(),
      'The connectable messages input must arrive with the entity.');
    $this->assertFalse($normalize->getOutputs()['dropped']['exposed_by_default'],
      'The shipped hidden-by-default flag must survive the install.');
  }

  /**
   * A node type the site already has is never overwritten.
   */
  public function testExistingNodeTypeIsLeftAlone(): void {
    $assemble = $this->nodeType('message_assemble');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $assemble);
    $assemble->setLabel('Renamed by the site');
    $assemble->save();

    flowdrop_node_processor_post_update_install_message_node_types();

    $this->assertSame('Renamed by the site', $this->nodeType('message_assemble')?->label());
  }

  /**
   * Re-running the install pass changes nothing.
   */
  public function testNodeTypeInstallIsIdempotent(): void {
    $this->deleteNodeType('message_assemble');

    flowdrop_node_processor_post_update_install_message_node_types();
    $after = $this->nodeType('message_assemble')?->toArray();
    $this->assertIsArray($after);

    flowdrop_node_processor_post_update_install_message_node_types();
    $this->assertSame($after, $this->nodeType('message_assemble')?->toArray());
  }

  /**
   * Removes the tool_artifacts output entry, reproducing a pre-upgrade site.
   */
  private function dropToolArtifactsEntry(): void {
    $toolInvoke = $this->nodeType('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $toolInvoke);
    $outputs = $toolInvoke->getOutputs();
    $this->assertArrayHasKey('tool_artifacts', $outputs,
      'Shipped config must carry the entry for the fixture to remove it.');
    unset($outputs['tool_artifacts']);
    $toolInvoke->setOutputs($outputs);
    $toolInvoke->save();
  }

  /**
   * The missing tool_artifacts entry is written as shipped-hidden.
   *
   * A missing output entry resolves to exposed (filterOutputSchema defaults
   * both flags to TRUE), so without this the port shows on every upgraded site
   * and hides on every fresh one.
   */
  public function testToolArtifactsExposureDriftIsRepaired(): void {
    $this->dropToolArtifactsEntry();

    flowdrop_node_processor_post_update_hide_tool_artifacts_output();

    $this->assertSame(
      ['exposed' => TRUE, 'exposed_by_default' => FALSE],
      $this->nodeType('tool_invoke')?->getOutputs()['tool_artifacts'],
    );
  }

  /**
   * A stored entry is the site's decision and survives, twice over.
   */
  public function testToolArtifactsRepairRespectsAnAuthorOverride(): void {
    $toolInvoke = $this->nodeType('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $toolInvoke);
    $outputs = $toolInvoke->getOutputs();
    $outputs['tool_artifacts'] = ['exposed' => TRUE, 'exposed_by_default' => TRUE];
    $toolInvoke->setOutputs($outputs);
    $toolInvoke->save();

    flowdrop_node_processor_post_update_hide_tool_artifacts_output();

    $this->assertTrue($this->nodeType('tool_invoke')?->getOutputs()['tool_artifacts']['exposed_by_default'],
      'An author who exposed the port by default keeps that choice.');
  }

  /**
   * Re-running the exposure repair changes nothing.
   */
  public function testToolArtifactsRepairIsIdempotent(): void {
    $this->dropToolArtifactsEntry();

    flowdrop_node_processor_post_update_hide_tool_artifacts_output();
    $after = $this->nodeType('tool_invoke')?->getOutputs();
    $this->assertIsArray($after);

    flowdrop_node_processor_post_update_hide_tool_artifacts_output();
    $this->assertSame($after, $this->nodeType('tool_invoke')?->getOutputs());
  }

  /**
   * Removes the executed output entry, reproducing a pre-upgrade site.
   */
  private function dropExecutedEntry(): void {
    $toolInvoke = $this->nodeType('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $toolInvoke);
    $outputs = $toolInvoke->getOutputs();
    $this->assertArrayHasKey('executed', $outputs,
      'Shipped config must carry the entry for the fixture to remove it.');
    unset($outputs['executed']);
    $toolInvoke->setOutputs($outputs);
    $toolInvoke->save();
  }

  /**
   * The missing executed entry is written as shipped-hidden.
   *
   * Same drift as tool_artifacts above, one release later: the id list is
   * diagnostic and ships hidden, so without the hook it shows on every
   * upgraded site and hides on every fresh one.
   */
  public function testExecutedExposureDriftIsRepaired(): void {
    $this->dropExecutedEntry();

    flowdrop_node_processor_post_update_hide_executed_output();

    $this->assertSame(
      ['exposed' => TRUE, 'exposed_by_default' => FALSE],
      $this->nodeType('tool_invoke')?->getOutputs()['executed'],
    );
  }

  /**
   * A stored entry is the site's decision and survives.
   */
  public function testExecutedRepairRespectsAnAuthorOverride(): void {
    $toolInvoke = $this->nodeType('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $toolInvoke);
    $outputs = $toolInvoke->getOutputs();
    $outputs['executed'] = ['exposed' => TRUE, 'exposed_by_default' => TRUE];
    $toolInvoke->setOutputs($outputs);
    $toolInvoke->save();

    flowdrop_node_processor_post_update_hide_executed_output();

    $this->assertTrue($this->nodeType('tool_invoke')?->getOutputs()['executed']['exposed_by_default'],
      'An author who exposed the port by default keeps that choice.');
  }

  /**
   * Re-running the executed repair changes nothing.
   */
  public function testExecutedRepairIsIdempotent(): void {
    $this->dropExecutedEntry();

    flowdrop_node_processor_post_update_hide_executed_output();
    $after = $this->nodeType('tool_invoke')?->getOutputs();
    $this->assertIsArray($after);

    flowdrop_node_processor_post_update_hide_executed_output();
    $this->assertSame($after, $this->nodeType('tool_invoke')?->getOutputs());
  }

  /**
   * The stored plugin version advances to match the bumped plugin.
   */
  public function testPluginVersionIsAdvanced(): void {
    $toolInvoke = $this->nodeType('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $toolInvoke);
    $toolInvoke->setPluginVersion('1.0.0');
    $toolInvoke->save();

    flowdrop_node_processor_post_update_bump_tool_invoke_version();

    $this->assertSame('1.1.0', $this->nodeType('tool_invoke')?->getPluginVersion(),
      'A site left on the predecessor converges, so the form warning stays quiet.');
  }

  /**
   * A version this release did not ship is the site's own and is left alone.
   */
  public function testPluginVersionBumpOnlyTouchesThePredecessor(): void {
    $toolInvoke = $this->nodeType('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $toolInvoke);
    $toolInvoke->setPluginVersion('3.0.0-site');
    $toolInvoke->save();

    flowdrop_node_processor_post_update_bump_tool_invoke_version();

    $this->assertSame('3.0.0-site', $this->nodeType('tool_invoke')?->getPluginVersion(),
      'A hand-built or differently-generated node type keeps its version.');
  }

  /**
   * Re-running the version bump changes nothing.
   */
  public function testPluginVersionBumpIsIdempotent(): void {
    $toolInvoke = $this->nodeType('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $toolInvoke);
    $toolInvoke->setPluginVersion('1.0.0');
    $toolInvoke->save();

    flowdrop_node_processor_post_update_bump_tool_invoke_version();
    $after = $this->nodeType('tool_invoke')?->toArray();
    $this->assertIsArray($after);

    flowdrop_node_processor_post_update_bump_tool_invoke_version();
    $this->assertSame($after, $this->nodeType('tool_invoke')?->toArray());
  }

  /**
   * The shipped node type already carries the bumped version.
   *
   * The half the hook cannot cover: a fresh install must not need it, or the
   * two sides disagree the moment the module is installed.
   */
  public function testShippedConfigCarriesTheBumpedVersion(): void {
    $this->assertSame('1.1.0', $this->nodeType('tool_invoke')?->getPluginVersion());
  }

  /**
   * The companion executed_any port is deliberately left to the hook-free path.
   *
   * It is exposed by default, which is exactly what a missing entry already
   * resolves to — so no hook is needed and none should be added. Pinned
   * because the reasoning is invisible in the code: the absence of a second
   * hook reads as an oversight otherwise.
   */
  public function testExecutedAnyNeedsNoRepairBecauseAbsentReadsExposed(): void {
    $toolInvoke = $this->nodeType('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $toolInvoke);
    $outputs = $toolInvoke->getOutputs();
    $this->assertArrayNotHasKey('exposed_by_default', $outputs['executed_any'],
      'Shipped config leaves the flag off, so it resolves the same as an absent entry.');

    unset($outputs['executed_any']);
    $toolInvoke->setOutputs($outputs);
    $toolInvoke->save();

    $metadata = $this->container->get('flowdrop_node_type.metadata_resolver')
      ->buildForNodeTypeId('tool_invoke');
    $this->assertNotNull($metadata);
    $ports = [];
    foreach ($metadata->outputs as $port) {
      $ports[$port->id] = $port;
    }

    $this->assertArrayHasKey('executed_any', $ports,
      'An upgraded site with no stored entry still gets the port.');
    $this->assertTrue($ports['executed_any']->exposedByDefault,
      'And gets it exposed, matching a fresh install — which is why no hook is needed.');
  }

  /**
   * Restores the idea node type's pre-realignment shape.
   *
   * The shipped config used to name two parameters and two outputs
   * `title`/`description`, where the plugin says `instanceTitle`/
   * `instanceDescription` and emits no `title`/`description` output at all.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   *   The node type, saved in its pre-upgrade shape.
   */
  private function restoreDriftedIdeaNodeType(): FlowDropNodeTypeInterface {
    $idea = $this->nodeType('idea');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $idea);

    $parameters = $idea->getParameters();
    $this->assertArrayHasKey('instanceTitle', $parameters,
      'Shipped config must carry the realigned names for the fixture to undo them.');
    $parameters['title'] = $parameters['instanceTitle'];
    $parameters['description'] = $parameters['instanceDescription'];
    unset($parameters['instanceTitle'], $parameters['instanceDescription']);
    ksort($parameters);
    $idea->setParameters($parameters);

    $outputs = $idea->getOutputs();
    $outputs['title'] = ['exposed' => FALSE];
    $outputs['description'] = ['exposed' => FALSE];
    $idea->setOutputs($outputs);

    $idea->setPluginVersion('1.0.0');
    $idea->save();

    return $idea;
  }

  /**
   * The drifted idea parameter and output names are realigned.
   *
   * The output half is inert either way (filterOutputSchema iterates the
   * PLUGIN's properties, so a stored key naming none is never read). The
   * parameter half is not: with no `instanceTitle` entry the pair resolves to
   * configurable=FALSE, dropping the plugin's idea-specific labels and
   * defaults in favour of the generic injected Title/Description fields.
   */
  public function testIdeaNameDriftIsRealigned(): void {
    $this->restoreDriftedIdeaNodeType();

    flowdrop_node_processor_post_update_realign_idea_node_type();

    $parameters = $this->nodeType('idea')?->getParameters() ?? [];
    $this->assertArrayHasKey('instanceTitle', $parameters);
    $this->assertArrayHasKey('instanceDescription', $parameters);
    $this->assertArrayNotHasKey('title', $parameters);
    $this->assertArrayNotHasKey('description', $parameters);
    $this->assertTrue($parameters['instanceTitle']['configurable'],
      'The renamed entry keeps the flags the stale key held.');

    $outputs = $this->nodeType('idea')?->getOutputs() ?? [];
    $this->assertArrayNotHasKey('title', $outputs);
    $this->assertArrayNotHasKey('description', $outputs);
    $this->assertSame(
      ['color', 'enableBottomPort', 'enableLeftPort', 'enableRightPort', 'enableTopPort', 'icon', 'message'],
      array_keys($outputs),
      'What remains is exactly the non-reserved keys Idea::process() emits.',
    );
  }

  /**
   * An author's edit to the stale key travels to the name that replaces it.
   *
   * The rename is not a reset: the node type form only ever showed this pair
   * under the stale name, so an edited default is an edit to THIS parameter.
   */
  public function testIdeaRealignmentCarriesAnAuthorEditAcross(): void {
    $idea = $this->restoreDriftedIdeaNodeType();
    $parameters = $idea->getParameters();
    $parameters['title']['default'] = 'Site default idea';
    $idea->setParameters($parameters);
    $idea->save();

    flowdrop_node_processor_post_update_realign_idea_node_type();

    $this->assertSame(
      'Site default idea',
      $this->nodeType('idea')?->getParameters()['instanceTitle']['default'],
    );
  }

  /**
   * The stored plugin version advances with the realignment.
   */
  public function testIdeaRealignmentAdvancesThePluginVersion(): void {
    $this->restoreDriftedIdeaNodeType();

    flowdrop_node_processor_post_update_realign_idea_node_type();

    $this->assertSame('1.1.0', $this->nodeType('idea')?->getPluginVersion());
  }

  /**
   * A version this release did not ship is the site's own and is left alone.
   */
  public function testIdeaRealignmentOnlyTouchesThePredecessorVersion(): void {
    $idea = $this->restoreDriftedIdeaNodeType();
    $idea->setPluginVersion('3.0.0-site');
    $idea->save();

    flowdrop_node_processor_post_update_realign_idea_node_type();

    $this->assertSame('3.0.0-site', $this->nodeType('idea')?->getPluginVersion());
  }

  /**
   * Re-running the realignment changes nothing.
   */
  public function testIdeaRealignmentIsIdempotent(): void {
    $this->restoreDriftedIdeaNodeType();

    flowdrop_node_processor_post_update_realign_idea_node_type();
    $after = $this->nodeType('idea')?->toArray();
    $this->assertIsArray($after);

    flowdrop_node_processor_post_update_realign_idea_node_type();
    $this->assertSame($after, $this->nodeType('idea')?->toArray());
  }

  /**
   * A fresh install already matches, so the hook is a no-op on it.
   *
   * The half the hook cannot cover: shipped config and hook must agree, or
   * the two sides diverge the moment the module is installed.
   */
  public function testShippedIdeaConfigNeedsNoRealignment(): void {
    $idea = $this->nodeType('idea');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $idea);
    $this->assertSame('1.1.0', $idea->getPluginVersion());
    $before = $idea->toArray();

    flowdrop_node_processor_post_update_realign_idea_node_type();

    $this->assertSame($before, $this->nodeType('idea')?->toArray());
  }

  /**
   * The message_from_text node type is created from the shipped config.
   *
   * Without it an upgraded site has the processor plugin and no entity to drive
   * it: the editor catalog never offers the node, and a workflow anchored to
   * the id fails R9.
   */
  public function testMessageFromTextNodeTypeIsInstalled(): void {
    $this->deleteNodeType('message_from_text');

    flowdrop_node_processor_post_update_install_message_from_text_node_type();

    $entity = $this->nodeType('message_from_text');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    $this->assertSame('flowdrop_node_processor:message_from_text', $entity->getExecutorPlugin());
    $this->assertArrayHasKey('text', $entity->getParameters(),
      'The connectable text input must arrive with the entity.');
    $this->assertFalse($entity->getOutputs()['message']['exposed_by_default'],
      'The shipped hidden-by-default flag on the single-object port must survive the install.');
  }

  /**
   * A message_from_text node type the site already has is never overwritten.
   */
  public function testExistingMessageFromTextNodeTypeIsLeftAlone(): void {
    $entity = $this->nodeType('message_from_text');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    $entity->setLabel('Renamed by the site');
    $entity->save();

    flowdrop_node_processor_post_update_install_message_from_text_node_type();

    $this->assertSame('Renamed by the site', $this->nodeType('message_from_text')?->label());
  }

  /**
   * Re-running the message_from_text install changes nothing.
   */
  public function testMessageFromTextInstallIsIdempotent(): void {
    $this->deleteNodeType('message_from_text');

    flowdrop_node_processor_post_update_install_message_from_text_node_type();
    $after = $this->nodeType('message_from_text')?->toArray();
    $this->assertIsArray($after);

    flowdrop_node_processor_post_update_install_message_from_text_node_type();
    $this->assertSame($after, $this->nodeType('message_from_text')?->toArray());
  }

  /**
   * The text_replace node type is created from the shipped config.
   *
   * Without it an upgraded site has the processor plugin and no entity to drive
   * it: the editor catalog never offers the node, and a workflow anchored to
   * the id fails R9.
   */
  public function testTextReplaceNodeTypeIsInstalled(): void {
    $this->deleteNodeType('text_replace');

    flowdrop_node_processor_post_update_install_text_replace_node_type();

    $entity = $this->nodeType('text_replace');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    $this->assertSame('flowdrop_node_processor:text_replace', $entity->getExecutorPlugin());
    $this->assertArrayHasKey('search', $entity->getParameters(),
      'The connectable search input must arrive with the entity.');
    $this->assertFalse($entity->getOutputs()['replaced']['exposed_by_default'],
      'The shipped hidden-by-default flag on the diagnostic count must survive the install.');
    $this->assertTrue($entity->getOutputs()['replaced_any']['exposed'],
      'The gate half of the pair must arrive exposed.');
  }

  /**
   * A text_replace node type the site already has is never overwritten.
   */
  public function testExistingTextReplaceNodeTypeIsLeftAlone(): void {
    $entity = $this->nodeType('text_replace');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    $entity->setLabel('Renamed by the site');
    $entity->save();

    flowdrop_node_processor_post_update_install_text_replace_node_type();

    $this->assertSame('Renamed by the site', $this->nodeType('text_replace')?->label());
  }

  /**
   * Re-running the text_replace install changes nothing.
   */
  public function testTextReplaceInstallIsIdempotent(): void {
    $this->deleteNodeType('text_replace');

    flowdrop_node_processor_post_update_install_text_replace_node_type();
    $after = $this->nodeType('text_replace')?->toArray();
    $this->assertIsArray($after);

    flowdrop_node_processor_post_update_install_text_replace_node_type();
    $this->assertSame($after, $this->nodeType('text_replace')?->toArray());
  }

}
