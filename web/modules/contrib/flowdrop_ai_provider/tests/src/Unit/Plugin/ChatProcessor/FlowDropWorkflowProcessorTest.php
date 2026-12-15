<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Plugin\ChatProcessor;

use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\TempStore\PrivateTempStore;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\flowdrop_ai_provider\Plugin\ChatProcessor\FlowDropWorkflowProcessor;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Service\SessionTurnServiceInterface;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tests the session handling of the FlowDrop workflow chat processor.
 *
 * @coversDefaultClass \Drupal\flowdrop_ai_provider\Plugin\ChatProcessor\FlowDropWorkflowProcessor
 * @group flowdrop_ai_provider
 */
class FlowDropWorkflowProcessorTest extends TestCase {

  /**
   * The session repository.
   */
  protected RoomRepositoryInterface&MockObject $roomRepository;

  /**
   * The session message reader.
   */
  protected RoomReaderInterface&MockObject $roomReader;

  /**
   * The chat-turn service.
   */
  protected SessionTurnServiceInterface&MockObject $sessionTurnService;

  /**
   * The session entity the repository creates.
   */
  protected FlowDropSessionInterface&MockObject $session;

  /**
   * The processor under test.
   */
  protected FlowDropWorkflowProcessor $processor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $workflow = $this->createMock(FlowDropWorkflowInterface::class);
    $workflow->method('label')->willReturn('Support');

    $this->session = $this->createMock(FlowDropSessionInterface::class);
    $this->session->method('id')->willReturn(7);
    $this->session->method('getStatus')->willReturn(SessionStatus::Completed->value);

    $workflowStorage = $this->createMock(EntityStorageInterface::class);
    $workflowStorage->method('load')->with('support')->willReturn($workflow);
    $sessionStorage = $this->createMock(EntityStorageInterface::class);
    $sessionStorage->method('load')->with(7)->willReturn($this->session);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnMap([
      ['flowdrop_workflow', $workflowStorage],
      ['flowdrop_session', $sessionStorage],
    ]);

    $tempStoreFactory = $this->createMock(PrivateTempStoreFactory::class);
    $tempStoreFactory->method('get')->willReturn($this->createMock(PrivateTempStore::class));

    $this->roomRepository = $this->createMock(RoomRepositoryInterface::class);
    $this->roomReader = $this->createMock(RoomReaderInterface::class);
    $this->sessionTurnService = $this->createMock(SessionTurnServiceInterface::class);

    $this->processor = new FlowDropWorkflowProcessor(
      ['workflow_id' => 'support', 'remember_conversation' => FALSE],
      'flowdrop_workflow',
      [],
      $this->roomRepository,
      $this->roomReader,
      $this->sessionTurnService,
      $entityTypeManager,
      $tempStoreFactory,
      $this->createMock(InterruptManagerInterface::class),
      $this->createMock(UuidInterface::class),
    );
    $this->processor->setThreadId('thread-1');
    $this->processor->setInput(new ChatInput([new ChatMessage('user', 'Hello')]));
  }

  /**
   * Tests create() wires the session contracts, not the deprecated service.
   *
   * @covers ::create
   */
  public function testCreateUsesSessionContracts(): void {
    $requested = [];
    $container = $this->createMock(ContainerInterface::class);
    $container->method('get')->willReturnCallback(function (string $id) use (&$requested): object {
      $requested[] = $id;
      return match ($id) {
        RoomRepositoryInterface::class => $this->roomRepository,
        RoomReaderInterface::class => $this->roomReader,
        'flowdrop_session.turn_service' => $this->sessionTurnService,
        'entity_type.manager' => $this->createMock(EntityTypeManagerInterface::class),
        'tempstore.private' => $this->createMock(PrivateTempStoreFactory::class),
        'flowdrop_interrupt.manager' => $this->createMock(InterruptManagerInterface::class),
        'uuid' => $this->createMock(UuidInterface::class),
        default => throw new \InvalidArgumentException("Unexpected service: $id"),
      };
    });

    FlowDropWorkflowProcessor::create($container, [], 'flowdrop_workflow', []);

    $this->assertContains(RoomRepositoryInterface::class, $requested);
    $this->assertContains(RoomReaderInterface::class, $requested);
    $this->assertNotContains('flowdrop_session.service', $requested);
  }

  /**
   * Tests a new thread creates a session through the repository.
   *
   * @covers ::doExecute
   */
  public function testNewThreadCreatesSession(): void {
    $this->roomRepository->expects($this->once())
      ->method('create')
      ->with($this->callback(fn (RoomSpec $spec): bool => $spec->getName() === 'ChatProcessor: Support'))
      ->willReturn($this->session);
    $this->sessionTurnService->method('executeTurn')
      ->willReturn(new TurnResult('7', '1', NULL, TurnResult::STATUS_COMPLETED));
    $this->roomReader->method('read')->willReturn([]);

    $this->processor->doExecute();
  }

  /**
   * Tests the reply is the newest assistant message read from the session.
   *
   * @covers ::doExecute
   * @covers ::buildChatOutputFromSession
   */
  public function testReplyReadsNewestAssistantMessages(): void {
    $this->roomRepository->method('create')->willReturn($this->session);
    $this->sessionTurnService->method('executeTurn')
      ->willReturn(new TurnResult('7', '1', NULL, TurnResult::STATUS_COMPLETED));

    $this->roomReader->expects($this->once())
      ->method('read')
      ->with(
        $this->identicalTo($this->session),
        $this->callback(fn (MessageQuery $query): bool => $query->takesNewest() && $query->getRoles() === ['assistant']),
      )
      ->willReturn([
        $this->message('assistant', 'First'),
        $this->message('assistant', 'Second'),
      ]);

    $output = $this->processor->doExecute();

    $this->assertSame('Second', $output->getNormalized()->getText());
  }

  /**
   * Creates a session message mock.
   *
   * @param string $role
   *   The message role.
   * @param string $content
   *   The message content.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The message.
   */
  protected function message(string $role, string $content): FlowDropSessionMessageInterface {
    $message = $this->createMock(FlowDropSessionMessageInterface::class);
    $message->method('getRole')->willReturn($role);
    $message->method('getContent')->willReturn($content);
    return $message;
  }

}
