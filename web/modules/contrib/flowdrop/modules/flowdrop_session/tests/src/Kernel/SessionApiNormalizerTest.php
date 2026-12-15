<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Serializer\SessionApiNormalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the session row of the wire against real storage.
 *
 * Covers spec-registry: PLAY-2 (the session row).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(SessionApiNormalizer::class)]
class SessionApiNormalizerTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The session row is the ten keys, metadata without the server's keys.
   */
  public function testSessionRowWithholdsServerMetadataAndListsRuns(): void {
    $this->createUser();
    $owner = $this->createUser([], 'row_owner');
    $this->setCurrentUser($owner);
    $workflow = $this->createWorkflow('normalizer_row', [], []);
    $room = $this->container->get(RoomRepositoryInterface::class)->create(
      RoomSpec::forWorkflow($workflow)->meta([
        'seed' => 'value',
        // What the server keeps on a session for itself.
        'message_history' => ['messages' => [['role' => 'user', 'content' => 'secret']], 'last_updated' => 1],
        'workflow_executor_input' => ['token' => 'x'],
        'entity_context' => ['entity_type' => 'node', 'entity_id' => '1'],
        'tool_binding' => ['sealed' => 'y'],
      ]),
    );

    $writer = $this->container->get(RoomWriterInterface::class);
    $writer->post($room, MessageDraft::user('first')->execution('11')->status(MessageStatus::Completed));
    $writer->post($room, MessageDraft::user('second')->execution('12')->status(MessageStatus::Failed));
    $writer->post($room, MessageDraft::user('third')->execution('13')->status(MessageStatus::Processing));
    $writer->post($room, MessageDraft::user('not a run'));
    $writer->post($room, MessageDraft::assistant('reply')->execution('11'));

    $normalizer = $this->container->get(SessionApiNormalizer::class);
    $row = $normalizer->normalizeSession($room);

    $this->assertSame(
      [
        'id', 'workflowId', 'name', 'status', 'createdAt', 'updatedAt',
        'metadata', 'executions', 'owner', 'thirdPartySettings',
      ],
      array_keys($row),
    );
    $this->assertSame(['seed' => 'value'], $row['metadata']);
    $this->assertStringNotContainsString('secret', (string) json_encode($row));
    $executions = $row['executions'];
    $this->assertIsArray($executions);
    $this->assertSame(['11', '12', '13'], array_column($executions, 'id'));
    $this->assertSame(['completed', 'failed', 'running'], array_column($executions, 'status'));
    $this->assertSame(['id' => $owner->id(), 'name' => 'row_owner'], $row['owner']);
    // No module keeps settings on this session: an object, so JSON says `{}`.
    $this->assertEquals(new \stdClass(), $row['thirdPartySettings']);
    $this->assertStringContainsString('"thirdPartySettings":{}', (string) json_encode($row));
  }

  /**
   * A module's setting on the session is published under its module name.
   */
  public function testSessionRowPublishesThirdPartySettings(): void {
    $this->createUser();
    $owner = $this->createUser([], 'settings_owner');
    $this->setCurrentUser($owner);
    $workflow = $this->createWorkflow('normalizer_settings', [], []);
    $room = $this->container->get(RoomRepositoryInterface::class)->create(
      RoomSpec::forWorkflow($workflow),
    );
    $room->setThirdPartySetting('flowdrop_playground', 'created', TRUE);
    $room->save();

    $row = $this->container->get(SessionApiNormalizer::class)->normalizeSession($room);

    $this->assertSame(['flowdrop_playground' => ['created' => TRUE]], $row['thirdPartySettings']);
  }

}
