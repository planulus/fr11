<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Traits;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Declares the deprecated interface `turn` annotations on a chat fixture.
 *
 * A chat turn no longer guesses its ports from node ids and types: a
 * workflow is bound by its Playground settings or, for modules that do not
 * enable flowdrop_playground, by `turn` on its interface entries. This
 * binds the classic `chat_input.1` -> `chat_output.1` fixture the way the
 * removed guess did: message, history, session id and message id into the
 * chat input, and the chat output's `message` as the reply. Entries already
 * on the workflow are kept; one on the same node port is replaced.
 */
trait DeclaresChatTurnPortsTrait {

  /**
   * Declares the chat turn ports on a workflow and saves it.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param string $inputNode
   *   The chat input node id.
   * @param string $outputNode
   *   The chat output node id; '' for no reply.
   * @param bool $withIds
   *   Whether the session and message ids are bound too.
   * @param string $replyName
   *   The interface name of the reply output.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The saved workflow.
   */
  protected function declareChatTurn(WorkflowDefinitionInterface $workflow, string $inputNode = 'chat_input.1', string $outputNode = 'chat_output.1', bool $withIds = TRUE, string $replyName = 'reply'): WorkflowDefinitionInterface {
    $wanted = [
      ['name' => 'message', 'node_id' => $inputNode, 'port' => 'message', 'turn' => 'message'],
      ['name' => 'history', 'node_id' => $inputNode, 'port' => 'history', 'turn' => 'history'],
    ];
    if ($withIds) {
      $wanted[] = ['name' => 'session', 'node_id' => $inputNode, 'port' => 'sessionId', 'turn' => 'session_id'];
      $wanted[] = ['name' => 'message_ref', 'node_id' => $inputNode, 'port' => 'messageId', 'turn' => 'message_id'];
    }
    /** @var array<int, array{name: string, node_id: string, port: string, turn?: string}> $inputs */
    $inputs = $this->mergePorts($workflow->getInputPorts(), $wanted);
    $workflow->setInputPorts($inputs);
    if ($outputNode !== '') {
      /** @var array<int, array{name: string, node_id: string, port: string, turn?: string}> $outputs */
      $outputs = $this->mergePorts($workflow->getOutputPorts(), [
        ['name' => $replyName, 'node_id' => $outputNode, 'port' => 'message', 'turn' => 'reply'],
      ]);
      $workflow->setOutputPorts($outputs);
    }
    $workflow->save();
    return $workflow;
  }

  /**
   * Declares the chat turn ports when the fixture has a `chat_input.1` node.
   *
   * For a test class that overrides createStateGraphWorkflow() so every chat
   * fixture it builds is bound, without touching each call site.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The saved workflow.
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes it was built from.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The workflow, bound when it has a chat input node.
   */
  protected function declareChatTurnIfChat(WorkflowDefinitionInterface $workflow, array $nodes): WorkflowDefinitionInterface {
    $ids = array_column($nodes, 'id');
    if (!in_array('chat_input.1', $ids, TRUE)) {
      return $workflow;
    }
    return $this->declareChatTurn($workflow, 'chat_input.1', in_array('chat_output.1', $ids, TRUE) ? 'chat_output.1' : '');
  }

  /**
   * Merges wanted interface entries into existing ones.
   *
   * @param array<int, array<string, mixed>> $existing
   *   The entries the workflow has.
   * @param list<array<string, mixed>> $wanted
   *   The entries to add; one on an existing node port replaces it.
   *
   * @return list<array<string, mixed>>
   *   The merged entries.
   */
  private function mergePorts(array $existing, array $wanted): array {
    $kept = [];
    foreach ($existing as $entry) {
      foreach ($wanted as $new) {
        if ($entry['node_id'] === $new['node_id'] && $entry['port'] === $new['port']) {
          continue 2;
        }
      }
      $kept[] = $entry;
    }
    return array_merge($kept, $wanted);
  }

}
