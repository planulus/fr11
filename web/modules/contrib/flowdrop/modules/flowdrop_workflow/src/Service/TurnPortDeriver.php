<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\AddExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetExposureTurn;
use Drupal\flowdrop_workflow\DTO\TurnPortDerivation;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Derives a workflow's chat turn ports from its chat node TYPES.
 *
 * Since 2.7.0 the chat binding lives in the workflow's Playground settings,
 * and nothing is derived at runtime: this survives as the helper the 2.7.0
 * upgrade (PlaygroundChatMover) uses to give a workflow that chats today
 * through its chat nodes the settings that say so. What it derives is still
 * written as `turn`-annotated interface entries, because that is the shape
 * the mover reads the binding from. Derivation reads
 * node types only — never instance ids, never `text_input`/`text_output` —
 * so it cannot write the old id-guessing (a sub-workflow's `text_input.1`
 * taken for the chat input) into stored config:
 *
 * - each `chat_input` node: its `message` input as `turn: message`, and its
 *   `history`, `sessionId` and `messageId` inputs as `history` (with
 *   `meta.limit` 10), `session_id` and `message_id` — those three only when
 *   the node's matching OUTPUT is wired downstream or exposed on the canvas,
 *   since otherwise nothing reads them. The first `chat_input` gets the
 *   turns; a further one's ports are exposed as `message_2`, `history_2`, …
 *   without one (an authoring choice the author now sees);
 * - each `chat_output` node: its `message` output as `turn: reply` (`reply`,
 *   `reply_2`, … — reply is unbounded).
 *
 * An existing entry is never rewritten: one that already binds the port gets
 * the `turn` only when it has none and no other entry holds that value; one
 * that has a `turn` is the author's and is left alone.
 *
 * A derivation can be complete and still change behaviour, because today's
 * session guesses differently: it feeds the message to the first node whose
 * INSTANCE id contains `chat_input.` or `text_input.`, and saves a reply from
 * every node whose TYPE id contains one of seven substrings. Once a workflow
 * declares any turn, that guessing stops for it. So, for a workflow that
 * declares no turn yet, the derivation also reports a problem when the guess
 * and the derivation disagree — the guessed message node is not the derived
 * one, or a guessed reply node is not a `chat_output` — and when a port it
 * would declare is hidden on the canvas. The upgrade hook skips such a
 * workflow (it keeps the deprecated fallback); the doctor still offers the
 * edits, with the problems in the finding.
 *
 * @internal
 */
final class TurnPortDeriver {

  /**
   * The node type whose ports receive the turn's inputs.
   */
  public const CHAT_INPUT = 'chat_input';

  /**
   * The node type whose `message` output is the reply.
   */
  public const CHAT_OUTPUT = 'chat_output';

  /**
   * The `chat_input` input ports, in declaration order, with their turn.
   *
   * The first is always declared; the others only when the node reads them
   * out (its same-named output is wired or exposed).
   */
  private const CHAT_INPUT_PORTS = [
    'message' => InterfaceTurn::Message,
    'history' => InterfaceTurn::History,
    'sessionId' => InterfaceTurn::SessionId,
    'messageId' => InterfaceTurn::MessageId,
  ];

  /**
   * The `chat_output` port that carries the reply.
   */
  private const CHAT_OUTPUT_PORT = 'message';

  /**
   * Instance-id fragments today's session takes for the chat input.
   *
   * Mirrors the legacy locator in flowdrop_session (which this module cannot
   * depend on). Used only to DETECT disagreement, never to choose.
   */
  private const LEGACY_INPUT_ID_PATTERNS = ['chat_input.', 'text_input.'];

  /**
   * Type-id fragments today's session saves replies from (same caveat).
   */
  private const LEGACY_OUTPUT_TYPE_PATTERNS = [
    'chat_output',
    'chatoutput',
    'text_output',
    'textoutput',
    'message_output',
    'chat_message',
    'response_output',
  ];

  public function __construct(
    private readonly NodeMetadataResolver $metadataResolver,
  ) {}

