<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Settings;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * What in a workflow's stored chat settings points at something that is gone.
 *
 * The settings name interface inputs and node ports, and the workflow can
 * change under them: an input is removed, a node deleted, a node's type
 * swapped for one without that port. PlaygroundChatSettings::validate()
 * refuses a bad binding on the way in; this finds the ones that went bad
 * afterwards. A reply's port is judged the way the structural validator
 * judges an exposure entry's (R4): against the output schema of the node's
 * processor plugin. A node whose plugin cannot be resolved is not judged
 * (the validator reports that once, as R1).
 *
 * @phpstan-type ChatProblem array{code: string, locator: string, message: string, context: array<string, string>}
 *
 * @internal
 */
final class PlaygroundChatChecker {

  /**
   * A reply names a node that is no longer in the workflow.
   */
  public const string CODE_REPLY_NODE_MISSING = 'PLAYGROUND_REPLY_NODE_MISSING';

  /**
   * A reply names a port its node no longer has.
   */
  public const string CODE_REPLY_PORT_MISSING = 'PLAYGROUND_REPLY_PORT_MISSING';

  /**
   * A bound input is no longer an input of the workflow interface.
   */
  public const string CODE_INPUT_MISSING = 'PLAYGROUND_INPUT_MISSING';

  /**
   * Constructs the checker.
   *
   * @param \Drupal\flowdrop_playground\Settings\PlaygroundChatSettings $settings
   *   Reads the stored settings.
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver $metadataResolver
   *   Resolves a node's processor plugin.
   * @param \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager $pluginManager
   *   Builds the plugin to read its output schema.
   */
  public function __construct(
    private readonly PlaygroundChatSettings $settings,
    private readonly NodeMetadataResolver $metadataResolver,
    private readonly FlowDropNodeProcessorPluginManager $pluginManager,
  ) {}

  /**
   * The problems in the workflow's stored chat settings.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return list<array{code: string, locator: string, message: string, context: array<string, string>}>
   *   One entry per dangling reference, in settings order; [] when the
   *   workflow has no settings or all of them resolve. `context` names the
   *   reply (`node_id`, `port`) or the input (`key`, `name`).
   *
   * @phpstan-return list<ChatProblem>
   */
  public function problems(WorkflowDefinitionInterface $workflow): array {
    $chat = $this->settings->get($workflow);
    if ($chat === NULL) {
      return [];
    }

    $problems = [];
    $inputNames = [];
    foreach ($workflow->getInputPorts() as $entry) {
      $inputNames[$entry['name']] = TRUE;
    }
    $named = [
      'message' => $chat['message'],
      'history' => $chat['history']['input'] ?? NULL,
      'session_id' => $chat['session_id'],
      'message_id' => $chat['message_id'],
    ];
    foreach ($named as $key => $name) {
      if ($name !== NULL && !isset($inputNames[$name])) {
        $problems[] = [
          'code' => self::CODE_INPUT_MISSING,
          'locator' => 'playground.input.' . $key,
          'message' => sprintf('The Playground settings bind "%s" to the workflow input "%s", which is no longer on the workflow interface, so nothing fills it.', $key, $name),
          'context' => ['key' => $key, 'name' => $name],
        ];
      }
    }

    $nodes = [];
    foreach ($workflow->getNodes() as $node) {
      $id = $node['id'] ?? NULL;
      if (is_string($id) && $id !== '') {
        $nodes[$id] = $node;
      }
    }
    $schemas = [];
    foreach ($chat['replies'] as $reply) {
      $context = ['node_id' => $reply['node_id'], 'port' => $reply['port']];
      $locator = sprintf('playground.reply.%s.%s', $reply['node_id'], $reply['port']);
      $node = $nodes[$reply['node_id']] ?? NULL;
      if ($node === NULL) {
        $problems[] = [
          'code' => self::CODE_REPLY_NODE_MISSING,
          'locator' => $locator,
          'message' => sprintf('The Playground settings print port "%s" of node "%s" as a reply, but that node is no longer in the workflow.', $reply['port'], $reply['node_id']),
          'context' => $context,
        ];
        continue;
      }
      $properties = $schemas[$reply['node_id']] ??= $this->outputPorts($node);
      if ($properties !== NULL && !isset($properties[$reply['port']])) {
        $problems[] = [
          'code' => self::CODE_REPLY_PORT_MISSING,
          'locator' => $locator,
          'message' => sprintf('The Playground settings print port "%s" of node "%s" as a reply, but that node has no such output port.', $reply['port'], $reply['node_id']),
          'context' => $context,
        ];
      }
    }
    return $problems;
  }

  /**
   * The output ports a node's processor plugin declares.
   *
   * @param array<string, mixed> $node
   *   The stored node.
   *
   * @return array<string, true>|null
   *   The port ids as keys; NULL when the node's plugin cannot be resolved.
   */
  private function outputPorts(array $node): ?array {
    $nodeTypeId = NodeAnchor::read($node);
    $pluginId = $nodeTypeId === '' ? NULL : $this->metadataResolver->resolveExecutorPlugin($nodeTypeId);
    if ($pluginId === NULL || $pluginId === '') {
      return NULL;
    }
    try {
      $plugin = $this->pluginManager->createInstance($pluginId);
    }
    catch (PluginException) {
      return NULL;
    }
    if (!$plugin instanceof FlowDropNodeProcessorInterface) {
      return NULL;
    }
    $schema = $plugin->getOutputSchema();
    $properties = is_array($schema['properties'] ?? NULL) ? $schema['properties'] : [];
    return array_fill_keys(array_map('strval', array_keys($properties)), TRUE);
  }

}
