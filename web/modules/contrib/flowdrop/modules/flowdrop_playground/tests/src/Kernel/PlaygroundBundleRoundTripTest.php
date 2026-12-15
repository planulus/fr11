<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop\Service\Bundle\BundleVerifier;
use Drupal\flowdrop_workflow\DTO\BundleImportResult;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workflow's Playground chat binding survives a bundle round-trip.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
class PlaygroundBundleRoundTripTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * Export carries the settings, import restores them, and no notice follows.
   *
   * Covers spec-registry: TURN-5 (import notices only when there is no chat).
   */
  public function testChatSettingsRoundTripThroughBundle(): void {
    $chat = [
      'message' => 'message',
      'history' => NULL,
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
      'sub_workflow_replies' => FALSE,
    ];
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $workflow = $storage->create([
      'id' => 'round_trip',
      'label' => 'Round trip',
      'nodes' => [
        ['id' => 'chat_input.1', 'data' => ['metadata' => ['node_type_id' => 'chat_input']]],
        ['id' => 'chat_output.1', 'data' => ['metadata' => ['node_type_id' => 'chat_output']]],
      ],
      'edges' => [],
      'input_ports' => [['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message']],
      'third_party_settings' => ['flowdrop_playground' => ['chat' => $chat]],
    ]);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    $workflow->save();

    $bundle = $this->container->get('flowdrop_workflow.bundle_exporter')->export($workflow);
    $this->assertSame(BundleVerifier::FORMAT, $bundle['format']);
    $workflow->delete();

    $result = $this->container->get('flowdrop_workflow.bundle_importer')->import($bundle, FALSE, TRUE);

    $this->assertSame(BundleImportResult::APPLIED, $result->getStatus());
    $this->assertSame([], $result->getValidation()?->getWarnings(), 'It has a chat: no notice.');
    $storage->resetCache(['round_trip']);
    $restored = $storage->load('round_trip');
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $restored);
    $this->assertSame($chat, $restored->getThirdPartySetting('flowdrop_playground', 'chat'));
  }

}
