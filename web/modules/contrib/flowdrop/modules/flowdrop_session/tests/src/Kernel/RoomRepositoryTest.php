<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomCriteria;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepository;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the room repository: create, load, find, count, delete.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(RoomRepository::class)]
#[CoversClass(RoomSpec::class)]
#[CoversClass(RoomCriteria::class)]
class RoomRepositoryTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The repository under test.
   */
  private RoomRepositoryInterface $repository;

  /**
   * The workflow rooms are created for.
   */
  private WorkflowDefinitionInterface $workflow;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->createUser();
    $this->setCurrentUser($this->createUser(['view own flowdrop_session'], 'owner_a'));
    $this->workflow = $this->createWorkflow('room_repository', [], []);

    $repository = $this->container->get(RoomRepositoryInterface::class);
    $this->assertInstanceOf(RoomRepository::class, $repository);
    $this->repository = $repository;
  }

  /**
   * A room is created idle, named after the workflow unless named.
   */
  public function testCreateAppliesTheSpec(): void {
    $plain = $this->repository->create(RoomSpec::forWorkflow($this->workflow));
    $this->assertSame((string) $this->workflow->id(), $plain->getWorkflowId());
    $this->assertSame((string) $this->workflow->label(), $plain->getName());
    $this->assertSame(SessionStatus::Idle->value, $plain->getStatus());
    $this->assertSame((int) $this->container->get('current_user')->id(), (int) $plain->getOwnerId(), 'The acting user owns a room the spec gives no owner.');
    $this->assertSame([], $plain->getMetadata());
    $this->assertSame('sync', $plain->getExecutionMode());

    $other = $this->createUser([], 'owner_b');
    $full = $this->repository->create(RoomSpec::forWorkflow($this->workflow)
      ->named('Support')
      ->ownedBy((int) $other->id())
      ->meta(['nested' => ['a' => 1]])
      ->executionMode('async')
      ->orchestratorSettings(['timeout' => 30]));
    $reloaded = $this->repository->load((string) $full->id());
    $this->assertNotNull($reloaded);
    $this->assertSame('Support', $reloaded->getName());
    $this->assertSame((int) $other->id(), (int) $reloaded->getOwnerId());
    $this->assertSame(['nested' => ['a' => 1]], $reloaded->getMetadata(), 'Metadata is stored as JSON, not as the string "Array".');
    $this->assertSame('async', $reloaded->getExecutionMode());
    $this->assertSame(['timeout' => 30], $reloaded->getOrchestratorSettings());

    $byUuid = $this->repository->loadByUuid((string) $full->uuid());
    $this->assertNotNull($byUuid);
    $this->assertSame((string) $full->id(), (string) $byUuid->id());
    $this->assertNull($this->repository->loadByUuid(''));
    $this->assertNull($this->repository->load(99999));
  }

  /**
   * A spec refuses an execution mode the field does not allow.
   */
  public function testSpecRefusesUnknownExecutionMode(): void {
    $this->expectException(\InvalidArgumentException::class);
    RoomSpec::forWorkflow($this->workflow)->executionMode('later');
  }

  /**
   * Find pages newest first, narrows, and honours "view own"; count agrees.
   */
  public function testFindAndCount(): void {
    $first = $this->repository->create(RoomSpec::forWorkflow($this->workflow)->named('first'));
    $second = $this->repository->create(RoomSpec::forWorkflow($this->workflow)->named('second'));
    $third = $this->repository->create(RoomSpec::forWorkflow($this->workflow)->named('third'));
    $second->setStatus(SessionStatus::Running->value)->save();
    // Someone else's room: invisible to a "view own" viewer.
    $stranger = $this->createUser([], 'stranger');
    $this->repository->create(RoomSpec::forWorkflow($this->workflow)->named('theirs')->ownedBy((int) $stranger->id()));
    $elsewhere = $this->createWorkflow('room_repository_other', [], []);
    $this->repository->create(RoomSpec::forWorkflow($elsewhere)->named('elsewhere'));

    $criteria = RoomCriteria::forWorkflow((string) $this->workflow->id());
    $this->assertSame(['third', 'second', 'first'], $this->names($this->repository->find($criteria)));
    $this->assertSame(3, $this->repository->count($criteria));
    $this->assertSame(['second'], $this->names($this->repository->find($criteria->range(1, 1))));
    $this->assertSame(3, $this->repository->count($criteria->range(1, 1)), 'count() ignores the page.');
    $this->assertSame(['second'], $this->names($this->repository->find($criteria->withStatus(SessionStatus::Running->value))));
    $pair = $criteria->withIds([(int) $first->id(), (int) $third->id()]);
    $this->assertSame(['third', 'first'], $this->names($this->repository->find($pair)));
    $this->assertSame([], $this->repository->find($criteria->withIds([])), 'An empty id list matches nothing, never everything.');
    $this->assertSame(0, $this->repository->count($criteria->withIds([])));
    $this->assertSame(['third', 'second', 'first'], $this->names($this->repository->find($criteria->ownedBy((int) $this->container->get('current_user')->id()))));
    $this->assertSame(4, $this->repository->count(RoomCriteria::all()));
  }

  /**
   * Criteria refuse a page out of range.
   */
  public function testCriteriaRefuseAnUnboundedPage(): void {
    $this->expectException(\InvalidArgumentException::class);
    RoomCriteria::all()->range(RoomCriteria::MAX_LIMIT + 1);
  }

  /**
   * Deleting a room deletes every message in it, in chunks.
   */
  public function testDeleteTakesTheMessagesWithIt(): void {
    $room = $this->repository->create(RoomSpec::forWorkflow($this->workflow));
    $keep = $this->repository->create(RoomSpec::forWorkflow($this->workflow));
    $writer = $this->container->get(RoomWriterInterface::class);
    // More than one delete chunk.
    for ($i = 0; $i < 205; $i++) {
      $writer->post($room, MessageDraft::log("row {$i}"));
    }
    $writer->post($keep, MessageDraft::user('stays'));
    $roomId = (string) $room->id();

    $this->repository->delete($room);

    $this->assertNull($this->repository->load($roomId));
    $remaining = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message')
      ->getQuery()->accessCheck(FALSE)->condition('session_id', $roomId)->count()->execute();
    $this->assertSame(0, (int) $remaining);
    $this->assertSame(1, $this->container->get(RoomReaderInterface::class)->count($keep, MessageQuery::latest(1)));
  }

  /**
   * The names of the given rooms, in returned order.
   *
   * @param list<\Drupal\flowdrop_session\Entity\FlowDropSessionInterface> $rooms
   *   The rooms.
   *
   * @return list<string>
   *   Their names.
   */
  private function names(array $rooms): array {
    return array_map(static fn ($room): string => $room->getName(), $rooms);
  }

}
