<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Settings;

use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Turn\TurnBinding;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * A workflow's chat binding, as its Playground settings store it.
 *
 * Stored on the workflow as `third_party_settings.flowdrop_playground.chat`
 * and saved with it. Inputs are named by interface entry name, replies by
 * node port (a reply need not be on the interface). No `chat` key means the
 * workflow has no chat until somebody sets it up: nothing is guessed from
 * node types.
 *
 * @phpstan-type PlaygroundChat array{message: string|null, history: array{input: string, limit: int}|null, session_id: string|null, message_id: string|null, replies: list<array{node_id: string, port: string}>, sub_workflow_replies: bool}
 *
 * @internal
 */
final class PlaygroundChatSettings {

  /**
   * The third-party provider the settings are stored under.
   */
  public const string MODULE = 'flowdrop_playground';

  /**
   * The third-party key of the chat binding.
   */
  public const string KEY = 'chat';

  /**
   * The workflow's stored chat binding, or NULL when it has none.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return array<string, mixed>|null
   *   The stored settings, normalised (PlaygroundChat), or NULL.
   *
   * @phpstan-return PlaygroundChat|null
   */
  public function get(WorkflowDefinitionInterface $workflow): ?array {
    if (!$workflow instanceof ThirdPartySettingsInterface) {
      return NULL;
    }
    $stored = $workflow->getThirdPartySetting(self::MODULE, self::KEY);
    return is_array($stored) ? self::normalize($stored) : NULL;
  }

  /**
   * Stores a chat binding on the workflow (the caller saves the workflow).
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param array<string, mixed> $chat
   *   The settings.
   *
   * @throws \InvalidArgumentException
   *   When the workflow cannot hold settings, or validate() finds problems
   *   (the message lists them).
   */
  public function set(WorkflowDefinitionInterface $workflow, array $chat): void {
    if (!$workflow instanceof ThirdPartySettingsInterface) {
      throw new \InvalidArgumentException(sprintf('Workflow "%s" cannot store Playground settings.', (string) $workflow->id()));
    }
    $problems = $this->validate($workflow, $chat);
    if ($problems !== []) {
      throw new \InvalidArgumentException(implode(' ', $problems));
    }
    $workflow->setThirdPartySetting(self::MODULE, self::KEY, self::normalize($chat));
  }

  /**
   * Removes the workflow's chat binding (the caller saves the workflow).
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   */
  public function clear(WorkflowDefinitionInterface $workflow): void {
    if ($workflow instanceof ThirdPartySettingsInterface) {
      $workflow->unsetThirdPartySetting(self::MODULE, self::KEY);
    }
  }

