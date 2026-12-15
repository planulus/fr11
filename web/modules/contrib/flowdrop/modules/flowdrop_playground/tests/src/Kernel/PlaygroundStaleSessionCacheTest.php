<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_playground\Controller\PlaygroundApiController;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Controller\SessionApiController;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessage;
use Drupal\flowdrop_session\Routing\SessionUuidConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins that the session polls read the row, not the entity cache.
 *
 * The session half is the UUID converter every per-session route upcasts
 * through (the session surface and the Playground aliases alike); the
 * message half is the Playground's message-status poll.
 *
 * The read half of #3592435. A poll that loses the race against a running
 * turn can leave the session's pre-commit values in the persistent entity
 * cache with nothing scheduled to clear them; if the poll endpoints trusted
 * that cache, a finished session would answer "running" for as long as the
 * entry lived. The end state is staged here by updating the row underneath
 * a warm cache — which is precisely what the losing racer leaves behind,
 * and is reachable from a single-connection kernel test.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[CoversClass(PlaygroundApiController::class)]
#[CoversClass(SessionUuidConverter::class)]
class PlaygroundStaleSessionCacheTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * The controller under test, built the way the router builds it.
   */
  private PlaygroundApiController $controller;

  /**
   * A saved session, cached as `running`.
   */
  private FlowDropSession $session;

  /**
   * A saved message of that session, cached as `pending`.
   */
  private FlowDropSessionMessage $message;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->createUser();
    $actor = $this->createUser([
      'view own flowdrop_session',
      'view own flowdrop_session_message',
    ]);
    $this->setCurrentUser($actor);

    $this->controller = PlaygroundApiController::create($this->container);

    $workflow = $this->createWorkflow('stale_cache', [], []);
    $session = FlowDropSession::create([
      'workflow_id' => $workflow->id(),
      'name' => 'Long turn',
      'status' => SessionStatus::Running->value,
      'uid' => (int) $actor->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    $this->session = $session;

    $message = FlowDropSessionMessage::create([
      'session_id' => (int) $session->id(),
      'role' => MessageRole::USER,
      'content' => 'go',
      'sequence_number' => 1,
      'status' => MessageStatus::Pending->value,
    ]);
    $message->save();
    $this->message = $message;
  }

  /**
   * The session poll reports the committed status, not the cached one.
   */
  public function testSessionPollBypassesPoisonedCacheEntry(): void {
    $this->warmEntityCaches();
    $this->updateRow('flowdrop_session', (int) $this->session->id(), SessionStatus::Completed->value);

    $payload = $this->getJsonArray(SessionApiController::create($this->container)->getSession($this->upcast()));

    $this->assertIsArray($payload['data']);
    $this->assertSame(SessionStatus::Completed->value, $payload['data']['status']);
  }

  /**
   * The message status poll does the same for its own row.
   */
  public function testMessageStatusPollBypassesPoisonedCacheEntry(): void {
    $this->warmEntityCaches();
    $this->updateRow('flowdrop_session_message', (int) $this->message->id(), MessageStatus::Completed->value);

    $payload = $this->getJsonArray($this->controller->getMessageStatus(
      $this->upcast(),
      (string) $this->message->uuid(),
    ));

    $this->assertIsArray($payload['data']);
    $this->assertSame(MessageStatus::Completed->value, $payload['data']['status']);
  }

  /**
   * Upcasts the fixture session's UUID the way the router does.
   */
  private function upcast(): FlowDropSessionInterface {
    $session = $this->container->get(SessionUuidConverter::class)
      ->convert((string) $this->session->uuid(), ['type' => SessionUuidConverter::TYPE], 'flowdrop_session', []);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    return $session;
  }

  /**
   * Loads both fixtures so their current values sit in the entity caches.
   */
  private function warmEntityCaches(): void {
    $manager = $this->container->get('entity_type.manager');
    $manager->getStorage('flowdrop_session')->load((int) $this->session->id());
    $manager->getStorage('flowdrop_session_message')->load((int) $this->message->id());
  }

  /**
   * Moves a row's status without touching the entity cache.
   *
   * The state a losing poll leaves behind: the row is committed and current,
   * the cached values are not, and no further write is coming to clear them.
   *
   * @param string $table
   *   The base table to update.
   * @param int $id
   *   The entity id.
   * @param string $status
   *   The status to write.
   */
  private function updateRow(string $table, int $id, string $status): void {
    $this->container->get('database')->update($table)
      ->fields(['status' => $status])
      ->condition('id', $id)
      ->execute();
  }

}
