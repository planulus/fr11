<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\NonExecutableNodeProcessorInterface;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Covers the shipped caption node type and its upgrade path.
 *
 * The editor (@flowdrop/flowdrop 2.10) shows "Add caption" in its canvas menu
 * only when the node-type list carries an entry whose type is `caption`. So
 * the shipped node type must reach the catalog with that visual type and no
 * ports, must never run, and must reach upgraded sites too.
 *
 * Covers spec-registry: CMP-6 (non-executable processors never run).
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[RunTestsInSeparateProcesses]
class CaptionNodeTypeTest extends KernelTestBase {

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
    'flowdrop_node_processor',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['flowdrop_node_category', 'flowdrop_node_type', 'flowdrop_node_processor']);
    $moduleHandler = $this->container->get('module_handler');
    $moduleHandler->loadInclude('flowdrop_node_processor', 'post_update.php');
    $moduleHandler->loadInclude('flowdrop_node_type', 'post_update.php');
    $moduleHandler->loadInclude('flowdrop_node_processor', 'install');
  }

  /**
   * Loads the caption node type, or NULL when the site has none.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface|null
   *   The entity, or NULL.
   */
  private function caption(): ?FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load('caption');
    return $entity instanceof FlowDropNodeTypeInterface ? $entity : NULL;
  }

  /**
   * The catalog serves the caption as a `caption` type with no data ports.
   */
  public function testCatalogServesCaption(): void {
    $response = NodesController::create($this->container)->getNodes();
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $nodes = $this->assertArrayPathList($this->getJsonArray($response), 'data');

    $captions = array_values(array_filter(
      $nodes,
      static fn (array $node): bool => ($node['node_type_id'] ?? NULL) === 'caption',
    ));
    $this->assertCount(1, $captions, 'The shipped caption node type must be in the catalog.');
    $caption = $captions[0];

    $this->assertSame('caption', $caption['type'] ?? NULL,
      'The editor finds the caption by its type; any other type hides "Add caption".');
    $this->assertSame(['caption'], $caption['supportedTypes'] ?? NULL);
    // No data ports. The resolver adds the reserved trigger pair to every
    // non-start, non-terminal node, note included; the editor's caption
    // component draws no ports, so they never show.
    $this->assertSame(['trigger'], array_column($this->assertArrayPathList($caption, 'inputs'), 'id'));
    $this->assertSame(['trigger'], array_column($this->assertArrayPathList($caption, 'outputs'), 'id'));
  }

  /**
   * The caption processor is non-executable, so it never compiles to a job.
   *
   * WorkflowCompiler and JobGenerationService both exclude a node on exactly
   * this check, with the node type's executor plugin id.
   */
  public function testCaptionIsNonExecutable(): void {
    $executor = $this->caption()?->getExecutorPlugin();
    $this->assertSame('flowdrop_node_processor:caption', $executor);
    $this->assertTrue($this->container->get('flowdrop.node_processor_plugin_manager')
      ->definitionClassImplements($executor, NonExecutableNodeProcessorInterface::class));
  }

  /**
   * An upgraded site gains the caption node type from the shipped config.
   */
  public function testCaptionNodeTypeIsInstalledOnUpgrade(): void {
    $this->caption()?->delete();

    flowdrop_node_processor_post_update_install_caption_node_type();

    $entity = $this->caption();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    $this->assertSame('caption', $entity->getVisualType());
    $this->assertSame('flowdrop_node_processor:caption', $entity->getExecutorPlugin());
  }

  /**
   * A caption node type the site already has is never overwritten.
   */
  public function testExistingCaptionNodeTypeIsLeftAlone(): void {
    $entity = $this->caption();
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    $entity->setLabel('Renamed by the site');
    $entity->save();

    flowdrop_node_processor_post_update_install_caption_node_type();

    $this->assertSame('Renamed by the site', $this->caption()?->label());
  }

  /**
   * Re-running the caption install changes nothing.
   */
  public function testCaptionInstallIsIdempotent(): void {
    $this->caption()?->delete();

    flowdrop_node_processor_post_update_install_caption_node_type();
    $after = $this->caption()?->toArray();
    $this->assertIsArray($after);

    flowdrop_node_processor_post_update_install_caption_node_type();
    $this->assertSame($after, $this->caption()?->toArray());
  }

  /**
   * An upgraded site gains the caption visual type; an existing one is kept.
   */
  public function testCaptionVisualTypeIsAddedOnUpgrade(): void {
    $config = $this->config('flowdrop_node_type.settings');
    $visualTypes = $config->get('visual_types');
    $this->assertIsArray($visualTypes);
    $this->assertArrayHasKey('caption', $visualTypes, 'Fresh installs ship the caption visual type.');

    unset($visualTypes['caption']);
    $config->set('visual_types', $visualTypes)->save();

    flowdrop_node_type_post_update_add_caption_visual_type();
    $this->assertSame('Caption', $this->config('flowdrop_node_type.settings')->get('visual_types.caption.label'));

    $this->config('flowdrop_node_type.settings')->set('visual_types.caption.label', 'Site label')->save();
    flowdrop_node_type_post_update_add_caption_visual_type();
    $this->assertSame('Site label', $this->config('flowdrop_node_type.settings')->get('visual_types.caption.label'));
  }

  /**
   * Installing the module adds a missing caption visual type, unless syncing.
   *
   * The flowdrop_node_type module may predate the caption, so its visual type
   * list can lack the entry when this module is installed afterwards.
   */
  public function testInstallAddsMissingCaptionVisualType(): void {
    $config = $this->config('flowdrop_node_type.settings');
    $visualTypes = $config->get('visual_types');
    $this->assertIsArray($visualTypes);
    unset($visualTypes['caption']);
    $config->set('visual_types', $visualTypes)->save();

    flowdrop_node_processor_install(TRUE);
    $this->assertNull($this->config('flowdrop_node_type.settings')->get('visual_types.caption'),
      'A config sync brings its own settings; the hook must not write.');

    flowdrop_node_processor_install(FALSE);
    $this->assertSame('Caption', $this->config('flowdrop_node_type.settings')->get('visual_types.caption.label'));

    $this->config('flowdrop_node_type.settings')->set('visual_types.caption.label', 'Site label')->save();
    flowdrop_node_processor_install(FALSE);
    $this->assertSame('Site label', $this->config('flowdrop_node_type.settings')->get('visual_types.caption.label'));
  }

}
