<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\State\StateInterface;
use Drupal\flowdrop\Service\EntitySerializer;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Service\MessageProcessorInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionService;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests the WorkflowExecutionService.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[CoversClass(WorkflowExecutionService::class)]
class WorkflowExecutionServiceTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The workflow execution service under test.
   *
   * @var \Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionService
   */
  private WorkflowExecutionService $service;

  /**
   * The entity type manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeManagerInterface>
   */
  private $entityTypeManager;

  /**
   * The room repository mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_session\Room\RoomRepositoryInterface>
   */
  private $roomRepository;

  /**
   * The room writer mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_session\Room\RoomWriterInterface>
   */
  private $roomWriter;

  /**
   * The entity serializer mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\Service\EntitySerializer>
   */
  private $entitySerializer;

  /**
   * The message processor mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_session\Service\MessageProcessorInterface>
   */
  private $messageProcessor;

  /**
   * The state service mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\State\StateInterface>
   */
  private $state;

  /**
   * The queue mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Queue\QueueInterface>
   */
  private $queue;

  /**
   * The logger mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * The session storage mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private $sessionStorage;

  /**
   * The message storage mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private $messageStorage;

  /**
   * The pipeline storage mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private $pipelineStorage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $this->roomRepository = $this->prophesize(RoomRepositoryInterface::class);
    $this->roomWriter = $this->prophesize(RoomWriterInterface::class);
    $this->entitySerializer = $this->prophesize(EntitySerializer::class);
    $this->messageProcessor = $this->prophesize(MessageProcessorInterface::class);
    $this->state = $this->prophesize(StateInterface::class);
    $this->queue = $this->prophesize(QueueInterface::class);
    $this->logger = $this->prophesize(LoggerInterface::class);

    $queueFactory = $this->prophesize(QueueFactory::class);
    $queueFactory->get('workflow_executor_queue')->willReturn($this->queue->reveal());

    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get('workflow_executor')->willReturn($this->logger->reveal());

    $this->sessionStorage = $this->prophesize(EntityStorageInterface::class);
    $this->messageStorage = $this->prophesize(EntityStorageInterface::class);
    $this->pipelineStorage = $this->prophesize(EntityStorageInterface::class);

    // Default: pipeline lookups by id return NULL; sub-pipeline discovery
    // returns an empty query result. Individual tests can override.
    $this->pipelineStorage->load(Argument::any())->willReturn(NULL);
    $pipelineQuery = $this->prophesize(QueryInterface::class);
    $pipelineQuery->accessCheck(Argument::any())->willReturn($pipelineQuery->reveal());
    $pipelineQuery->condition(Argument::cetera())->willReturn($pipelineQuery->reveal());
    $pipelineQuery->sort(Argument::cetera())->willReturn($pipelineQuery->reveal());
    $pipelineQuery->range(Argument::cetera())->willReturn($pipelineQuery->reveal());
    $pipelineQuery->execute()->willReturn([]);
    $this->pipelineStorage->getQuery()->willReturn($pipelineQuery->reveal());

    $this->entityTypeManager->getStorage('flowdrop_session')
      ->willReturn($this->sessionStorage->reveal());
    $this->entityTypeManager->getStorage('flowdrop_session_message')
      ->willReturn($this->messageStorage->reveal());
    $this->entityTypeManager->getStorage('flowdrop_pipeline')
      ->willReturn($this->pipelineStorage->reveal());

    $this->service = new WorkflowExecutionService(
      $this->entityTypeManager->reveal(),
      $this->roomWriter->reveal(),
      $this->entitySerializer->reveal(),
      $this->messageProcessor->reveal(),
      $this->state->reveal(),
      $queueFactory->reveal(),
      $loggerFactory->reveal(),
      roomRepository: $this->roomRepository->reveal(),
    );
  }

  /**
   * Tests execute().
   */
  public function testExecuteMaxDepthExceededReturnsFailure(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf_deep');

    $result = $this->service->execute(
      $workflow->reveal(),
      [],
      WorkflowExecutionMode::Job,
      300,
      2000,
      ['execution_depth' => 5],
    );

    $this->assertEquals(WorkflowExecutionStatus::Failed, $result->getStatus());
    $this->assertStringContainsString('Maximum execution depth', $result->getErrorMessage());
  }

  /**
   * Tests execute().
   */
  public function testExecuteCircularReferenceDetected(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf_a');

    $result = $this->service->execute(
      $workflow->reveal(),
      [],
      WorkflowExecutionMode::Job,
      300,
      2000,
      ['workflow_chain' => ['wf_b', 'wf_a']],
    );

    $this->assertEquals(WorkflowExecutionStatus::Failed, $result->getStatus());
    $this->assertStringContainsString('Circular workflow reference', $result->getErrorMessage());
  }

  /**
   * Tests execute().
   */
  public function testExecuteFireAndForgetQueuesAndReturnsPending(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');

    $this->queue->createItem(Argument::type('array'))->shouldBeCalled();

    $result = $this->service->execute(
      $workflow->reveal(),
      ['key' => 'value'],
      WorkflowExecutionMode::JobFireForget,
    );

    $this->assertEquals(WorkflowExecutionStatus::Pending, $result->getStatus());
    $this->assertStringStartsWith('queued_', $result->getSessionId());
  }

  /**
   * Tests execute().
   */
  public function testExecuteJobModeSessionCreationFailure(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->label()->willReturn('My Workflow');

    $this->roomRepository->create(Argument::cetera())
      ->willThrow(new \RuntimeException('DB error'));

    $result = $this->service->execute(
      $workflow->reveal(),
      [],
      WorkflowExecutionMode::Job,
    );

    $this->assertEquals(WorkflowExecutionStatus::Failed, $result->getStatus());
    $this->assertStringContainsString('Failed to create', $result->getErrorMessage());
  }

  /**
   * Tests execute().
   */
  public function testExecuteJobAsyncReturnsPendingWithSessionId(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->label()->willReturn('My Workflow');

    $session = $this->createMockSession('42', 'idle');
    $this->roomRepository->create(Argument::cetera())->willReturn($session->reveal());

    // Message creation.
    $message = $this->createMockMessage();
    $this->roomWriter->post(Argument::cetera())->willReturn($message->reveal());

    $result = $this->service->execute(
      $workflow->reveal(),
      [],
      WorkflowExecutionMode::JobAsync,
    );

    $this->assertEquals(WorkflowExecutionStatus::Pending, $result->getStatus());
    $this->assertEquals('42', $result->getSessionId());
  }

  /**
   * Tests execute().
   */
  public function testExecuteJobModeSuccessfulSynchronous(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->label()->willReturn('My Workflow');

    $session = $this->createMockSession('42', 'idle');
    $this->roomRepository->create(Argument::cetera())->willReturn($session->reveal());

    $message = $this->createMockMessage();
    $this->roomWriter->post(Argument::cetera())->willReturn($message->reveal());

    $this->messageProcessor->processMessage(Argument::any())->shouldBeCalled();

    // After processing, reload session.
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    // No assistant messages.
    $this->messageStorage->loadByProperties(Argument::any())->willReturn([]);

    $result = $this->service->execute(
      $workflow->reveal(),
      [],
      WorkflowExecutionMode::Job,
    );

    $this->assertEquals(WorkflowExecutionStatus::Completed, $result->getStatus());
    $this->assertEquals('42', $result->getSessionId());
  }

  /**
   * Tests execute().
   */
  public function testExecuteJobModeMessageProcessingException(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->label()->willReturn('My Workflow');

    $session = $this->createMockSession('42', 'idle');
    $this->roomRepository->create(Argument::cetera())->willReturn($session->reveal());

    $message = $this->createMockMessage();
    $this->roomWriter->post(Argument::cetera())->willReturn($message->reveal());

    $this->messageProcessor->processMessage(Argument::any())
      ->willThrow(new \RuntimeException('Processing failed'));

    $result = $this->service->execute(
      $workflow->reveal(),
      [],
      WorkflowExecutionMode::Job,
    );

    $this->assertEquals(WorkflowExecutionStatus::Failed, $result->getStatus());
    $this->assertStringContainsString('Processing failed', $result->getErrorMessage());
  }

  /**
   * Tests execute().
   */
  public function testExecuteJobModeSessionFailedAfterProcessing(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->label()->willReturn('My Workflow');

    $session = $this->createMockSession('42', 'idle');
    $this->roomRepository->create(Argument::cetera())->willReturn($session->reveal());

    $message = $this->createMockMessage();
    $this->roomWriter->post(Argument::cetera())->willReturn($message->reveal());

    $this->messageProcessor->processMessage(Argument::any())->shouldBeCalled();

    // After processing, session is in failed state.
    $failedSession = $this->createMockSession('42', 'failed');
    $this->sessionStorage->load('42')->willReturn($failedSession->reveal());

    $result = $this->service->execute(
      $workflow->reveal(),
      [],
      WorkflowExecutionMode::Job,
    );

    $this->assertEquals(WorkflowExecutionStatus::Failed, $result->getStatus());
  }

  /**
   * Tests getResults().
   */
  public function testGetResultsNoWaitSessionNotFound(): void {
    $this->sessionStorage->load('99')->willReturn(NULL);

    $result = $this->service->getResults('99', FALSE);

    $this->assertEquals(WorkflowExecutionStatus::Failed, $result->getStatus());
    $this->assertStringContainsString('Session not found', $result->getErrorMessage());
  }

  /**
   * Tests getResults().
   */
  public function testGetResultsNoWaitRunning(): void {
    $session = $this->createMockSession('42', 'running');
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    $result = $this->service->getResults('42', FALSE);

    $this->assertEquals(WorkflowExecutionStatus::Running, $result->getStatus());
  }

  /**
   * Tests isComplete().
   */
  public function testIsCompleteReturnsTrueForCompleted(): void {
    $session = $this->createMockSession('42', 'idle');
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    $this->assertTrue($this->service->isComplete('42'));
  }

  /**
   * Tests isComplete().
   */
  public function testIsCompleteReturnsTrueForFailed(): void {
    $session = $this->createMockSession('42', 'failed');
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    $this->assertTrue($this->service->isComplete('42'));
  }

  /**
   * Tests isComplete().
   */
  public function testIsCompleteReturnsFalseForRunning(): void {
    $session = $this->createMockSession('42', 'running');
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    $this->assertFalse($this->service->isComplete('42'));
  }

  /**
   * Tests isComplete().
   */
  public function testIsCompleteReturnsFalseForMissingSession(): void {
    $this->sessionStorage->load('99')->willReturn(NULL);

    $this->assertFalse($this->service->isComplete('99'));
  }

  /**
   * Tests getStatus().
   */
  public function testGetStatusReturnsFailedForMissingSession(): void {
    $this->sessionStorage->load('99')->willReturn(NULL);

    $this->assertEquals(WorkflowExecutionStatus::Failed, $this->service->getStatus('99'));
  }

  /**
   * Tests getStatus().
   */
  public function testGetStatusMapsIdleToCompleted(): void {
    $session = $this->createMockSession('42', 'idle');
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    $this->assertEquals(WorkflowExecutionStatus::Completed, $this->service->getStatus('42'));
  }

  /**
   * Tests getStatus().
   */
  public function testGetStatusMapsRunningToRunning(): void {
    $session = $this->createMockSession('42', 'running');
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    $this->assertEquals(WorkflowExecutionStatus::Running, $this->service->getStatus('42'));
  }

  /**
   * Tests getStatus().
   */
  public function testGetStatusMapsAwaitingInputToPaused(): void {
    $session = $this->createMockSession('42', SessionStatus::AwaitingInput->value);
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    $this->assertEquals(WorkflowExecutionStatus::Paused, $this->service->getStatus('42'));
  }

  /**
   * Tests getStatus().
   */
  public function testGetStatusMapsUnknownToPending(): void {
    $session = $this->createMockSession('42', 'some_unknown_status');
    $this->sessionStorage->load('42')->willReturn($session->reveal());

    $this->assertEquals(WorkflowExecutionStatus::Pending, $this->service->getStatus('42'));
  }

  /**
   * Tests execute().
   */
  public function testExecuteDepthOneWithEmptyParentContext(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->label()->willReturn('Test');

    $session = $this->createMockSession('1', 'idle');
    $this->roomRepository->create(Argument::cetera())->willReturn($session->reveal());

    $message = $this->createMockMessage();
    $this->roomWriter->post(Argument::cetera())->willReturn($message->reveal());

    $this->messageProcessor->processMessage(Argument::any())->shouldBeCalled();
    $this->sessionStorage->load('1')->willReturn($session->reveal());
    $this->messageStorage->loadByProperties(Argument::any())->willReturn([]);

    // Empty parent context should work (depth becomes 1).
    $result = $this->service->execute($workflow->reveal());

    $this->assertEquals(WorkflowExecutionStatus::Completed, $result->getStatus());
  }

  /**
   * A shared child runs in the parent's session and writes no trigger row.
   *
   * The outcome is the child pipeline's status, not a message's.
   *
   * Covers spec-registry: MAN-25.
   *
   * @param string $pipelineStatus
   *   The child pipeline's stored status.
   * @param \Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus $expected
   *   The reported status.
   */
  #[DataProvider('sharedOutcomes')]
  public function testSharedChildRunsWithoutTriggerRow(string $pipelineStatus, WorkflowExecutionStatus $expected): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('child');
    $workflow->label()->willReturn('Child');

    $parentRoom = $this->createMockSession('7', 'running');
    $this->sessionStorage->load('7')->willReturn($parentRoom->reveal());
    $this->roomRepository->create(Argument::cetera())->shouldNotBeCalled();
    $this->roomWriter->post(Argument::cetera())->shouldNotBeCalled();
    $this->messageProcessor->processMessage(Argument::any())->shouldNotBeCalled();

    $parentContext = ['session_id' => '7', 'share_session' => TRUE, 'parent_pipeline_id' => '10'];
    $this->messageProcessor->runNested($parentRoom->reveal(), $workflow->reveal(), ['n' => ['v' => 1]], Argument::that(
      static fn (array $context): bool => ($context['parent_pipeline_id'] ?? NULL) === '10',
    ), NULL)->willReturn('11')->shouldBeCalledOnce();

    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->getStatus()->willReturn($pipelineStatus);
    $pipeline->getJobsByStatus(Argument::any())->willReturn([]);
    $this->pipelineStorage->loadUnchanged('11')->willReturn($pipeline->reveal());
    $this->pipelineStorage->load('11')->willReturn($pipeline->reveal());
    $this->messageStorage->loadByProperties(Argument::any())->willReturn([]);

    $result = $this->service->execute($workflow->reveal(), ['n' => ['v' => 1]], WorkflowExecutionMode::Job, 300, 2000, $parentContext);

    $this->assertSame($expected, $result->getStatus());
    $this->assertSame('7', $result->getSessionId());
    if ($expected !== WorkflowExecutionStatus::Failed) {
      $this->assertSame('11', $result->getPipelineId());
    }
  }

  /**
   * Cases for testSharedChildRunsWithoutTriggerRow().
   *
   * @return array<string, array{0: string, 1: \Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus}>
   *   The cases.
   */
  public static function sharedOutcomes(): array {
    return [
      'completed' => ['completed', WorkflowExecutionStatus::Completed],
      'paused' => ['paused', WorkflowExecutionStatus::Paused],
      'failed' => ['failed', WorkflowExecutionStatus::Failed],
      'cancelled' => ['cancelled', WorkflowExecutionStatus::Failed],
    ];
  }

  /**
   * A child that does not share gets a session of its own.
   *
   * Covers spec-registry: MAN-25.
   */
  public function testUnsharedChildGetsItsOwnSession(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('child');
    $workflow->label()->willReturn('Child');

    $this->sessionStorage->load('7')->shouldNotBeCalled();
    $ownRoom = $this->createMockSession('8', 'completed');
    $this->roomRepository->create(Argument::cetera())->willReturn($ownRoom->reveal())->shouldBeCalledOnce();
    $message = $this->createMockMessage();
    $this->roomWriter->post($ownRoom->reveal(), Argument::any())->willReturn($message->reveal())->shouldBeCalledOnce();
    $this->messageProcessor->runNested(Argument::cetera())->shouldNotBeCalled();
    $this->messageProcessor->executeWorkflowOnSession($message->reveal(), $ownRoom->reveal(), $workflow->reveal(), FALSE, Argument::type('array'))->shouldBeCalledOnce();
    $this->sessionStorage->load('8')->willReturn($ownRoom->reveal());
    $this->messageStorage->loadByProperties(Argument::any())->willReturn([]);

    $result = $this->service->execute($workflow->reveal(), [], WorkflowExecutionMode::Job, 300, 2000, [
      'session_id' => '7',
      'share_session' => FALSE,
    ]);

    $this->assertSame(WorkflowExecutionStatus::Completed, $result->getStatus());
    $this->assertSame('8', $result->getSessionId());
  }

  /**
   * Creates a mock session with the given ID and status.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_session\Entity\FlowDropSessionInterface>
   *   The mock session.
   */
  private function createMockSession(string $id, string $status) {
    $session = $this->prophesize(FlowDropSessionInterface::class);
    $session->id()->willReturn($id);
    $session->getStatus()->willReturn($status);
    // Sub-pipeline discovery probes this after processMessage; default to
    // empty so single-pipeline tests don't have to stub it themselves.
    $session->getCurrentPipelineId()->willReturn(NULL);
    // The trigger row carries the owner's name; no owner, no name.
    $session->getOwner()->willReturn(NULL);
    return $session;
  }

  /**
   * Creates a mock session message.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   The mock message.
   */
  private function createMockMessage() {
    $message = $this->prophesize(FlowDropSessionMessageInterface::class);
    // Trigger-message creation routes through the room writer, so the
    // entity itself is not mutated directly here — the writer call
    // returns this prebuilt mock and the test inspects it later via
    // getExecutionId() during sub-pipeline resolution.
    $message->getExecutionId()->willReturn(NULL);
    return $message;
  }

}
