<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Kernel;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the post update adds the usage output to existing node types.
 */
#[Group('flowdrop_ai_provider')]
#[RunTestsInSeparateProcesses]
final class UsageOutputUpdateTest extends FlowDropAiProviderKernelTestBase {

  /**
   * The node types that get the usage output.
   */
  private const NODE_TYPES = [
    'flowdrop_ai_provider_chat',
    'flowdrop_ai_provider_simple_chat',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_ai_provider']);
    $this->container->get('module_handler')->loadInclude('flowdrop_ai_provider', 'php', 'flowdrop_ai_provider.post_update');
  }

  /**
   * Tests that the shipped node types expose the usage output.
   *
   * The FlowDrop runtime drops the value of an output its node type sets as
   * not exposed, so the shipped config must not do that for usage.
   */
  public function testShippedConfigExposesUsage(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type');
    foreach (self::NODE_TYPES as $id) {
      $node_type = $storage->load($id);
      $this->assertInstanceOf(ConfigEntityInterface::class, $node_type);
      $this->assertSame(['exposed' => TRUE], $node_type->get('outputs')['usage']);
    }
  }

  /**
   * Tests that the post update adds usage and changes nothing else.
   */
  public function testPostUpdateAddsOnlyUsage(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type');

    // Simulate a site installed before the usage output existed, with
    // per-site changes the post update must keep: a flag on another output,
    // an output the shipped config does not have, and a change on a node
    // type the post update does not own.
    foreach (self::NODE_TYPES as $id) {
      $node_type = $storage->load($id);
      $this->assertInstanceOf(ConfigEntityInterface::class, $node_type);
      $outputs = $node_type->get('outputs');
      unset($outputs['usage']);
      $outputs['tokens_used']['exposed'] = TRUE;
      $outputs['site_output'] = ['exposed' => FALSE];
      $node_type->set('outputs', $outputs)->save();
    }
    $summarize = $storage->load('flowdrop_ai_provider_summarize');
    $this->assertInstanceOf(ConfigEntityInterface::class, $summarize);
    $summarize_outputs = $summarize->get('outputs');
    $summarize_outputs['site_output'] = ['exposed' => FALSE];
    $summarize->set('outputs', $summarize_outputs)->save();

    // Compare with what was stored, since saving can reorder the keys.
    $storage->resetCache();
    $expected = [];
    foreach (self::NODE_TYPES as $id) {
      $expected[$id] = $this->loadOutputs($id);
    }
    $summarize_outputs = $this->loadOutputs('flowdrop_ai_provider_summarize');

    $this->assertSame(
      'Added the usage output to: flowdrop_ai_provider_chat, flowdrop_ai_provider_simple_chat.',
      flowdrop_ai_provider_post_update_add_usage_output(),
    );

    $storage->resetCache();
    foreach (self::NODE_TYPES as $id) {
      $node_type = $storage->load($id);
      $this->assertInstanceOf(ConfigEntityInterface::class, $node_type);
      $outputs = $node_type->get('outputs');
      $this->assertSame(['exposed' => TRUE], $outputs['usage']);
      unset($outputs['usage']);
      $this->assertSame($expected[$id], $outputs);
    }
    $this->assertSame($summarize_outputs, $this->loadOutputs('flowdrop_ai_provider_summarize'));

    // A second run changes nothing.
    $this->assertSame('No changes needed.', flowdrop_ai_provider_post_update_add_usage_output());
  }

  /**
   * Loads the stored outputs of a node type.
   *
   * @param string $id
   *   The node type ID.
   *
   * @return array
   *   The outputs, keyed by output name.
   */
  private function loadOutputs(string $id): array {
    $node_type = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load($id);
    $this->assertInstanceOf(ConfigEntityInterface::class, $node_type);
    return $node_type->get('outputs');
  }

}
