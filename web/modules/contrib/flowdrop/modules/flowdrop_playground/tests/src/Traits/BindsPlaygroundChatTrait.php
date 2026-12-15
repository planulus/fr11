<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Traits;

use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Binds a chat fixture through the workflow's Playground settings.
 *
 * A chat turn no longer guesses its ports from node ids and types: the
 * workflow's Playground settings (or the deprecated interface `turn`) say
 * where the message goes and what prints. This sets the classic
 * `chat_input.1` -> `chat_output.1` fixture up the way the removed guess
 * treated it: message, history, session id and message id into the chat
 * input, the chat output's `message` as the reply.
 */
trait BindsPlaygroundChatTrait {

  /**
   * Stores a chat binding on the workflow and saves it.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param string $inputNode
   *   The chat input node id.
   * @param string $outputNode
   *   The chat output node id; '' for no reply.
   * @param array<string, mixed> $overrides
   *   Settings merged over the defaults (e.g. `sub_workflow_replies`).
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The saved workflow.
   */
  protected function bindPlaygroundChat(WorkflowDefinitionInterface $workflow, string $inputNode = 'chat_input.1', string $outputNode = 'chat_output.1', array $overrides = []): WorkflowDefinitionInterface {
    $inputs = $workflow->getInputPorts();
    foreach ([
      'message' => 'message',
      'history' => 'history',
      'session' => 'sessionId',
      'message_ref' => 'messageId',
    ] as $name => $port) {
      $inputs = array_values(array_filter($inputs, static fn (array $entry): bool => $entry['name'] !== $name));
      $inputs[] = ['name' => $name, 'node_id' => $inputNode, 'port' => $port];
    }
    $workflow->setInputPorts($inputs);
    $chat = [
      'message' => 'message',
      'history' => ['input' => 'history', 'limit' => 10],
      'session_id' => 'session',
      'message_id' => 'message_ref',
      'replies' => $outputNode === '' ? [] : [['node_id' => $outputNode, 'port' => 'message']],
    ];
    (new PlaygroundChatSettings())->set($workflow, $overrides + $chat);
    $workflow->save();
    return $workflow;
  }

  /**
   * Binds the chat when the fixture has a `chat_input.1` node.
   *
   * For a test class that overrides createStateGraphWorkflow() so every chat
   * fixture it builds is bound.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The saved workflow.
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes it was built from.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The workflow, bound when it has a chat input node.
   */
  protected function bindPlaygroundChatIfChat(WorkflowDefinitionInterface $workflow, array $nodes): WorkflowDefinitionInterface {
    $ids = array_column($nodes, 'id');
    if (!in_array('chat_input.1', $ids, TRUE)) {
      return $workflow;
    }
    return $this->bindPlaygroundChat($workflow, 'chat_input.1', in_array('chat_output.1', $ids, TRUE) ? 'chat_output.1' : '');
  }

}
