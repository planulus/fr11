<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn;

use Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_session\Constants\Display;
use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Service\ToolArtifactParkingInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;

/**
 * The end of a run's stop on a session: its replies become assistant rows.
 *
 * The one implementation, used by the turn's run path and by the interrupt
 * resume path alike. The session's TurnBinding names the node ports that
 * print: one assistant row (`origin: workflow`) per reply value this stop
 * produced, per bound port, and per iteration for results inside a loop
 * (`node_id:n`). The row's text is the value itself when it is a string,
 * numbers and booleans spelled out, structured values as JSON; the reply's
 * `meta.display`, when it is a display value, says how a viewer renders it.
 * A workflow with no binding writes no rows.
 *
 * A child running in its parent's session writes rows only when the
 * session's own workflow lets children post (TurnBinding::$subWorkflowReplies),
 * and then as the child's own binding names them (#3592465: a child's reply
 * used to land in the room twice, once from the child and once from the
 * parent that answered with it).
 *
 * Every row is stamped with the workflow that wrote it (`workflow_id`) and
 * answers $replyTo. The run's tool artifacts (collected in this request,
 * plus any parked across an earlier pause) go onto the LAST row written; a
 * stop that writes none parks them on the run's carrier row.
 *
 * @internal
 */
final class TurnReplyMapper {

  /**
   * Constructs the mapper.
   *
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Posts the rows.
   * @param \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface $toolArtifactParking
   *   Parks and takes the run's tool artifacts across a pause.
   * @param \Drupal\flowdrop_session\Turn\TurnBindingResolverInterface $bindingResolver
   *   Says which node ports print as replies.
   * @param \Psr\Log\LoggerInterface $logger
   *   Takes the dropped-artifact warning.
   * @param \Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface|null $toolArtifactCollector
   *   Drained for the artifacts the run's tool calls collected in this
   *   request (optional; without it only parked artifacts are attached).
   */
  public function __construct(
    private readonly RoomWriterInterface $roomWriter,
    private readonly ToolArtifactParkingInterface $toolArtifactParking,
    private readonly TurnBindingResolverInterface $bindingResolver,
    private readonly LoggerInterface $logger,
    private readonly ?ToolArtifactCollectorInterface $toolArtifactCollector = NULL,
  ) {}

  /**
   * Writes one stop's replies and attaches the run's tool artifacts.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session the run writes to.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow that ran (on a shared session, a child's own workflow).
   * @param string $executionId
   *   The run's pipeline id.
   * @param array<mixed> $results
   *   The stop's node-keyed results (`node_id` or `node_id:iteration`).
   * @param int|null $replyTo
   *   The person's message the replies answer, or NULL.
   * @param bool $nested
   *   TRUE for a child in its parent's session.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null $carrier
   *   The run's carrier row when the caller holds it (the turn's own
   *   message); NULL to find it (ToolArtifactParkingInterface::carrier()).
   * @param array<string, mixed> $metadata
   *   Extra metadata stamped on every row (e.g. the resolved interrupt).
   *
   * @return list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   The rows written, in order.
   */
  public function map(
    FlowDropSessionInterface $session,
    WorkflowDefinitionInterface $workflow,
    string $executionId,
    array $results,
    ?int $replyTo,
    bool $nested,
    ?FlowDropSessionMessageInterface $carrier = NULL,
    array $metadata = [],
  ): array {
    // Drained once, up front, whatever the stop: a paused run may already
    // have produced artifacts from tool calls that completed.
    $collected = $this->toolArtifactCollector?->drain($executionId) ?? [];

    $written = [];
    foreach ($this->replies($session, $workflow, $executionId, $results, $nested) as $reply) {
      $draft = MessageDraft::assistant($reply['content'])
        ->from(Origin::Workflow)
        ->node($reply['node_id'])
        ->execution($executionId)
        ->replyTo($replyTo)
        ->meta(array_replace($reply['metadata'], $metadata));
      if ($reply['display'] !== NULL) {
        $draft = $draft->display($reply['display']);
      }
      // One save: the reply is written whole.
      $written[] = $this->roomWriter->post($session, $draft);
    }

    $this->attachArtifacts($session, $executionId, $collected, $written, $carrier);
    return $written;
  }