  /**
   * Derives the turn-port declarations a workflow's chat nodes call for.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow, in its raw stored shape.
   *
   * @return \Drupal\flowdrop_workflow\DTO\TurnPortDerivation
   *   The edits (empty when nothing is missing) and any problems.
   */
  public function derive(WorkflowDefinitionInterface $workflow): TurnPortDerivation {
    $nodes = [];
    foreach ($workflow->getNodes() as $node) {
      $id = $node['id'] ?? NULL;
      if (is_string($id) && $id !== '') {
        $nodes[$id] = $node;
      }
    }

    $chatInputs = [];
    $chatOutputs = [];
    foreach ($nodes as $id => $node) {
      $type = NodeAnchor::read($node);
      if ($type === self::CHAT_INPUT) {
        $chatInputs[] = $id;
      }
      elseif ($type === self::CHAT_OUTPUT) {
        $chatOutputs[] = $id;
      }
    }
    if ($chatInputs === [] && $chatOutputs === []) {
      return new TurnPortDerivation([], []);
    }

    $inputs = self::wellFormed($workflow->getInputPorts());
    $outputs = self::wellFormed($workflow->getOutputPorts());
    $declaresTurn = FALSE;
    // Input turn values already held => TRUE (an input value is at most once).
    $held = [];
    foreach ($inputs as $entry) {
      if (isset($entry['turn'])) {
        $declaresTurn = TRUE;
        $held[$entry['turn']] = TRUE;
      }
    }
    foreach ($outputs as $entry) {
      if (isset($entry['turn'])) {
        $declaresTurn = TRUE;
      }
    }
    $inputNames = array_fill_keys(array_column($inputs, 'name'), TRUE);
    $outputNames = array_fill_keys(array_column($outputs, 'name'), TRUE);

    $wired = $this->wiredOutputs($workflow->getEdges());
    $mutationsByNode = [];
    $problems = [];
    // The node that ends up holding `turn: message`, and every node whose
    // reply port ends up carrying `turn: reply`.
    $messageNode = $this->turnHolder($inputs, InterfaceTurn::Message);
    $replyNodes = [];
    foreach ($outputs as $entry) {
      if (($entry['turn'] ?? NULL) === InterfaceTurn::Reply->value) {
        $replyNodes[$entry['node_id']] = TRUE;
      }
    }

    foreach ($chatInputs as $nodeId) {
      foreach (self::CHAT_INPUT_PORTS as $port => $turn) {
        if ($turn !== InterfaceTurn::Message && !isset($wired[$nodeId][$port]) && !$this->isExposed($nodes[$nodeId], ReservedName::PORT_OUTPUT, $port)) {
          continue;
        }

        $existing = $this->entryBinding($inputs, $nodeId, $port);
        if ($existing !== NULL) {
          if (isset($existing['turn']) || isset($held[$turn->value])) {
            continue;
          }
          $held[$turn->value] = TRUE;
          $mutationsByNode[$nodeId][] = new SetExposureTurn('input', $existing['name'], $turn->value, self::metaFor($turn));
          if ($turn === InterfaceTurn::Message) {
            $messageNode = $nodeId;
          }
          continue;
        }

        if (!$this->isExposed($nodes[$nodeId], ReservedName::PORT_INPUT, $port)) {
          $problems[] = sprintf('Input port "%s" of chat input node "%s" is hidden on the canvas, so it cannot be bound as the chat %s; show the port, then set it in the workflow\'s Playground settings.', $port, $nodeId, $turn->value);
          continue;
        }

        $entry = ['name' => self::freeName($turn->value, $inputNames), 'node_id' => $nodeId, 'port' => $port];
        if (!isset($held[$turn->value])) {
          $held[$turn->value] = TRUE;
          $entry['turn'] = $turn->value;
          $meta = self::metaFor($turn);
          if ($meta !== []) {
            $entry['meta'] = $meta;
          }
          if ($turn === InterfaceTurn::Message) {
            $messageNode = $nodeId;
          }
        }
        $inputNames[$entry['name']] = TRUE;
        $mutationsByNode[$nodeId][] = new AddExposureEntry('input', $entry);
      }
    }

    foreach ($chatOutputs as $nodeId) {
      $existing = $this->entryBinding($outputs, $nodeId, self::CHAT_OUTPUT_PORT);
      if ($existing !== NULL) {
        if (!isset($existing['turn'])) {
          $mutationsByNode[$nodeId][] = new SetExposureTurn('output', $existing['name'], InterfaceTurn::Reply->value);
          $replyNodes[$nodeId] = TRUE;
        }
        continue;
      }

      if (!$this->isExposed($nodes[$nodeId], ReservedName::PORT_OUTPUT, self::CHAT_OUTPUT_PORT)) {
        $problems[] = sprintf('Output port "%s" of chat output node "%s" is hidden on the canvas, so it cannot be bound as a reply; show the port, then set it in the workflow\'s Playground settings.', self::CHAT_OUTPUT_PORT, $nodeId);
        continue;
      }

      $name = self::freeName(InterfaceTurn::Reply->value, $outputNames);
      $outputNames[$name] = TRUE;
      $replyNodes[$nodeId] = TRUE;
      $mutationsByNode[$nodeId][] = new AddExposureEntry('output', [
        'name' => $name,
        'node_id' => $nodeId,
        'port' => self::CHAT_OUTPUT_PORT,
        'turn' => InterfaceTurn::Reply->value,
      ]);
    }

    if ($mutationsByNode !== [] && !$declaresTurn) {
      $problems = [...$problems, ...$this->disagreementsWithTheLegacyGuess($nodes, $messageNode, $replyNodes)];
    }

    return new TurnPortDerivation($mutationsByNode, $problems);
  }

