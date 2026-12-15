<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Service\ToolArtifactParking;
use Drupal\flowdrop_session\Service\ToolArtifactParkingInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers parking a run's tool artifacts on its carrier across a pause.
 *
 * Covers spec-registry: RT-TOOL-7 (pause carry-over).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(ToolArtifactParking::class)]
class ToolArtifactParkingTest extends WorkflowExecutionTestBase {

  /**
   * The service under test.
   */
  private ToolArtifactParkingInterface $parking;

  /**
   * The room under test.
   */
  private FlowDropSessionInterface $room;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $parking = $this->container->get(ToolArtifactParkingInterface::class);
    $this->assertInstanceOf(ToolArtifactParking::class, $parking);
    $this->parking = $parking;

    $workflow = $this->createWorkflow('artifact_parking', [], []);
    $this->room = $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));
  }

  /**
   * The carrier is the first row stamped with the execution.
   */
  public function testCarrierIsTheExecutionsFirstRow(): void {
    $writer = $this->container->get(RoomWriterInterface::class);
    $writer->post($this->room, MessageDraft::user('earlier turn')->execution('run-1'));
    $trigger = $writer->post($this->room, MessageDraft::user('trigger')->execution('run-2'));
    $writer->post($this->room, MessageDraft::system('started')->execution('run-2'));

    $carrier = $this->parking->carrier($this->room, 'run-2');
    $this->assertNotNull($carrier);
    $this->assertSame((string) $trigger->id(), (string) $carrier->id());
    $this->assertNull($this->parking->carrier($this->room, 'run-none'));
    $this->assertNull($this->parking->carrier($this->room, ''));
  }

  /**
   * Stash appends, take returns and clears, malformed entries are dropped.
   */
  public function testStashAppendsAndTakeDrains(): void {
    $carrier = $this->container->get(RoomWriterInterface::class)
      ->post($this->room, MessageDraft::user('trigger')->execution('run-1'));
    $first = ['type' => 'link', 'payload' => ['url' => 'https://example.com/a'], 'tool_call_id' => 'call_1'];
    $second = ['type' => 'link', 'payload' => ['url' => 'https://example.com/b']];

    $this->parking->stash($carrier, [$first]);
    $this->parking->stash($carrier, [$second]);
    $this->parking->stash($carrier, []);

    // A hand-edited blob cannot put a malformed entry back into circulation.
    $metadata = $carrier->getMessageMetadata();
    $parked = $metadata[MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS] ?? [];
    $this->assertIsArray($parked);
    $parked[] = ['type' => '', 'payload' => []];
    $metadata[MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS] = $parked;
    $carrier->setMessageMetadata($metadata)->save();

    $this->assertSame([$first, $second], $this->parking->take($carrier));
    $this->assertSame([], $this->parking->take($carrier), 'Taking is destructive.');
    $this->assertArrayNotHasKey(MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS, $carrier->getMessageMetadata());
  }

  /**
   * The parked list is byte-bounded; the newest entries are dropped.
   */
  public function testStashIsByteBounded(): void {
    $carrier = $this->container->get(RoomWriterInterface::class)
      ->post($this->room, MessageDraft::user('trigger')->execution('run-1'));
    $blob = str_repeat('a', (int) ceil(ToolArtifactParking::MAX_BYTES * 0.6));
    $artifact = ['type' => 'blob', 'payload' => ['data' => $blob]];

    $this->parking->stash($carrier, [$artifact]);
    $this->parking->stash($carrier, [$artifact]);

    $this->assertCount(1, $this->parking->take($carrier));
  }

  /**
   * The attached (not the parked) artifacts are what forMessage() reads.
   */
  public function testForMessageReadsTheAttachedArtifacts(): void {
    $artifact = ['type' => 'link', 'payload' => ['url' => 'https://example.com']];
    $reply = $this->container->get(RoomWriterInterface::class)->post($this->room, MessageDraft::assistant('done')->meta([
      MessageAnnotation::METADATA_KEY_TOOL_ARTIFACTS => [$artifact, 'not an artifact'],
      MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS => [$artifact],
    ]));

    $this->assertSame([$artifact], $this->parking->forMessage($reply));
  }

}