  /**
   * The replies of one stop, in result-key order.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session the run writes to.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow that ran.
   * @param string $executionId
   *   The run's pipeline id.
   * @param array<mixed> $results
   *   The stop's node-keyed results.
   * @param bool $nested
   *   Whether the run is a child in its parent's session.
   *
   * @return list<array{node_id: string, result_key: string, content: string, display: \Drupal\flowdrop_session\Constants\Display|null, metadata: array<string, mixed>}>
   *   The replies.
   */
  private function replies(FlowDropSessionInterface $session, WorkflowDefinitionInterface $workflow, string $executionId, array $results, bool $nested): array {
    if ($nested && !$this->childrenPost($session)) {
      return [];
    }

    $entriesByNode = [];
    foreach ($this->bindingResolver->resolve($session, $workflow)->replies as $entry) {
      $entriesByNode[$entry['node_id']][] = $entry;
    }
    if ($entriesByNode === []) {
      return [];
    }
    $nodeTypes = $this->nodeTypes($workflow);

    // Sorted so iterations keep their order.
    $resultKeys = array_map('strval', array_keys($results));
    sort($resultKeys);

    $replies = [];
    foreach ($resultKeys as $resultKey) {
      [$nodeId, $iteration] = self::parseResultKey($resultKey);
      $output = $results[$resultKey] ?? NULL;
      $metadata = ['source' => 'workflow_execution'];
      if (isset($nodeTypes[$nodeId]) && $nodeTypes[$nodeId] !== '') {
        // Spelled the way job and node metadata spell the node-type id.
        $metadata['node_type_id'] = $nodeTypes[$nodeId];
      }
      $metadata['execution_id'] = $executionId;
      $metadata['result_key'] = $resultKey;
      if ($iteration !== NULL) {
        $metadata['loop_iteration'] = $iteration;
      }
      $metadata['workflow_id'] = (string) $workflow->id();

      foreach ($entriesByNode[$nodeId] ?? [] as $entry) {
        if (!is_array($output) || !array_key_exists($entry['port'], $output)) {
          continue;
        }
        $content = self::text($output[$entry['port']]);
        if ($content === NULL || $content === '') {
          continue;
        }
        $replies[] = [
          'node_id' => $nodeId,
          'result_key' => $resultKey,
          'content' => $content,
          'display' => self::display($entry),
          'metadata' => $metadata + (isset($entry['name']) ? ['output' => $entry['name']] : []),
        ];
      }
    }
    return $replies;
  }

  /**
   * Whether children running in this session post their own replies.
   *
   * The session's own workflow decides (TurnBinding::$subWorkflowReplies):
   * a child's reply is usually what its parent answers with, so posting it
   * too would put it in the room twice (#3592465).
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The shared session.
   *
   * @return bool
   *   TRUE when the session's workflow lets children post.
   */
  private function childrenPost(FlowDropSessionInterface $session): bool {
    $parent = $session->getWorkflow();
    return $parent !== NULL && $this->bindingResolver->resolve($session, $parent)->subWorkflowReplies;
  }

