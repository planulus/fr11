<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Covers the "install missing shipped node types" post_update.
 *
 * A shipped node type ships as `config/install` YAML, imported by Drupal on
 * module INSTALL only — an existing site that updates a module in place
 * never gains a node type the newer version added (the same gap
 * `NodeProcessorUpgradePathTest` covers per-hook). This sweep generalises the
 * fix across every installed module's `config/install/` directory in one
 * pass, so a future shipped node type reaches upgraded sites without a
 * bespoke hook per type (webmcp-agent-authoring plan F8: `html_to_markdown`
 * existed in fddo source but not on an upgraded site).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
class InstallMissingShippedNodeTypesUpdateTest extends KernelTestBase {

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
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['flowdrop_node_processor']);
    $this->container->get('module_handler')
      ->loadInclude('flowdrop_node_type', 'php', 'flowdrop_node_type.post_update');
  }

  /**
   * Loads a node type entity, or NULL when the site has none.
   */
  private function nodeType(string $id): ?FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load($id);
    return $entity instanceof FlowDropNodeTypeInterface ? $entity : NULL;
  }

  /**
   * Deletes a node type, reproducing a site that upgraded past it.
   */
  private function deleteNodeType(string $id): void {
    $entity = $this->nodeType($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity,
      sprintf('The %s node type must ship in config/install for the fixture to remove it.', $id));
    $entity->delete();
  }

  /**
   * Both deleted node types are recreated from their shipped config.
   */
  public function testMissingShippedNodeTypesAreInstalled(): void {
    $this->deleteNodeType('html_to_markdown');
    $this->deleteNodeType('text_replace');
    $this->assertNull($this->nodeType('html_to_markdown'));
    $this->assertNull($this->nodeType('text_replace'));

    $summary = flowdrop_node_type_post_update_install_missing_shipped_node_types();

    $htmlToMarkdown = $this->nodeType('html_to_markdown');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $htmlToMarkdown);
    $this->assertSame('HTML to Markdown', $htmlToMarkdown->label());

    $textReplace = $this->nodeType('text_replace');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $textReplace);
    $this->assertNotSame('', (string) $textReplace->label());

    $this->assertStringContainsString('html_to_markdown', $summary);
    $this->assertStringContainsString('text_replace', $summary);
  }

  /**
   * A second call is idempotent: nothing missing, nothing changed.
   */
  public function testSecondCallIsIdempotent(): void {
    $this->deleteNodeType('html_to_markdown');
    flowdrop_node_type_post_update_install_missing_shipped_node_types();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $this->nodeType('html_to_markdown'));

    $summary = flowdrop_node_type_post_update_install_missing_shipped_node_types();
    $this->assertSame('Every shipped node type is already present.', $summary);
  }

  /**
   * A site that never removed anything reports "already present" too.
   */
  public function testNothingMissingReportsAlreadyPresent(): void {
    $summary = flowdrop_node_type_post_update_install_missing_shipped_node_types();
    $this->assertSame('Every shipped node type is already present.', $summary);
  }

}