  /**
   * Where today's id/type guessing would send the message and take replies.
   *
   * @param array<string, array<string, mixed>> $nodes
   *   The nodes, by id, in stored order.
   * @param string|null $messageNode
   *   The node the derivation gives `turn: message`, if any.
   * @param array<string, true> $replyNodes
   *   The nodes whose reply port the derivation gives `turn: reply`.
   *
   * @return list<string>
   *   One sentence per disagreement.
   */
  private function disagreementsWithTheLegacyGuess(array $nodes, ?string $messageNode, array $replyNodes): array {
    $problems = [];

    $legacyMessageNode = NULL;
    foreach (array_keys($nodes) as $id) {
      $lower = strtolower($id);
      foreach (self::LEGACY_INPUT_ID_PATTERNS as $pattern) {
        if (str_contains($lower, $pattern)) {
          $legacyMessageNode = $id;
          break 2;
        }
      }
    }
    if ($legacyMessageNode !== NULL && $legacyMessageNode !== $messageNode) {
      $problems[] = sprintf(
        'Today the chat message goes to node "%s" (picked by its id), not to %s; set the message input by hand in the workflow\'s Playground settings.',
        $legacyMessageNode,
        $messageNode === NULL ? 'a chat input node' : sprintf('chat input node "%s"', $messageNode),
      );
    }

    foreach ($nodes as $id => $node) {
      if (isset($replyNodes[$id])) {
        continue;
      }
      $type = strtolower(NodeAnchor::read($node));
      foreach (self::LEGACY_OUTPUT_TYPE_PATTERNS as $pattern) {
        if (str_contains($type, $pattern)) {
          $problems[] = sprintf('Today node "%s" (type "%s") prints to the chat, but only chat output nodes are derived; set it as a reply by hand in the workflow\'s Playground settings.', $id, $type);
          break;
        }
      }
    }

    return $problems;
  }

  /**
   * The source ports with at least one edge leaving them, by node.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The stored edges.
   *
   * @return array<string, array<string, true>>
   *   Node id => output port => TRUE.
   */
  private function wiredOutputs(array $edges): array {
    $wired = [];
    foreach ($edges as $edge) {
      $transport = TransportEdge::fromArray($edge);
      $port = EdgePortClassifier::portName($transport->getSourceHandle(), ReservedName::PORT_OUTPUT);
      if ($port !== '' && $transport->getSource() !== '') {
        $wired[$transport->getSource()][$port] = TRUE;
      }
    }
    return $wired;
  }