  /**
   * Attaches the run's tool artifacts to the last row, or parks them.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param string $executionId
   *   The run's pipeline id.
   * @param list<array{type: string, payload: array<string, mixed>, tool_call_id?: string}> $collected
   *   What this request's tool calls collected.
   * @param list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface> $written
   *   The rows this stop wrote.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null $carrier
   *   The carrier the caller holds, or NULL to find it.
   */
  private function attachArtifacts(
    FlowDropSessionInterface $session,
    string $executionId,
    array $collected,
    array $written,
    ?FlowDropSessionMessageInterface $carrier,
  ): void {
    // Anything an earlier stop of this run parked comes in FRONT of this
    // stop's collection, in production order. Taken only here, at the
    // attach point: the take is destructive (it clears and saves the
    // carrier), so taking it earlier opens a window where a throwing save
    // loses the parked artifacts from memory and storage at once. The
    // carrier the caller holds IS the row — never a second instance of it,
    // whose metadata write a later status save would silently overwrite.
    // A child that started without a row parks on the earliest row its run
    // wrote; one that pauses before writing anything has no carrier.
    $carrier ??= $this->toolArtifactParking->carrier($session, $executionId);
    $artifacts = [
      ...($carrier !== NULL ? $this->toolArtifactParking->take($carrier) : []),
      ...$collected,
    ];
    if ($artifacts === []) {
      return;
    }

    if ($written === []) {
      // Nothing to attach to: the normal shape of a HITL pause. Park them
      // durably — the collector key is released at the end of the request
      // and the resume comes in a later one.
      if ($carrier !== NULL) {
        $this->toolArtifactParking->stash($carrier, $artifacts);
        return;
      }
      $this->logger->warning('Dropped @count tool artifact(s) of run @pipeline: it wrote no row to carry them across the pause.', [
        '@count' => count($artifacts),
        '@pipeline' => $executionId,
      ]);
      return;
    }

    $last = $written[array_key_last($written)];
    $lastMetadata = $last->getMessageMetadata();
    $existing = $lastMetadata[MessageAnnotation::METADATA_KEY_TOOL_ARTIFACTS] ?? [];
    $lastMetadata[MessageAnnotation::METADATA_KEY_TOOL_ARTIFACTS] = [
      ...(is_array($existing) ? array_values($existing) : []),
      ...$artifacts,
    ];
    $last->setMessageMetadata($lastMetadata);
    try {
      $last->save();
    }
    catch (\Throwable $e) {
      // The attach failed after the destructive take: park everything back
      // on the carrier so the next stop finds it, then let the failure
      // surface as it would have.
      if ($carrier !== NULL) {
        $this->toolArtifactParking->stash($carrier, $artifacts);
      }
      throw $e;
    }
  }

  /**
   * The node-type id of each node, keyed by node id.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return array<string, string>
   *   Lower-case node-type ids.
   */
  private function nodeTypes(WorkflowDefinitionInterface $workflow): array {
    $types = [];
    foreach ($workflow->getNodes() as $node) {
      if (is_array($node) && isset($node['id'])) {
        $types[(string) $node['id']] = strtolower(NodeAnchor::readMetadata($node['data']['metadata'] ?? []));
      }
    }
    return $types;
  }

  /**
   * The row text of a reply value.
   *
   * @param mixed $value
   *   The port value.
   *
   * @return string|null
   *   The text; NULL for NULL.
   */
  private static function text(mixed $value): ?string {
    return match (TRUE) {
      $value === NULL => NULL,
      is_string($value) => $value,
      is_bool($value) => $value ? 'true' : 'false',
      is_int($value), is_float($value), $value instanceof \Stringable => (string) $value,
      default => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: NULL,
    };
  }

  /**
   * The display an entry asks for through `meta.display`.
   *
   * @param array<string, mixed> $entry
   *   The reply entry.
   *
   * @return \Drupal\flowdrop_session\Constants\Display|null
   *   The display, or NULL for none or an unknown one.
   */
  private static function display(array $entry): ?Display {
    $meta = $entry['meta'] ?? NULL;
    $raw = is_array($meta) ? ($meta['display'] ?? NULL) : NULL;
    return is_string($raw) ? Display::tryFrom($raw) : NULL;
  }

  /**
   * Splits a result key into node id and loop iteration.
   *
   * @param string $resultKey
   *   The key: `node_id` or `node_id:iteration`.
   *
   * @return array{0: string, 1: int|null}
   *   The node id and the iteration (NULL without one).
   */
  private static function parseResultKey(string $resultKey): array {
    if (!str_contains($resultKey, ':')) {
      return [$resultKey, NULL];
    }
    [$nodeId, $iteration] = explode(':', $resultKey, 2);
    return [$nodeId, is_numeric($iteration) ? (int) $iteration : NULL];
  }

}