  /**
   * What is wrong with a chat binding for a workflow.
   *
   * Checks the shape, that each input names an input entry of the
   * interface (each entry at most once), the history limit, and that each
   * reply names a node of the workflow. Whether a reply's port exists on
   * that node is the validator's to judge (it knows the plugins).
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param array<string, mixed> $chat
   *   The settings.
   *
   * @return list<string>
   *   The problems, one sentence each; [] when the binding is usable.
   */
  public function validate(WorkflowDefinitionInterface $workflow, array $chat): array {
    $problems = [];
    $inputNames = [];
    foreach ($workflow->getInputPorts() as $entry) {
      $inputNames[$entry['name']] = TRUE;
    }

    $history = $chat['history'] ?? NULL;
    if ($history !== NULL && !is_array($history)) {
      $problems[] = '"history" must be a mapping with "input" and "limit".';
      $history = NULL;
    }
    $named = [
      'message' => $chat['message'] ?? NULL,
      'history.input' => is_array($history) ? ($history['input'] ?? NULL) : NULL,
      'session_id' => $chat['session_id'] ?? NULL,
      'message_id' => $chat['message_id'] ?? NULL,
    ];
    $used = [];
    foreach ($named as $key => $name) {
      if ($name === NULL) {
        if ($key === 'history.input' && is_array($history)) {
          $problems[] = '"history.input" must name an interface input.';
        }
        continue;
      }
      if (!is_string($name) || $name === '') {
        $problems[] = sprintf('"%s" must name an interface input.', $key);
        continue;
      }
      if (!isset($inputNames[$name])) {
        $problems[] = sprintf('"%s" names "%s", which is not an input of the workflow interface.', $key, $name);
        continue;
      }
      if (isset($used[$name])) {
        $problems[] = sprintf('Input "%s" is bound twice ("%s" and "%s").', $name, $used[$name], $key);
        continue;
      }
      $used[$name] = $key;
    }

    if (is_array($history) && array_key_exists('limit', $history)) {
      $limit = $history['limit'];
      if (!is_int($limit) || $limit < 1 || $limit > MessageQuery::MAX_LIMIT) {
        $problems[] = sprintf('"history.limit" must be a whole number from 1 to %d.', MessageQuery::MAX_LIMIT);
      }
    }

    $replies = $chat['replies'] ?? [];
    if (!is_array($replies) || !array_is_list($replies)) {
      $problems[] = '"replies" must be a list of {node_id, port}.';
      $replies = [];
    }
    $nodeIds = self::nodeIds($workflow);
    foreach ($replies as $i => $reply) {
      $nodeId = is_array($reply) ? ($reply['node_id'] ?? NULL) : NULL;
      $port = is_array($reply) ? ($reply['port'] ?? NULL) : NULL;
      if (!is_string($nodeId) || $nodeId === '' || !is_string($port) || $port === '') {
        $problems[] = sprintf('Reply %d must name a node and a port.', $i + 1);
        continue;
      }
      if (!isset($nodeIds[$nodeId])) {
        $problems[] = sprintf('Reply %d names node "%s", which is not in the workflow.', $i + 1, $nodeId);
      }
    }

    if (array_key_exists('sub_workflow_replies', $chat) && !is_bool($chat['sub_workflow_replies'])) {
      $problems[] = '"sub_workflow_replies" must be true or false.';
    }
    return $problems;
  }

  /**
   * The binding a workflow's stored settings make, or NULL without any.
   *
   * Inputs become the interface entries they name (with `turn` set, and a
   * history entry's window as `meta.limit`), so a filler receives the same
   * entry shape as from an interface `turn`. A name the interface no longer
   * has binds nothing (the workflow doctor reports it). A reply on a port
   * the interface exposes carries that entry's name and `meta`.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return \Drupal\flowdrop_session\Turn\TurnBinding|null
   *   The binding, `source: settings`; NULL when nothing is stored.
   */
  public function binding(WorkflowDefinitionInterface $workflow): ?TurnBinding {
    $chat = $this->get($workflow);
    if ($chat === NULL) {
      return NULL;
    }

    $entries = [];
    foreach ($workflow->getInputPorts() as $entry) {
      $entries[$entry['name']] ??= $entry;
    }
    $inputs = [];
    $history = $chat['history'] === NULL
      ? [NULL, []]
      : [$chat['history']['input'], [InterfaceTurn::META_LIMIT => $chat['history']['limit']]];
    $bound = [
      InterfaceTurn::Message->value => [$chat['message'], []],
      InterfaceTurn::History->value => $history,
      InterfaceTurn::SessionId->value => [$chat['session_id'], []],
      InterfaceTurn::MessageId->value => [$chat['message_id'], []],
    ];
    foreach ($bound as $turn => [$name, $meta]) {
      $entry = $name === NULL ? NULL : ($entries[$name] ?? NULL);
      if ($entry === NULL || $entry['node_id'] === '' || $entry['port'] === '') {
        continue;
      }
      $input = [
        'name' => $entry['name'],
        'node_id' => $entry['node_id'],
        'port' => $entry['port'],
        'turn' => $turn,
      ];
      if ($meta !== []) {
        $input['meta'] = $meta;
      }
      $inputs[$turn] = $input;
    }

    $outputs = [];
    foreach ($workflow->getOutputPorts() as $entry) {
      $outputs[$entry['node_id'] . "\0" . $entry['port']] ??= $entry;
    }
    $replies = [];
    foreach ($chat['replies'] as $reply) {
      $entry = $outputs[$reply['node_id'] . "\0" . $reply['port']] ?? NULL;
      if ($entry !== NULL) {
        $reply['name'] = $entry['name'];
        if (isset($entry['meta']) && is_array($entry['meta'])) {
          $reply['meta'] = $entry['meta'];
        }
      }
      $replies[] = $reply;
    }

    return new TurnBinding($inputs, $replies, $chat['sub_workflow_replies'], TurnBinding::SOURCE_SETTINGS);
  }

