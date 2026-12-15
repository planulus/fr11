<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Service\SessionExecutionService;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Covers the hierarchy-building logic in SessionExecutionService.
 *
 * The construction site is private but produces the single piece of new
 * state introduced by 1.13.0 annotation threading — the hierarchy trail
 * that the playground UI renders as a chevron-separated chip strip. Tests
 * exercise it via reflection rather than spinning up the full orchestrator
 * stack because the surrounding flow already has integration coverage.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(SessionExecutionService::class)]
class SessionExecutionServiceHierarchyTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The service under test.
   */
  private SessionExecutionService $service;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $loggerChannel = $this->prophesize(LoggerChannelInterface::class);
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get('flowdrop_session')->willReturn($loggerChannel->reveal());

    $orchestratorHelper = $this->prophesize(OrchestratorHelperInterface::class);
    $orchestratorHelper->isStateGraph(Argument::any())->willReturn(FALSE);

    $this->service = new SessionExecutionService(
      $this->prophesize(EntityTypeManagerInterface::class)->reveal(),
      $loggerFactory->reveal(),
      $orchestratorHelper->reveal(),
      $this->prophesize(RoomWriterInterface::class)->reveal(),
      $this->prophesize(PipelineStorageRegistryInterface::class)->reveal(),
      $this->prophesize(TimeInterface::class)->reveal(),
      $this->prophesize(EventDispatcherInterface::class)->reveal(),
    );
  }

  /**
   * Builds a stub workflow with the given id and label.
   */
  private function stubWorkflow(string $id, ?string $label): FlowDropWorkflowInterface {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn($id);
    $workflow->label()->willReturn($label);
    return $workflow->reveal();
  }

  /**
   * Invokes the private buildHierarchy helper.
   *
   * @param array<string, mixed> $parentContext
   *   Inherited execution context.
   * @param \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $workflow
   *   The workflow to append.
   *
   * @return array<int, array{id: string, label: string, icon?: string}>
   *   The combined trail.
   */
  private function invokeBuildHierarchy(array $parentContext, FlowDropWorkflowInterface $workflow): array {
    $ref = new \ReflectionMethod(SessionExecutionService::class, 'buildHierarchy');
    // Reflection erases the declared return type; this restates
    // buildHierarchy()'s own @return.
    /** @var array<int, array{id: string, label: string, icon?: string}> $trail */
    $trail = $ref->invoke($this->service, $parentContext, $workflow);
    return $trail;
  }

  /**
   * Top-level invocation seeds the trail with one entry for this workflow.
   */
  public function testTopLevelSeedsSingleCrumb(): void {
    $workflow = $this->stubWorkflow('calc_user', 'Calculator User');

    $trail = $this->invokeBuildHierarchy([], $workflow);

    $this->assertSame([
      ['id' => 'wf:calc_user', 'label' => 'Calculator User'],
    ], $trail);
  }

  /**
   * A sub-workflow appends itself to the inherited parent trail.
   */
  public function testSubWorkflowAppendsToInheritedTrail(): void {
    $parent = [
      'hierarchy' => [
        ['id' => 'wf:calc_user', 'label' => 'Calculator User'],
      ],
    ];
    $workflow = $this->stubWorkflow('calculator', 'Calculator');

    $trail = $this->invokeBuildHierarchy($parent, $workflow);

    $this->assertSame([
      ['id' => 'wf:calc_user', 'label' => 'Calculator User'],
      ['id' => 'wf:calculator', 'label' => 'Calculator'],
    ], $trail);
  }

  /**
   * Three-deep nesting preserves the full trail.
   */
  public function testThreeDeepNesting(): void {
    $parent = [
      'hierarchy' => [
        ['id' => 'wf:a', 'label' => 'A'],
        ['id' => 'wf:b', 'label' => 'B', 'icon' => 'mdi:cog'],
      ],
    ];
    $workflow = $this->stubWorkflow('c', 'C');

    $trail = $this->invokeBuildHierarchy($parent, $workflow);

    $this->assertSame([
      ['id' => 'wf:a', 'label' => 'A'],
      ['id' => 'wf:b', 'label' => 'B', 'icon' => 'mdi:cog'],
      ['id' => 'wf:c', 'label' => 'C'],
    ], $trail);
  }

  /**
   * Malformed inherited items are dropped; the current workflow is still added.
   */
  public function testMalformedInheritedItemsAreDropped(): void {
    $parent = [
      'hierarchy' => [
        // Valid.
        ['id' => 'wf:ok', 'label' => 'Valid'],
        // Missing label — dropped.
        ['id' => 'wf:bad'],
        // Non-array — dropped.
        'string',
      ],
    ];
    $workflow = $this->stubWorkflow('current', 'Current');

    $trail = $this->invokeBuildHierarchy($parent, $workflow);

    $this->assertSame([
      ['id' => 'wf:ok', 'label' => 'Valid'],
      ['id' => 'wf:current', 'label' => 'Current'],
    ], $trail);
  }

  /**
   * Workflow without a label falls back to its id as the display label.
   */
  public function testFallsBackToIdWhenLabelMissing(): void {
    $workflow = $this->stubWorkflow('no_label_wf', NULL);

    $trail = $this->invokeBuildHierarchy([], $workflow);

    $this->assertSame([
      ['id' => 'wf:no_label_wf', 'label' => 'no_label_wf'],
    ], $trail);
  }

  /**
   * A non-array hierarchy in parentContext is ignored — seeds at depth 1.
   */
  public function testNonArrayInheritedHierarchyIsIgnored(): void {
    $workflow = $this->stubWorkflow('wf', 'WF');

    $trail = $this->invokeBuildHierarchy(['hierarchy' => 'oops'], $workflow);

    $this->assertSame([['id' => 'wf:wf', 'label' => 'WF']], $trail);
  }

  /**
   * Includes the hierarchy under playground options when supplied.
   *
   * Sanity check that the helper output reaches PlaygroundContext's read path.
   */
  public function testBuildOrchestrationOptionsCarriesHierarchy(): void {
    $session = $this->prophesize(FlowDropSessionInterface::class);
    $session->id()->willReturn('42');
    $session->getOwnerId()->willReturn(7);
    $message = $this->prophesize(FlowDropSessionMessageInterface::class);
    $message->id()->willReturn('99');
    $message->getSequenceNumber()->willReturn(3);
    $message->getMessageMetadata()->willReturn([]);

    $hierarchy = [
      ['id' => 'wf:a', 'label' => 'A'],
      ['id' => 'wf:b', 'label' => 'B'],
    ];

    $ref = new \ReflectionMethod(SessionExecutionService::class, 'buildOrchestrationOptions');
    $options = $ref->invoke(
      $this->service,
      [],
      $session->reveal(),
      $message->reveal(),
      $hierarchy,
    );

    $this->assertIsArray($options);
    $this->assertArrayNotHasKey('playground', $options, 'The pre-2.7.0 key is read, never written.');
    $playground = $options['session'];
    $this->assertIsArray($playground);
    $this->assertSame($hierarchy, $playground['hierarchy']);
    $this->assertSame('42', $playground['session_id']);
    $this->assertSame('7', $playground['user_id']);
  }

  /**
   * Empty hierarchy is omitted from playground options entirely.
   */
  public function testEmptyHierarchyOmittedFromOptions(): void {
    $session = $this->prophesize(FlowDropSessionInterface::class);
    $session->id()->willReturn('42');
    $session->getOwnerId()->willReturn(7);
    $message = $this->prophesize(FlowDropSessionMessageInterface::class);
    $message->id()->willReturn('99');
    $message->getSequenceNumber()->willReturn(3);
    $message->getMessageMetadata()->willReturn([]);

    $ref = new \ReflectionMethod(SessionExecutionService::class, 'buildOrchestrationOptions');
    $options = $ref->invoke(
      $this->service,
      [],
      $session->reveal(),
      $message->reveal(),
      [],
    );

    $this->assertIsArray($options);
    $playground = $options['session'];
    $this->assertIsArray($playground);
    $this->assertArrayNotHasKey('hierarchy', $playground);
  }

  /**
   * An owner-less session stamps NO user_id — it never binds to the actor.
   *
   * There used to be a fallback to the acting user here. It was both dead
   * (EntityOwnerTrait returns 0, never NULL) and wrong: binding an
   * owner-less conversation's per-user memory to whoever happens to POST
   * the turn hands one visitor's memory bucket to the next.
   *
   * Covers spec-registry: MEM-8 (only a real owner uid is stamped).
   */
  public function testBuildOrchestrationOptionsStampsNoUserIdWithoutOwner(): void {
    // The run path holds no acting user to fall back to: only the owner.
    $playground = $this->buildPlayground(NULL, $this->prophesize(RoomWriterInterface::class));

    $this->assertArrayNotHasKey('user_id', $playground);
  }

  /**
   * An anonymous (uid 0) owner stamps no user_id either.
   *
   * Uid 0 is what EntityOwnerTrait reports for anonymous, so stamping it
   * would put every anonymous visitor in one shared `user:0` memory
   * bucket. The downstream `user` scope refuses instead.
   *
   * Covers spec-registry: MEM-8 (only a real owner uid is stamped).
   */
  public function testBuildOrchestrationOptionsStampsNoUserIdForAnonymousOwner(): void {
    // The run path holds no acting user to fall back to: only the owner.
    $playground = $this->buildPlayground(0, $this->prophesize(RoomWriterInterface::class));

    $this->assertArrayNotHasKey('user_id', $playground);
  }

  /**
   * A real owner uid is stamped as a string.
   *
   * Covers spec-registry: MEM-8 (only a real owner uid is stamped).
   */
  public function testBuildOrchestrationOptionsStampsOwnerUid(): void {
    $playground = $this->buildPlayground(7, $this->prophesize(RoomWriterInterface::class));

    $this->assertSame('7', $playground['user_id']);
  }

  /**
   * Builds the playground options slice for a session with the given owner.
   *
   * @param int|null $ownerId
   *   The session's owner uid.
   * @param \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_session\Room\RoomWriterInterface> $roomWriter
   *   The room writer prophecy to build the service with.
   *
   * @return array<string, mixed>
   *   The `playground` slice of the built options.
   */
  private function buildPlayground(?int $ownerId, ObjectProphecy $roomWriter): array {
    $loggerChannel = $this->prophesize(LoggerChannelInterface::class);
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get('flowdrop_session')->willReturn($loggerChannel->reveal());

    $orchestratorHelper = $this->prophesize(OrchestratorHelperInterface::class);
    $orchestratorHelper->isStateGraph(Argument::any())->willReturn(FALSE);

    $service = new SessionExecutionService(
      $this->prophesize(EntityTypeManagerInterface::class)->reveal(),
      $loggerFactory->reveal(),
      $orchestratorHelper->reveal(),
      $roomWriter->reveal(),
      $this->prophesize(PipelineStorageRegistryInterface::class)->reveal(),
      $this->prophesize(TimeInterface::class)->reveal(),
      $this->prophesize(EventDispatcherInterface::class)->reveal(),
    );

    $session = $this->prophesize(FlowDropSessionInterface::class);
    $session->id()->willReturn('42');
    $session->getOwnerId()->willReturn($ownerId);
    $message = $this->prophesize(FlowDropSessionMessageInterface::class);
    $message->id()->willReturn('99');
    $message->getSequenceNumber()->willReturn(3);
    $message->getMessageMetadata()->willReturn([]);

    $ref = new \ReflectionMethod(SessionExecutionService::class, 'buildOrchestrationOptions');
    $options = $ref->invoke(
      $service,
      [],
      $session->reveal(),
      $message->reveal(),
      [],
    );

    $this->assertIsArray($options);
    $playground = $options['session'];
    $this->assertIsArray($playground);
    $result = [];
    foreach ($playground as $key => $value) {
      $result[(string) $key] = $value;
    }
    return $result;
  }

}
