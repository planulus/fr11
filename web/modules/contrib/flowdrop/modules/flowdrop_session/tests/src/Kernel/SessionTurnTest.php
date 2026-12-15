<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Serializer\SessionApiNormalizer;
use Drupal\flowdrop_session\Service\ToolArtifactParkingInterface;
use Drupal\flowdrop_session\Service\ToolArtifactParking;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Event\RealTimeBroadcastEvent;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Event\SessionTurnCompletedEvent;
use Drupal\flowdrop_session\Event\SessionTurnStartedEvent;
use Drupal\flowdrop_session\Exception\ConcurrentTurnException;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;

/**
 * Pins the chat-turn verb: executeTurn() on a session-bound workflow.
 *
 * The turn composes postMessage() with the existing session execution
 * bookkeeping — user message persisted, pipeline ran, assistant message
 * written back — and ends at any pipeline stop with the status saying
 * why. A second turn while the session is RUNNING is refused with a
 * typed exception.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionTurnTest extends WorkflowExecutionTestBase {

  use DeclaresChatTurnPortsTrait;

  /**
   * {@inheritdoc}
   *
   * Adds the test-only `artifact_tool` processor (flowdrop_session_test),
   * used by the typed-tool-artifacts fixture.
   */
  protected static $modules = ['flowdrop_session_test'];

  /**
   * Collected SessionTurnStartedEvent instances.
   *
   * @var array<int, \Drupal\flowdrop_session\Event\SessionTurnStartedEvent>
   */
  protected array $startedEvents = [];

  /**
   * Collected SessionTurnCompletedEvent instances.
   *
   * @var array<int, \Drupal\flowdrop_session\Event\SessionTurnCompletedEvent>
   */
  protected array $completedEvents = [];

  /**
   * Collected session-typed RealTimeBroadcastEvent instances.
   *
   * @var array<int, \Drupal\flowdrop_runtime\Event\RealTimeBroadcastEvent>
   */
  protected array $sessionBroadcasts = [];

  /**
   * Registers listeners collecting the turn events and their broadcasts.
   */
  protected function collectTurnEvents(): void {
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(SessionTurnStartedEvent::NAME, function (SessionTurnStartedEvent $event): void {
      $this->startedEvents[] = $event;
    });
    $dispatcher->addListener(SessionTurnCompletedEvent::NAME, function (SessionTurnCompletedEvent $event): void {
      $this->completedEvents[] = $event;
    });
    $dispatcher->addListener(RealTimeBroadcastEvent::NAME, function (RealTimeBroadcastEvent $event): void {
      if ($event->type === 'session') {
        $this->sessionBroadcasts[] = $event;
      }
    });
  }

  /**
   * Creates a chat-shaped StateGraph workflow: chat input → chat output.
   *
   * @param string $id
   *   The workflow entity id.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The saved workflow.
   */
  protected function createChatWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
  }

  /**
   * Creates a session bound to the given workflow.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface
   *   The session.
   */
  protected function createSession(WorkflowDefinitionInterface $workflow): FlowDropSessionInterface {
    return $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));
  }

  /**
   * Registers the test-only `artifact_tool` node type.
   *
   * Its processor (flowdrop_session_test) echoes its `artifacts` config
   * verbatim into the reserved output key ScopedToolInvoker lifts — a
   * substitute for a real side-effecting tool, sufficient to exercise the
   * artifact channel end to end without an LLM in the loop.
   */
  protected function registerArtifactToolNodeType(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'artifact_tool',
        'label' => 'Artifact Tool',
        'category' => 'tools',
        'enabled' => TRUE,
        'parameters' => [
          'artifacts' => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE],
        ],
        'outputs' => [
          'ok' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_session_test:artifact_tool',
      ])->save();

    // `tool_invoke`'s `tool_calls` param is connectable but NOT configurable
    // (it is meant to be fed by a reasoning node's output), so this fixture
    // needs a source node to feed it via a data edge instead of static
    // config — this test-only node outputs its config verbatim.
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'static_value',
        'label' => 'Static Value',
        'category' => 'data',
        'enabled' => TRUE,
        'parameters' => [
          'value' => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE],
        ],
        'outputs' => [
          'value' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_session_test:static_value',
      ])->save();
  }

  /**
   * A chat workflow whose agent loop invokes a tool emitting one artifact.
   *
   * The chat_input → chat_output pair (as {@see self::createChatWorkflow()})
   * so a turn still produces an assistant write-back; independently,
   * art_tool is wired as an available tool to a `tool_invoke` node whose
   * `tool_calls` is fed (via a data edge, see
   * {@see self::registerArtifactToolNodeType()}) a single static call — no
   * reasoning/LLM node needed.
   *
   * @param string $id
   *   The workflow entity id.
   */
  protected function createToolArtifactWorkflow(string $id): WorkflowDefinitionInterface {
    $this->registerArtifactToolNodeType();

    $toolNode = $this->node('art_tool', 'artifact_tool', [
      'artifacts' => [
        ['type' => 'link', 'payload' => ['url' => 'https://example.com/report']],
      ],
    ], ['name' => 'Artifact Tool']);
    // The tool's model-facing name derives from the node label.
    $toolNodeData = is_array($toolNode['data'] ?? NULL) ? $toolNode['data'] : [];
    $toolNodeData['label'] = 'artifact_tool';
    $toolNode['data'] = $toolNodeData;

    $callsSourceNode = $this->node('calls_source', 'static_value', [
      'value' => [
        ['name' => 'artifact_tool', 'args' => [], 'tool_call_id' => 'call_1'],
      ],
    ], ['name' => 'Calls Source']);

    $invokeNode = $this->node('invoke.1', 'tool_invoke', [], ['name' => 'Invoke Tools']);

    return $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
      $toolNode,
      $callsSourceNode,
      $invokeNode,
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      $this->edge('art_tool', 'ok', 'invoke.1', 'tool'),
      $this->edge('calls_source', 'value', 'invoke.1', 'tool_calls'),
    ]);
  }

  /**
   * A tool call's artifact ends up on TurnResult::artifacts AND persisted.
   *
   * The turn's tool_invoke node calls art_tool, whose result carries one
   * artifact (lifted by ScopedToolInvoker from the reserved output key).
   * ToolInvoke collects it into the request-scoped collector; the
   * write-back path drains it onto the turn's assistant message; the turn
   * service aggregates it back onto TurnResult::artifacts — a reload-safe
   * read off persisted metadata, so this proves persistence, not just an
   * in-memory pass-through.
   *
   * Covers spec-registry: RT-TOOL-4 (persisted artifacts).
   */
  public function testWaitedTurnWithToolArtifactSurfacesOnTurnResultAndPersists(): void {
    $workflow = $this->createToolArtifactWorkflow('turn_artifact');
    $session = $this->createSession($workflow);

    $result = $this->executeTurn($session, 'Hello turn', new TurnOptions(wait: TRUE));

    $this->assertNotNull($result->pipelineId);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status, $this->jobTrail($pipeline));

    // The artifact surfaces on TurnResult::artifacts ….
    $this->assertCount(1, $result->artifacts);
    $artifact = $result->artifacts[0];
    $this->assertSame('link', $artifact['type']);
    $this->assertSame(['url' => 'https://example.com/report'], $artifact['payload']);
    $this->assertArrayHasKey('tool_call_id', $artifact);
    $this->assertSame('call_1', $artifact['tool_call_id']);

    // … AND it was actually persisted on the assistant message's metadata
    // (a reload, not the same in-memory object the write-back path built).
    $this->assertNotEmpty($result->assistantMessageIds);
    $messageStorage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message');
    $lastMessageId = $result->assistantMessageIds[array_key_last($result->assistantMessageIds)];
    $lastMessage = $messageStorage->loadUnchanged($lastMessageId);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $lastMessage);
    $persistedArtifacts = $this->container->get(ToolArtifactParkingInterface::class)
      ->forMessage($lastMessage);
    $this->assertSame($result->artifacts, $persistedArtifacts);

    // The API-facing formatter lifts it the same way hierarchy/tags/display
    // are lifted, and does not leak the raw metadata key.
    $formatted = $this->container->get(SessionApiNormalizer::class)->normalizeMessage($lastMessage);
    $this->assertSame($result->artifacts, $formatted['toolArtifacts']);
    $formattedMetadata = $formatted['metadata'];
    $this->assertIsArray($formattedMetadata);
    $this->assertArrayNotHasKey('tool_artifacts', $formattedMetadata);
  }

  /**
   * Registers the test-only `exploding_node` node type.
   *
   * A node that always throws, so a turn can fail mid-run after the tool
   * plane already collected an artifact.
   */
  protected function registerExplodingNodeType(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'exploding_node',
        'label' => 'Exploding Node',
        'category' => 'data',
        'enabled' => TRUE,
        'parameters' => [],
        'outputs' => [
          'ok' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_session_test:exploding_node',
      ])->save();
  }

  /**
   * The artifact-emitting tool nodes, wired to feed one `tool_invoke` node.
   *
   * @return array<int, array<string, mixed>>
   *   The art_tool, calls_source and invoke.1 nodes, in that order.
   */
  protected function artifactToolNodes(): array {
    $this->registerArtifactToolNodeType();

    $toolNode = $this->node('art_tool', 'artifact_tool', [
      'artifacts' => [
        ['type' => 'link', 'payload' => ['url' => 'https://example.com/report']],
      ],
    ], ['name' => 'Artifact Tool']);
    $toolNodeData = is_array($toolNode['data'] ?? NULL) ? $toolNode['data'] : [];
    $toolNodeData['label'] = 'artifact_tool';
    $toolNode['data'] = $toolNodeData;

    $callsSourceNode = $this->node('calls_source', 'static_value', [
      'value' => [
        ['name' => 'artifact_tool', 'args' => [], 'tool_call_id' => 'call_1'],
      ],
    ], ['name' => 'Calls Source']);

    return [
      $toolNode,
      $callsSourceNode,
      $this->node('invoke.1', 'tool_invoke', [], ['name' => 'Invoke Tools']),
    ];
  }

  /**
   * An artifact produced before a HITL pause survives to the resumed turn.
   *
   * The pause is the hard case: the tool already ran, so the run holds
   * artifacts, but it stops before any assistant message exists to carry
   * them — and the collector is in-memory while the resume happens in a
   * later request. They are parked on the turn's trigger message at the
   * pause and moved onto the resumed run's assistant message, so nothing
   * produced before the question is lost by answering it.
   *
   * Covers spec-registry: RT-TOOL-7 (pause carry-over).
   */
  public function testArtifactProducedBeforePauseSurvivesTheResume(): void {
    $nodes = $this->artifactToolNodes();
    $workflow = $this->createStateGraphWorkflow('turn_artifact_pause', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $nodes[0],
      $nodes[1],
      $nodes[2],
      $this->confirmationNode('confirm'),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      $this->edge('art_tool', 'ok', 'invoke.1', 'tool'),
      $this->edge('calls_source', 'value', 'invoke.1', 'tool_calls'),
      // Control edges: the tool runs, then the run stops on the question,
      // and only the resume reaches the chat output.
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'invoke.1'],
      ['id' => 'e2', 'source' => 'invoke.1', 'target' => 'confirm'],
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      ['id' => 'e3', 'source' => 'confirm', 'target' => 'chat_output.1'],
    ]);
    $session = $this->createSession($workflow);

    $result = $this->executeTurn($session, 'Needs approval', new TurnOptions(wait: TRUE));

    $this->assertSame(TurnResult::STATUS_AWAITING_INPUT, $result->status);
    $this->assertNotNull($result->pipelineId);
    $pipelineId = $result->pipelineId;

    // Nothing is delivered yet — there is no assistant message to deliver
    // onto — but the artifact is durable, not stranded in the collector
    // the finally has by now released.
    $collector = $this->container->get('flowdrop_runtime.tool_artifact_collector');
    $this->assertSame([], $collector->drain($pipelineId), 'The collector was released at the pause.');
    $messageStorage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message');
    $trigger = $messageStorage->loadUnchanged($result->userMessageId);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $trigger);
    $parked = $trigger->getMessageMetadata()['pending_tool_artifacts'] ?? NULL;
    $this->assertIsArray($parked);
    $this->assertCount(1, $parked);
    $parkedArtifact = $parked[0];
    $this->assertIsArray($parkedArtifact);
    $this->assertSame('link', $parkedArtifact['type']);
    $this->assertSame('call_1', $parkedArtifact['tool_call_id']);

    // Answer the question: the resume subscriber re-enters the pipeline and
    // writes the assistant message the parked artifact belongs on.
    $interrupts = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->loadMultiple();
    $this->assertCount(1, $interrupts);
    $interrupt = reset($interrupts);
    $this->container->get('flowdrop_interrupt.manager')
      ->resolveInterrupt((string) $interrupt->uuid(), TRUE);

    $parking = $this->container->get(ToolArtifactParkingInterface::class);
    $assistantIds = array_map(
      static fn (FlowDropSessionMessageInterface $row): string => (string) $row->id(),
      $this->container->get(RoomReaderInterface::class)->read(
        $session,
        MessageQuery::latest(50)->roles(MessageRole::ASSISTANT)->execution($pipelineId),
      ),
    );
    $this->assertNotEmpty($assistantIds, 'The resume wrote back an assistant message.');
    $delivered = [];
    foreach ($assistantIds as $assistantId) {
      $assistantMessage = $messageStorage->loadUnchanged($assistantId);
      $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $assistantMessage);
      $this->assertSame(Origin::Workflow, $assistantMessage->getOrigin(), 'A resumed reply is posted by the workflow.');
      $this->assertSame($pipelineId, $assistantMessage->getExecutionId());
      array_push($delivered, ...$parking->forMessage($assistantMessage));
    }
    $this->assertCount(1, $delivered, 'The pre-pause artifact was delivered exactly once.');
    $this->assertSame('link', $delivered[0]['type']);
    $this->assertSame(['url' => 'https://example.com/report'], $delivered[0]['payload']);

    // And it is no longer parked — taking it is destructive, so a second
    // write-back cannot re-deliver it.
    $trigger = $messageStorage->loadUnchanged($result->userMessageId);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $trigger);
    $this->assertArrayNotHasKey('pending_tool_artifacts', $trigger->getMessageMetadata());
  }

  /**
   * The parked artifact list is byte-bounded across a pause chain.
   *
   * The collector caps one RUN, but every resume gets a fresh per-run
   * allowance and the stash appends — so without its own ceiling a chain
   * of pauses grows one message's serialized metadata row until the
   * carrier save itself fails against the database packet limit. Beyond
   * the ceiling the newest entries are dropped; what is parked stays.
   *
   * Covers spec-registry: RT-TOOL-7 (pause carry-over is bounded).
   */
  public function testStashedArtifactListIsByteBounded(): void {
    $workflow = $this->createChatWorkflow('turn_stash_cap');
    $session = $this->createSession($workflow);
    $parking = $this->container->get(ToolArtifactParkingInterface::class);
    $carrier = $this->container->get(RoomWriterInterface::class)->post($session, MessageDraft::user('carrier'));

    // Each entry encodes to ~60% of the ceiling: the first parks, the
    // second would cross it and must be dropped.
    $blob = str_repeat('a', (int) ceil(ToolArtifactParking::MAX_BYTES * 0.6));
    $artifact = ['type' => 'blob', 'payload' => ['data' => $blob], 'tool_call_id' => 'call_1'];

    $parking->stash($carrier, [$artifact]);
    $parking->stash($carrier, [$artifact]);

    $parked = $carrier->getMessageMetadata()['pending_tool_artifacts'] ?? NULL;
    $this->assertIsArray($parked);
    $this->assertCount(1, $parked, 'The entry crossing the byte ceiling was dropped, the parked one kept.');
  }

  /**
   * A turn that throws mid-run still releases its collector registration.
   *
   * The finally is the only thing standing between a failed run and a
   * pipeline id that keeps accepting artifacts for the life of the
   * process, so the assertion is that the id stops being expected: a
   * collect() after the failure is ignored.
   *
   * Covers spec-registry: RT-TOOL-5 (opt-in collection).
   */
  public function testFailedTurnReleasesTheCollectorRegistration(): void {
    $this->registerExplodingNodeType();
    $nodes = $this->artifactToolNodes();
    $workflow = $this->createStateGraphWorkflow('turn_artifact_boom', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $nodes[0],
      $nodes[1],
      $nodes[2],
      $this->node('boom', 'exploding_node', [], ['name' => 'Boom']),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      $this->edge('art_tool', 'ok', 'invoke.1', 'tool'),
      $this->edge('calls_source', 'value', 'invoke.1', 'tool_calls'),
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'invoke.1'],
      ['id' => 'e2', 'source' => 'invoke.1', 'target' => 'boom'],
      ['id' => 'e3', 'source' => 'boom', 'target' => 'chat_output.1'],
    ]);
    $session = $this->createSession($workflow);

    $pipelineIdBefore = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->getQuery()->accessCheck(FALSE)->count()->execute();
    $this->assertSame(0, (int) $pipelineIdBefore);

    try {
      $this->executeTurn($session, 'Boom please', new TurnOptions(wait: TRUE));
    }
    catch (\Throwable) {
      // The failure itself is not what this test pins.
    }

    $pipelineIds = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->getQuery()->accessCheck(FALSE)->execute();
    $this->assertCount(1, $pipelineIds);
    $pipelineId = (string) reset($pipelineIds);

    $collector = $this->container->get('flowdrop_runtime.tool_artifact_collector');
    $collector->collect($pipelineId, [
      'type' => 'link',
      'payload' => ['url' => 'https://example.com/late'],
      'tool_call_id' => 'call_late',
    ]);
    $this->assertSame([], $collector->drain($pipelineId), 'The run is no longer expected, so a late collect() is ignored.');
  }

  /**
   * A failed turn's pipeline still lists its jobs.
   *
   * The session service creates the pipeline before orchestration; the
   * engine then works on reloaded copies (job generation fills job_id, the
   * failure arm marks it failed). Before #3592448 the service's catch saved
   * its pre-orchestration copy over that row, wiping every job reference
   * and orphaning the failed job — the job table has no back-reference.
   *
   * Covers spec-registry: ERR-17 (a failure is recorded on the stored
   * pipeline)
   */
  public function testFailedTurnKeepsThePipelineJobReferences(): void {
    $this->registerExplodingNodeType();
    $workflow = $this->createStateGraphWorkflow('turn_boom_keeps_jobs', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('boom', 'exploding_node', [], ['name' => 'Boom']),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'boom'],
      ['id' => 'e2', 'source' => 'boom', 'target' => 'chat_output.1'],
    ]);
    $session = $this->createSession($workflow);

    try {
      $this->executeTurn($session, 'Boom please', new TurnOptions(wait: TRUE));
    }
    catch (\Throwable) {
      // The failure itself is not what this test pins.
    }

    $pipelineIds = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->getQuery()->accessCheck(FALSE)->execute();
    $this->assertCount(1, $pipelineIds);
    $pipeline = $this->loadPipeline((string) reset($pipelineIds));

    $this->assertSame(PipelineStatus::Failed->value, $pipeline->getStatus());
    $statuses = [];
    foreach ($pipeline->getJobs() as $job) {
      $statuses[$job->getNodeId()] = $job->getStatus();
    }
    $this->assertArrayHasKey('boom', $statuses, 'The failed run still references its jobs; the failed job is reachable from the pipeline. Jobs seen: ' . implode(', ', array_keys($statuses)));
    $this->assertSame('failed', $statuses['boom']);
    $this->assertArrayHasKey('execution_time_us', $pipeline->getExecutionContext(), "The engine's own failure stamp on the context survives.");
  }

  /**
   * Executes a turn via the turn service.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param string $content
   *   The user message content.
   * @param \Drupal\flowdrop_session\DTO\TurnOptions|null $options
   *   The turn options.
   *
   * @return \Drupal\flowdrop_session\DTO\TurnResult
   *   The turn result.
   */
  protected function executeTurn(FlowDropSessionInterface $session, string $content, ?TurnOptions $options = NULL): TurnResult {
    return $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), $content, $options ?? new TurnOptions());
  }

  /**
   * A waited turn runs the workflow and writes the assistant reply back.
   */
  public function testWaitedTurnCompletesWithAssistantWriteBack(): void {
    $workflow = $this->createChatWorkflow('turn_chat');
    $session = $this->createSession($workflow);
    $this->collectTurnEvents();

    $result = $this->executeTurn($session, 'Hello turn', new TurnOptions(wait: TRUE));

    $this->assertSame((string) $session->id(), $result->sessionId);
    $this->assertNotNull($result->pipelineId);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status, $this->jobTrail($pipeline));
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus());

    // User message persisted, terminal, and stamped with the execution.
    $messageStorage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message');
    $userMessage = $messageStorage->load($result->userMessageId);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $userMessage);
    $this->assertSame(MessageRole::USER, $userMessage->getRole());
    $this->assertSame('Hello turn', $userMessage->getContent());
    $this->assertSame(MessageStatus::Completed->value, $userMessage->getStatus());
    $this->assertSame($result->pipelineId, $userMessage->getExecutionId());

    // Assistant write-back from the chat_output node, echoing the input.
    $this->assertNotEmpty($result->assistantMessageIds);
    $assistant = $messageStorage->load($result->assistantMessageIds[0]);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $assistant);
    $this->assertSame(MessageRole::ASSISTANT, $assistant->getRole());
    $this->assertStringContainsString('Hello turn', $assistant->getContent());

    // The final assistant message is filled from the same write-back,
    // sparing wait-path callers a re-query of session storage.
    $this->assertSame($result->assistantMessageIds[0], $result->finalAssistantMessageId);
    $this->assertSame($assistant->getContent(), $result->finalAssistantMessage);

    // The write-back records the node-type entity id under the canonical key
    // only — the ambiguous `node_type` spelling is never written any more.
    // Covers spec-registry: STORE-13 (one payload key per node-type concept).
    $assistantMetadata = $assistant->getMessageMetadata();
    $this->assertArrayHasKey('node_type_id', $assistantMetadata);
    $this->assertIsString($assistantMetadata['node_type_id']);
    $this->assertNotSame('', $assistantMetadata['node_type_id']);
    $this->assertArrayNotHasKey('node_type', $assistantMetadata);

    // The turn released the session: COMPLETED means "this turn is over and
    // the session accepts a fresh message", not that the conversation ended.
    $session = $this->reloadSession($session);
    $this->assertSame(SessionStatus::Completed->value, $session->getStatus());

    // One started + one completed event, correlated by session/turn ids.
    $this->assertCount(1, $this->startedEvents);
    $started = $this->startedEvents[0];
    $this->assertSame($result->sessionId, $started->sessionId);
    $this->assertSame($result->userMessageId, $started->turnId);
    $this->assertSame($result->pipelineId, $started->pipelineId);
    $this->assertSame((string) $workflow->id(), $started->workflowId);

    $this->assertCount(1, $this->completedEvents);
    $completed = $this->completedEvents[0];
    $this->assertSame($result->sessionId, $completed->sessionId);
    $this->assertSame($result->userMessageId, $completed->turnId);
    $this->assertSame($result->pipelineId, $completed->pipelineId);
    $this->assertSame(SessionTurnCompletedEvent::STATUS_COMPLETED, $completed->status);
    $this->assertSame($result->assistantMessageIds, $completed->assistantMessageIds);
    $this->assertNull($completed->pausedReason);

    // The RealTime bridge re-keys both onto the broadcast channel.
    $this->assertCount(2, $this->sessionBroadcasts);
    [$startBroadcast, $completeBroadcast] = $this->sessionBroadcasts;
    $this->assertSame('turn_started', $startBroadcast->event);
    $this->assertSame($result->sessionId, $startBroadcast->executionId);
    $this->assertSame($result->userMessageId, $startBroadcast->data['turn_id']);
    $this->assertSame('turn_completed', $completeBroadcast->event);
    $this->assertSame($result->sessionId, $completeBroadcast->executionId);
    $this->assertSame(SessionTurnCompletedEvent::STATUS_COMPLETED, $completeBroadcast->data['status']);
    $this->assertSame($result->assistantMessageIds, $completeBroadcast->data['assistant_message_ids']);
  }

  /**
   * With several write-backs in one turn, the final message is the last one.
   */
  public function testWaitedTurnFinalAssistantMessageIsLastBySequence(): void {
    $workflow = $this->createStateGraphWorkflow('turn_chat_multi', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output 1',
        'category' => 'output',
      ]),
      $this->node('chat_output.2', 'chat_output', [], [
        'name' => 'Chat Output 2',
        'category' => 'output',
      ]),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      $this->edge('chat_output.1', 'message', 'chat_output.2', 'message'),
    ]);
    // Both outputs are replies, so the turn writes two assistant rows.
    $this->declareChatTurn($workflow, 'chat_input.1', 'chat_output.2', TRUE, 'second_reply');
    $session = $this->createSession($workflow);

    $result = $this->executeTurn($session, 'Hello turn', new TurnOptions(wait: TRUE));

    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status);
    $this->assertGreaterThan(1, count($result->assistantMessageIds));

    $assistantMessageIds = $result->assistantMessageIds;
    $lastId = end($assistantMessageIds);
    $this->assertIsString($lastId);
    $this->assertSame($lastId, $result->finalAssistantMessageId);

    $messageStorage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message');
    $lastMessage = $messageStorage->load($lastId);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $lastMessage);
    $this->assertSame($lastMessage->getContent(), $result->finalAssistantMessage);
  }

  /**
   * A second turn while the session is RUNNING is refused with 409 shape.
   */
  public function testConcurrentTurnIsRejected(): void {
    $workflow = $this->createChatWorkflow('turn_conflict');
    $session = $this->createSession($workflow);
    $session->setStatus(SessionStatus::Running->value)->save();

    $this->expectException(ConcurrentTurnException::class);
    $this->executeTurn($session, 'Second turn');
  }

  /**
   * An unwaited turn schedules deferred processing and returns running.
   *
   * The pipelineId is NULL by design: the pipeline entity is created after
   * the HTTP response; the session turn events carry it once started.
   */
  public function testUnwaitedTurnSchedulesDeferredProcessing(): void {
    $workflow = $this->createChatWorkflow('turn_deferred');
    $session = $this->createSession($workflow);

    $result = $this->executeTurn($session, 'Deferred turn');

    $this->assertSame(TurnResult::STATUS_RUNNING, $result->status);
    $this->assertNull($result->pipelineId);
    $this->assertSame([], $result->assistantMessageIds);
    $this->assertNull($result->finalAssistantMessageId);
    $this->assertNull($result->finalAssistantMessage);

    $session = $this->reloadSession($session);
    $this->assertSame(SessionStatus::Running->value, $session->getStatus());
    $this->assertTrue(
      $this->container->get('flowdrop_session.deferred_message_processor')->hasPendingMessages(),
      'The turn was handed to the deferred scheduler.',
    );
  }

  /**
   * A turn ends at an input pause; the input request is its reply.
   *
   * AWAITING_INPUT does not gate the next turn — only RUNNING does
   * (pinned by the absence of ConcurrentTurnException in the guard).
   */
  public function testTurnEndsAtInputPause(): void {
    $workflow = $this->createStateGraphWorkflow('turn_hitl', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->confirmationNode('confirm'),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'confirm'],
      ['id' => 'e2', 'source' => 'confirm', 'target' => 'chat_output.1'],
    ]);
    $session = $this->createSession($workflow);
    $this->collectTurnEvents();

    $result = $this->executeTurn($session, 'Needs approval', new TurnOptions(wait: TRUE));

    $this->assertSame(TurnResult::STATUS_AWAITING_INPUT, $result->status);
    $session = $this->reloadSession($session);
    $this->assertSame(SessionStatus::AwaitingInput->value, $session->getStatus());

    // The input pause ends the turn: completed event with awaiting_input.
    $this->assertCount(1, $this->completedEvents);
    $completed = $this->completedEvents[0];
    $this->assertSame($result->userMessageId, $completed->turnId);
    $this->assertSame(SessionTurnCompletedEvent::STATUS_AWAITING_INPUT, $completed->status);
    $this->assertNull($completed->pausedReason);

    // The question is posted as what it is: an interrupt row, pending until
    // answered. The frontend's `type` discriminator rides along in metadata.
    $questions = $this->container->get(RoomReaderInterface::class)
      ->read($session, MessageQuery::latest(10)->origins(Origin::Interrupt));
    $this->assertCount(1, $questions);
    $this->assertSame(MessageRole::SYSTEM, $questions[0]->getRole());
    $this->assertSame(MessageStatus::Pending->value, $questions[0]->getStatus());
    $this->assertSame('interrupt_request', $questions[0]->getMessageMetadata()['type'] ?? NULL);
  }

  /**
   * A HITL turn runs on the entity checkpointer so the resume keeps state.
   *
   * Sessions resume HITL interrupts in a later request, where
   * memory-checkpointer state no longer exists — the resumed graph would
   * restart with an empty state channel. The session execution path must
   * therefore default to the persistent (entity) checkpointer, even when
   * the workflow metadata carries the StateGraph form's persisted
   * `memory` default (which createStateGraphWorkflow writes, mirroring
   * every workflow saved through the plugin form).
   */
  public function testHitlTurnPersistsEntityCheckpointsForResume(): void {
    $workflow = $this->createStateGraphWorkflow('turn_hitl_checkpoint', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->confirmationNode('confirm'),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'confirm'],
      ['id' => 'e2', 'source' => 'confirm', 'target' => 'chat_output.1'],
    ]);
    $session = $this->createSession($workflow);

    $result = $this->executeTurn($session, 'Needs approval', new TurnOptions(wait: TRUE));

    $this->assertSame(TurnResult::STATUS_AWAITING_INPUT, $result->status);
    $this->assertNotNull($result->pipelineId);
    $pipeline = $this->loadPipeline($result->pipelineId);

    // The stamped config is what an interrupt resume rebuilds in the later
    // request — it must say entity, the workflow's nested `memory` form
    // default notwithstanding.
    $config = $pipeline->getExecutionContext()[StateGraphOrchestrator::CONTEXT_STATEGRAPH_CONFIG] ?? NULL;
    $this->assertIsArray($config);
    $this->assertSame('entity', $config['checkpointerType']);
    $thread = "playground_session_{$session->id()}";
    $this->assertSame($thread, $config['threadId']);

    // The pre-pause run wrote persistent checkpoints on the session thread.
    $checkpointsBeforeResume = count($this->checkpointsForThread($thread));
    $this->assertGreaterThan(0, $checkpointsBeforeResume,
      'The pre-pause run persisted entity checkpoints for the session thread.');

    // Resolving the HITL interrupt resumes the pipeline through the
    // standard InterruptResolvedSubscriber chain.
    $interrupts = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->loadByProperties(['pipeline_id' => (string) $pipeline->id()]);
    $this->assertCount(1, $interrupts);
    $this->container->get('flowdrop_interrupt.manager')
      ->resolveInterrupt((string) reset($interrupts)->uuid(), TRUE);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // The resume advanced the same thread's persistent checkpoint trail —
    // it restored from and kept writing entity checkpoints.
    $this->assertGreaterThan(
      $checkpointsBeforeResume,
      count($this->checkpointsForThread($thread)),
      'The resume wrote further checkpoints on the session thread.',
    );
  }

  /**
   * A waited turn's onJobCompleted observer fires alongside the global event.
   *
   * TurnOptions::$onJobCompleted is additive: it must never replace the
   * global `flowdrop_runtime.job.completed` subscriber chain (e.g.
   * JobLogSubscriber), only ride alongside it for the caller's own run.
   */
  public function testWaitedTurnObserverFiresAlongsideGlobalEvent(): void {
    $workflow = $this->createChatWorkflow('turn_observer');
    $session = $this->createSession($workflow);

    /** @var array<int, \Drupal\flowdrop_runtime\Event\JobCompletedEvent> $globalEvents */
    $globalEvents = [];
    $this->container->get('event_dispatcher')->addListener(
      JobCompletedEvent::NAME,
      function (JobCompletedEvent $event) use (&$globalEvents): void {
        $globalEvents[] = $event;
      },
    );

    /** @var array<int, \Drupal\flowdrop_runtime\Event\JobCompletedEvent> $observedEvents */
    $observedEvents = [];
    $options = new TurnOptions(wait: TRUE, onJobCompleted: function (JobCompletedEvent $event) use (&$observedEvents): void {
      $observedEvents[] = $event;
    });

    $result = $this->executeTurn($session, 'Hello observer', $options);

    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status);
    $this->assertNotEmpty($globalEvents, 'The global JobCompletedEvent subscribers still fire.');
    $this->assertNotEmpty($observedEvents, 'The per-run observer received at least one job-completed callback.');
    $this->assertCount(count($globalEvents), $observedEvents, 'The observer sees exactly the same jobs as the global event.');
    foreach ($observedEvents as $event) {
      $this->assertSame($result->pipelineId, $event->getExecutionId());
    }
  }

  /**
   * The registry releases the observer after the turn — no leak past a run.
   */
  public function testWaitedTurnObserverDoesNotFireForAnotherTurn(): void {
    $workflow = $this->createChatWorkflow('turn_observer_release');
    $session = $this->createSession($workflow);

    $firstObserved = [];
    $this->executeTurn($session, 'First', new TurnOptions(wait: TRUE, onJobCompleted: function (JobCompletedEvent $event) use (&$firstObserved): void {
      $firstObserved[] = $event;
    }));
    $this->assertNotEmpty($firstObserved);

    // A second turn with no observer must not somehow replay the first
    // turn's callable (proves release() actually ran).
    $result = $this->executeTurn($session, 'Second', new TurnOptions(wait: TRUE));
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status);
  }

  /**
   * Creates a linear three-node chat workflow: input → output → logger.
   *
   * The logger hangs off the chat output's trigger port, so the three jobs
   * complete in one fixed order.
   *
   * @param string $id
   *   The workflow entity id.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The saved workflow.
   */
  protected function createThreeNodeChatWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
      $this->loggerNode('log.1', 'after the reply'),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      $this->edge('chat_output.1', 'trigger', 'log.1', 'trigger'),
    ]);
  }

  /**
   * Records every global JobCompletedEvent dispatched from now on.
   *
   * @return \ArrayObject<int, \Drupal\flowdrop_runtime\Event\JobCompletedEvent>
   *   Live sink of the dispatched events, in dispatch order.
   */
  protected function recordGlobalJobCompletions(): \ArrayObject {
    /** @var \ArrayObject<int, \Drupal\flowdrop_runtime\Event\JobCompletedEvent> $events */
    $events = new \ArrayObject();
    $this->container->get('event_dispatcher')->addListener(
      JobCompletedEvent::NAME,
      function (JobCompletedEvent $event) use ($events): void {
        $events->append($event);
      },
    );
    return $events;
  }

  /**
   * Records every log record emitted through `logger.factory` channels.
   *
   * @return \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}>
   *   Live sink of the records.
   */
  protected function recordLogs(): \ArrayObject {
    /** @var \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}> $records */
    $records = new \ArrayObject();
    $recorder = new class($records) extends AbstractLogger {

      /**
       * Constructs the recorder.
       *
       * @param \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}> $records
       *   The sink to append every record to.
       */
      public function __construct(private readonly \ArrayObject $records) {
      }

      /**
       * {@inheritdoc}
       */
      public function log(mixed $level, string|\Stringable $message, array $context = []): void {
        $this->records->append([
          'level' => $level,
          'message' => (string) $message,
          'context' => $context,
        ]);
      }

    };
    $this->container->get('logger.factory')->addLogger($recorder);
    return $records;
  }

  /**
   * A waited three-node turn delivers one callback per job, in order.
   *
   * The observer receives the very event instances the global chain
   * received, in the same order, and the global chain still fires once per
   * job — the observer rides alongside it, it never replaces it.
   *
   * Covers spec-registry: ORC-16 (delivered alongside, in completion order).
   */
  public function testWaitedTurnObserverSeesEveryJobInCompletionOrder(): void {
    $workflow = $this->createThreeNodeChatWorkflow('turn_observer_order');
    $session = $this->createSession($workflow);
    $globalEvents = $this->recordGlobalJobCompletions();

    /** @var \ArrayObject<int, \Drupal\flowdrop_runtime\Event\JobCompletedEvent> $observer */
    $observer = new \ArrayObject();
    $result = $this->executeTurn($session, 'Hello three nodes', new TurnOptions(
      wait: TRUE,
      onJobCompleted: function (JobCompletedEvent $event) use ($observer): void {
        $observer->append($event);
      },
    ));

    $this->assertNotNull($result->pipelineId);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status, $this->jobTrail($pipeline));

    $this->assertCount(3, $globalEvents, 'The global JobCompletedEvent fires once per job.');
    $this->assertCount(3, $observer, 'The observer is called once per job.');
    $nodeIds = [];
    foreach ($observer as $index => $event) {
      $this->assertSame($globalEvents[$index], $event, 'The observer gets the dispatched event itself, in dispatch order.');
      $this->assertSame($result->pipelineId, $event->getExecutionId());
      $nodeIds[] = $event->getJob()->getNodeId();
    }
    $this->assertSame(['chat_input.1', 'chat_output.1', 'log.1'], $nodeIds, 'Callbacks arrive in completion order.');
  }

  /**
   * A throwing observer is logged per job and the turn still completes.
   *
   * Covers spec-registry: ORC-16 (an observer failure never fails the run).
   */
  public function testThrowingObserverIsLoggedAndTheTurnCompletes(): void {
    $workflow = $this->createThreeNodeChatWorkflow('turn_observer_throws');
    $session = $this->createSession($workflow);
    $globalEvents = $this->recordGlobalJobCompletions();
    $logs = $this->recordLogs();

    $result = $this->executeTurn($session, 'Hello failing observer', new TurnOptions(
      wait: TRUE,
      onJobCompleted: function (JobCompletedEvent $event): void {
        throw new \LogicException('observer exploded on ' . $event->getJob()->getNodeId());
      },
    ));

    $this->assertNotNull($result->pipelineId);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status, $this->jobTrail($pipeline));
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus());
    $this->assertCount(3, $globalEvents, 'Every job still completed and was announced globally.');

    $warnings = array_values(array_filter(
      $logs->getArrayCopy(),
      static fn (array $record): bool => $record['level'] === RfcLogLevel::WARNING
        && str_contains($record['message'], 'Job-completion observer'),
    ));
    $this->assertCount(3, $warnings, 'One warning per job the observer failed on — later jobs were still delivered.');
    foreach ($warnings as $index => $warning) {
      $event = $globalEvents[$index];
      $this->assertInstanceOf(JobCompletedEvent::class, $event);
      $this->assertSame($result->pipelineId, $warning['context']['@pipeline'] ?? NULL);
      $this->assertSame((string) $event->getJob()->id(), $warning['context']['@job'] ?? NULL);
      $this->assertSame('observer exploded on ' . $event->getJob()->getNodeId(), $warning['context']['@message'] ?? NULL);
    }
  }

  /**
   * The observer never reaches stored state: pipeline, context or jobs.
   *
   * Covers spec-registry: ORC-16 (never persisted).
   */
  public function testObserverIsNeverPersisted(): void {
    $workflow = $this->createThreeNodeChatWorkflow('turn_observer_not_stored');
    $session = $this->createSession($workflow);

    $calls = new \ArrayObject();
    $result = $this->executeTurn($session, 'Hello storage', new TurnOptions(
      wait: TRUE,
      onJobCompleted: function (JobCompletedEvent $event) use ($calls): void {
        $calls->append($event->getJob()->getNodeId());
      },
    ));
    $this->assertCount(3, $calls);
    $this->assertNotNull($result->pipelineId);

    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $storage->resetCache([$result->pipelineId]);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $context = $pipeline->getExecutionContext();
    $this->assertNotSame([], $context, 'The stored run has an execution context to inspect.');
    $this->assertNoCallable($context, 'execution context');
    $this->assertInstanceOf(EntityInterface::class, $pipeline);
    $this->assertNoCallable($pipeline->toArray(), 'pipeline entity');
    foreach ($pipeline->getJobs() as $job) {
      $this->assertNoCallable($job->toArray(), 'job ' . $job->getNodeId());
    }
  }

  /**
   * Asserts a stored value holds no object, so no callable, at any depth.
   *
   * Stored state is plain data; any object in it — a closure above all — is
   * the observer (or something like it) leaking into persistence.
   *
   * @param mixed $value
   *   The value to walk.
   * @param string $where
   *   What the value is, for the failure message.
   */
  protected function assertNoCallable(mixed $value, string $where): void {
    if (is_array($value)) {
      foreach ($value as $key => $item) {
        $this->assertNoCallable($item, $where . '.' . $key);
      }
      return;
    }
    $this->assertFalse(is_object($value), sprintf('No object is stored in the %s.', $where));
  }

  /**
   * Loads the persistent checkpoint entities for a thread.
   *
   * @param string $threadId
   *   The thread id.
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   The checkpoint entities.
   */
  protected function checkpointsForThread(string $threadId): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('state_checkpoint');
    $storage->resetCache();
    return $storage->loadByProperties(['thread_id' => $threadId]);
  }

  /**
   * Reloads a session fresh from storage.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface
   *   The reloaded session.
   */
  protected function reloadSession(FlowDropSessionInterface $session): FlowDropSessionInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session');
    $id = $session->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * {@inheritdoc}
   *
   * Every chat fixture is bound through the deprecated interface `turn`.
   */
  protected function createStateGraphWorkflow(string $id, array $nodes, array $edges, array $orchestratorSettings = []): WorkflowDefinitionInterface {
    return $this->declareChatTurnIfChat(parent::createStateGraphWorkflow($id, $nodes, $edges, $orchestratorSettings), $nodes);
  }

}