  /**
   * The binding a workflow has without a session.
   *
   * Stored settings win; a workflow without them falls through to the
   * deprecated interface `turn` annotations, else no chat. The same rule the
   * session-aware resolver applies, for callers that have no session (the
   * editor and API payloads).
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return \Drupal\flowdrop_session\Turn\TurnBinding
   *   The binding; `source` says where it came from.
   */
  public function resolved(WorkflowDefinitionInterface $workflow): TurnBinding {
    return $this->binding($workflow) ?? TurnBinding::fromInterfaceTurn($workflow);
  }

  /**
   * The `playground` key of a workflow payload.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return array{chat: array<string, mixed>|null, resolved: array<string, mixed>, source: string}
   *   `chat` is the stored settings (normalised) or NULL; `resolved` is the
   *   binding in effect, in the shape of `chat`; `source` is `settings`,
   *   `interface_turn` or `none`.
   */
  public function payload(WorkflowDefinitionInterface $workflow): array {
    $resolved = $this->resolved($workflow)->toArray();
    $source = $resolved['source'];
    unset($resolved['source']);
    return [
      'chat' => $this->get($workflow),
      'resolved' => $resolved,
      'source' => $source,
    ];
  }

  /**
   * Normalises stored or submitted settings to the full shape.
   *
   * Malformed parts are dropped rather than trusted: validate() is what
   * refuses them on the way in.
   *
   * @param array<mixed> $chat
   *   The settings.
   *
   * @return array<string, mixed>
   *   The settings, every key present.
   *
   * @phpstan-return PlaygroundChat
   */
  public static function normalize(array $chat): array {
    $name = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : NULL;
    $history = $chat['history'] ?? NULL;
    $historyInput = is_array($history) ? $name($history['input'] ?? NULL) : NULL;
    $limit = is_array($history) ? ($history['limit'] ?? NULL) : NULL;
    $replies = [];
    foreach (is_array($chat['replies'] ?? NULL) ? $chat['replies'] : [] as $reply) {
      $nodeId = is_array($reply) ? $name($reply['node_id'] ?? NULL) : NULL;
      $port = is_array($reply) ? $name($reply['port'] ?? NULL) : NULL;
      if ($nodeId !== NULL && $port !== NULL) {
        $replies[] = ['node_id' => $nodeId, 'port' => $port];
      }
    }
    return [
      'message' => $name($chat['message'] ?? NULL),
      'history' => $historyInput === NULL ? NULL : [
        'input' => $historyInput,
        'limit' => is_int($limit) && $limit >= 1
          ? min($limit, MessageQuery::MAX_LIMIT)
          : InterfaceTurn::DEFAULT_HISTORY_LIMIT,
      ],
      'session_id' => $name($chat['session_id'] ?? NULL),
      'message_id' => $name($chat['message_id'] ?? NULL),
      'replies' => $replies,
      'sub_workflow_replies' => ($chat['sub_workflow_replies'] ?? FALSE) === TRUE,
    ];
  }

  /**
   * The workflow's node ids.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return array<string, true>
   *   Node ids as keys.
   */
  private static function nodeIds(WorkflowDefinitionInterface $workflow): array {
    $ids = [];
    foreach ($workflow->getNodes() as $node) {
      if (is_array($node) && isset($node['id']) && is_string($node['id'])) {
        $ids[$node['id']] = TRUE;
      }
    }
    return $ids;
  }

}