  /**
   * Whether a node's port is exposed on the instance (R7/R10's resolution).
   *
   * @param array<string, mixed> $node
   *   The stored node.
   * @param string $direction
   *   ReservedName::PORT_INPUT or ::PORT_OUTPUT.
   * @param string $port
   *   The port id.
   *
   * @return bool
   *   TRUE when exposed; a port the node type does not declare counts as
   *   exposed, as it does for R7/R10.
   */
  private function isExposed(array $node, string $direction, string $port): bool {
    $default = TRUE;
    $metadata = $this->metadataResolver->buildForNodeTypeId(NodeAnchor::read($node));
    if ($metadata !== NULL) {
      foreach ($direction === ReservedName::PORT_OUTPUT ? $metadata->outputs : $metadata->inputs as $declared) {
        if ($declared->id === $port) {
          $default = $declared->exposedByDefault;
          break;
        }
      }
    }
    return PortExposure::isExposed(PortExposure::instancePorts($node), $direction, $port, $default);
  }

  /**
   * The first entry that binds exactly this node and port, if any.
   *
   * @param list<array{name: string, node_id: string, port: string, turn?: string}> $entries
   *   One side's exposure entries.
   * @param string $nodeId
   *   The node id.
   * @param string $port
   *   The port id.
   *
   * @return array{name: string, node_id: string, port: string, turn?: string}|null
   *   The entry, or NULL.
   */
  private function entryBinding(array $entries, string $nodeId, string $port): ?array {
    foreach ($entries as $entry) {
      if ($entry['node_id'] === $nodeId && $entry['port'] === $port) {
        return $entry;
      }
    }
    return NULL;
  }

  /**
   * The node of the input entry holding a turn value, if any.
   *
   * @param list<array{name: string, node_id: string, port: string, turn?: string}> $entries
   *   The input exposure entries.
   * @param \Drupal\flowdrop_workflow\Enum\InterfaceTurn $turn
   *   The value.
   *
   * @return string|null
   *   The node id, or NULL.
   */
  private function turnHolder(array $entries, InterfaceTurn $turn): ?string {
    foreach ($entries as $entry) {
      if (($entry['turn'] ?? NULL) === $turn->value) {
        return $entry['node_id'];
      }
    }
    return NULL;
  }

  /**
   * Keeps the entries whose name, node and port are strings.
   *
   * The stored lists are a documented claim, not a checked guarantee; an
   * entry the validator would refuse (R4) is simply not considered here, so
   * a malformed stored list never makes the upgrade hook warn or fatal.
   *
   * @param array<int, mixed> $entries
   *   One side's stored exposure entries.
   *
   * @return list<array{name: string, node_id: string, port: string, turn?: string}>
   *   The well-formed entries.
   */
  private static function wellFormed(array $entries): array {
    $kept = [];
    foreach ($entries as $entry) {
      if (!is_array($entry) || !is_string($entry['name'] ?? NULL) || !is_string($entry['node_id'] ?? NULL) || !is_string($entry['port'] ?? NULL)) {
        continue;
      }
      $shaped = ['name' => $entry['name'], 'node_id' => $entry['node_id'], 'port' => $entry['port']];
      // Any stored turn is the author's, even one R15 would refuse: it is
      // kept (as an opaque marker when not a string) so it is never
      // overwritten.
      $turn = $entry['turn'] ?? NULL;
      if ($turn !== NULL) {
        $shaped['turn'] = is_string($turn) ? $turn : '#' . get_debug_type($turn);
      }
      $kept[] = $shaped;
    }
    return $kept;
  }

  /**
   * The `meta` a derived entry of this turn carries.
   *
   * @param \Drupal\flowdrop_workflow\Enum\InterfaceTurn $turn
   *   The value.
   *
   * @return array<string, mixed>
   *   `{limit: 10}` for history, nothing otherwise.
   */
  private static function metaFor(InterfaceTurn $turn): array {
    return $turn === InterfaceTurn::History
      ? [InterfaceTurn::META_LIMIT => InterfaceTurn::DEFAULT_HISTORY_LIMIT]
      : [];
  }

  /**
   * The base name, or the first free `{base}_{n}` from 2 up.
   *
   * @param string $base
   *   The preferred name.
   * @param array<string, true> $taken
   *   The names already used on the side.
   *
   * @return string
   *   A free name.
   */
  private static function freeName(string $base, array $taken): string {
    if (!isset($taken[$base])) {
      return $base;
    }
    $n = 2;
    while (isset($taken[$base . '_' . $n])) {
      $n++;
    }
    return $base . '_' . $n;
  }

}
