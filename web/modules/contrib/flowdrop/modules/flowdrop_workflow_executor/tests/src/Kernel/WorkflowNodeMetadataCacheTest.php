<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that sub-workflow node metadata is rebuilt when its target changes.
 *
 * The node type API responses are cached under the cache metadata the
 * resolver collects. A sub-workflow node's ports and edit link target name
 * come from the target workflow, so that workflow must be among the
 * response's dependencies, or a rename leaves the cached targetName stale.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
final class WorkflowNodeMetadataCacheTest extends WorkflowExecutionTestBase {

  private const PLUGIN_ID = 'flowdrop_workflow_executor:flowdrop_workflow:cache_child';

  /**
   * Creates the target workflow and a node type that runs it.
   */
  private function createChildAndNodeType(): WorkflowDefinitionInterface {
    $child = $this->createStateGraphWorkflow('cache_child', [
      $this->node('text_input.1', 'text_input', [], ['name' => 'Text Input']),
    ], []);
    $child->setLabel('Child A');
    $child->save();

    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'workflow_cache_child',
        'label' => 'Run cache_child',
        'category' => 'tools',
        'enabled' => TRUE,
        'executor_plugin' => self::PLUGIN_ID,
      ])->save();

    return $child;
  }

  /**
   * Builds the node type's metadata the way the API controllers do.
   *
   * @return array{0: array<string, mixed>, 1: \Drupal\Core\Cache\CacheableMetadata}
   *   The metadata array and the collected cache metadata.
   */
  private function build(): array {
    $type = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load('workflow_cache_child');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $type);
    $resolver = $this->container->get('flowdrop_node_type.metadata_resolver');
    $this->assertInstanceOf(NodeMetadataResolver::class, $resolver);

    $cacheMetadata = new CacheableMetadata();
    $metadata = $resolver->buildForNodeType($type, $cacheMetadata);
    $this->assertNotNull($metadata);
    return [$metadata->toArray(), $cacheMetadata];
  }

  /**
   * Reads the edit link's target name from a metadata array.
   *
   * @param array<string, mixed> $metadata
   *   The node metadata.
   */
  private function targetName(array $metadata): mixed {
    $configEdit = $metadata['configEdit'] ?? NULL;
    $this->assertIsArray($configEdit);
    $link = $configEdit['externalEditLink'] ?? NULL;
    $this->assertIsArray($link);
    return $link['targetName'] ?? NULL;
  }

  /**
   * A response cached under the collected tags is dropped by a rename.
   */
  public function testRenamingTheTargetRebuildsTheCachedMetadata(): void {
    $child = $this->createChildAndNodeType();

    [$metadata, $cacheMetadata] = $this->build();
    $this->assertSame('Child A', $this->targetName($metadata));
    foreach ($child->getCacheTags() as $tag) {
      $this->assertContains($tag, $cacheMetadata->getCacheTags());
    }

    // Stand in for the page and dynamic page cache: store the response under
    // its tags, then rename the target.
    $cache = $this->container->get('cache.default');
    $cache->set('flowdrop_test:node_metadata', $metadata, tags: $cacheMetadata->getCacheTags());
    $this->assertNotFalse($cache->get('flowdrop_test:node_metadata'));

    $child->setLabel('Child B');
    $child->save();

    $this->assertFalse($cache->get('flowdrop_test:node_metadata'), 'Renaming the target workflow must invalidate the cached node metadata.');
    [$rebuilt] = $this->build();
    $this->assertSame('Child B', $this->targetName($rebuilt));
  }

  /**
   * A processor whose target is gone depends on the workflow list instead.
   */
  public function testMissingTargetDependsOnTheWorkflowList(): void {
    $child = $this->createChildAndNodeType();
    $processor = $this->container->get('flowdrop.node_processor_plugin_manager')
      ->createInstance(self::PLUGIN_ID);
    $this->assertInstanceOf(CacheableDependencyInterface::class, $processor);

    $child->delete();

    $this->assertSame(['config:flowdrop_workflow_list'], $processor->getCacheTags());
  }

}
