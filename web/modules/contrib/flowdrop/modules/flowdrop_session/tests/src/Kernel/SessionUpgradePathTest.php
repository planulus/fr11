<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the sandboxed cleanup of linked-interrupt request messages.
 *
 * This hook DELETES conversation history, once, during `drush updb`, on a
 * predicate resolved two hops away — message metadata names an interrupt by
 * uuid, and that interrupt's `linked_interrupt_id` decides whether the
 * message survives. Every arm of that chain is a way to delete the wrong
 * bubble out of a user's transcript with nothing to restore it from, so the
 * cases below spend most of their weight on what must NOT be deleted.
 *
 * It is also batched (100 per pass), so the multi-pass path is asserted
 * directly: a fixture that completes in one pass never exercises the sandbox
 * handoff, and a stalled progress counter there is an unbounded `drush updb`
 * rather than a wrong value.
 *
 * Covers spec-registry: UPD-1 (the progress counter counts ids consumed).
 * Covers spec-registry: UPD-3 (the four-condition predicate that is the whole
 * safety of a pass that deletes conversation history).
 *
 * @group flowdrop
 * @group flowdrop_session
 */
#[Group('flowdrop')]
#[Group('flowdrop_session')]
class SessionUpgradePathTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_session',
    'flowdrop_interrupt',
  ];

  /**
   * The session every fixture message hangs off.
   */
  private FlowDropSessionInterface $session;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_interrupt');
    $this->installConfig(['flowdrop_pipeline']);
    $this->container->get('module_handler')
      ->loadInclude('flowdrop_session', 'post_update.php');

    $session = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->create(['name' => 'transcript']);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    $session->save();
    $this->session = $session;
  }

  /**
   * Drives the cleanup to completion, returning each pass's `#finished`.
   *
   * The pass count is bounded so a hook that cannot converge fails here
   * instead of hanging, which is how it would present on a real site.
   *
   * @return list<float>
   *   The `#finished` value observed after each pass, in order.
   */
  private function drive(): array {
    $sandbox = NULL;
    $observed = [];
    for ($i = 0; $i < 20; $i++) {
      flowdrop_session_post_update_clean_linked_interrupt_request_messages($sandbox);
      $this->assertIsArray($sandbox, 'The hook must leave an array sandbox.');
      $finished = $this->sandboxFinished($sandbox);
      $observed[] = $finished;
      if ($finished >= 1.0) {
        return $observed;
      }
    }
    $this->fail('The cleanup never reported #finished >= 1 in 20 passes; drush updb would not return.');
  }

  /**
   * The one status message the completed hook wrote.
   */
  private function soleStatusMessage(): string {
    $messages = $this->container->get('messenger')
      ->messagesByType(MessengerInterface::TYPE_STATUS);
    $this->assertCount(1, $messages, 'The completion message belongs to the final pass alone.');
    $first = reset($messages);
    $this->assertTrue(is_string($first) || $first instanceof MarkupInterface);
    return (string) $first;
  }

  /**
   * The `#finished` value the hook left in the sandbox.
   *
   * @param array<string, mixed> $sandbox
   *   The sandbox as the hook left it after a pass.
   *
   * @return float
   *   The reported progress, asserted to be a number the runner can read.
   */
  private function sandboxFinished(array $sandbox): float {
    $this->assertArrayHasKey('#finished', $sandbox, 'Every pass must report #finished.');
    $finished = $sandbox['#finished'];
    $this->assertIsNumeric($finished, '#finished must be a number the update runner can compare.');
    return (float) $finished;
  }

  /**
   * The `#finished` value from one pass, asserting the pass happened.
   *
   * @param list<float> $observed
   *   The progression returned by the driver.
   * @param int $index
   *   The zero-based pass number.
   *
   * @return float
   *   That pass's `#finished` value.
   */
  private function passFinished(array $observed, int $index): float {
    $this->assertArrayHasKey($index, $observed,
      sprintf('Pass %d never ran; the batch size or the fixture size moved.', $index + 1));
    $value = $observed[$index] ?? NULL;
    $this->assertIsFloat($value);
    return $value;
  }

  /**
   * Creates an interrupt, optionally already cascade-linked to another.
   */
  private function createInterrupt(?string $linkedInterruptId = NULL): FlowDropInterruptInterface {
    $interrupt = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->create([
        'type' => InterruptType::Confirmation->value,
        'workflow_id' => 'cleanup_fixture',
        'node_id' => 'confirm.1',
        'message' => 'Proceed?',
        'status' => InterruptStatus::Pending->value,
      ]);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    if ($linkedInterruptId !== NULL) {
      $interrupt->setLinkedInterruptId($linkedInterruptId);
    }
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Creates a session message with the given role and metadata.
   *
   * @param array<string, mixed> $metadata
   *   The message metadata the hook's predicate reads.
   * @param string $role
   *   The message role; only the system role is in the hook's query scope.
   */
  private function createMessage(array $metadata, string $role = MessageRole::SYSTEM): FlowDropSessionMessageInterface {
    $message = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message')
      ->create([
        'session_id' => (int) $this->session->id(),
        'role' => $role,
        'content' => 'Sub-workflow running asynchronously',
      ]);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $message);
    $message->setMessageMetadata($metadata);
    $message->save();
    return $message;
  }

  /**
   * TRUE when the message still exists in storage.
   */
  private function stillExists(FlowDropSessionMessageInterface $message): bool {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message');
    $id = $message->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    return $storage->load($id) !== NULL;
  }

  /**
   * A placeholder bubble for a cascade-linked interrupt is deleted.
   */
  public function testLinkedInterruptPlaceholderIsDeleted(): void {
    $interrupt = $this->createInterrupt('followed-uuid');
    $noise = $this->createMessage([
      'type' => 'interrupt_request',
      'interrupt_id' => (string) $interrupt->uuid(),
    ]);

    $this->assertSame([1.0], $this->drive());

    $this->assertFalse($this->stillExists($noise));
    $this->assertStringContainsString('Deleted 1 noise interrupt_request messages', $this->soleStatusMessage());
  }

  /**
   * Everything the predicate does not name survives, arm by arm.
   *
   * Each row here is a distinct way to fall out of the predicate, and each is
   * a transcript bubble a user wrote or a real HITL prompt they still need.
   * A single "the right one got deleted" assertion cannot tell a correct
   * predicate from one that deletes everything.
   */
  public function testEveryUnmatchedMessageSurvives(): void {
    $unlinked = $this->createInterrupt();

    $survivors = [
      // The interrupt exists but was never cascade-linked: a real prompt.
      'unlinked interrupt' => $this->createMessage([
        'type' => 'interrupt_request',
        'interrupt_id' => (string) $unlinked->uuid(),
      ]),
      // A system message that is not an interrupt request at all.
      'other message type' => $this->createMessage([
        'type' => 'tool_result',
        'interrupt_id' => (string) $this->createInterrupt('followed')->uuid(),
      ]),
      // No metadata whatsoever.
      'no metadata' => $this->createMessage([]),
      // Named as an interrupt request with no interrupt.
      'no interrupt id' => $this->createMessage(['type' => 'interrupt_request']),
      // An empty identifier is not an identifier.
      'empty interrupt id' => $this->createMessage([
        'type' => 'interrupt_request',
        'interrupt_id' => '',
      ]),
      // Neither is a non-string one.
      'non-string interrupt id' => $this->createMessage([
        'type' => 'interrupt_request',
        'interrupt_id' => 42,
      ]),
      // The interrupt is gone; nothing can prove this was noise.
      'unknown interrupt' => $this->createMessage([
        'type' => 'interrupt_request',
        'interrupt_id' => 'no-such-uuid',
      ]),
    ];

    $this->drive();

    foreach ($survivors as $why => $message) {
      $this->assertTrue($this->stillExists($message), "Deleted a message it must keep: $why.");
    }
    $this->assertStringContainsString('Deleted 0 noise', $this->soleStatusMessage());
  }

  /**
   * Non-system roles are out of scope and never even loaded.
   *
   * The query narrows on role, so a user or assistant message carrying
   * look-alike metadata is not a candidate. Pinning it here means a later
   * widening of that query cannot quietly start deleting user turns.
   */
  public function testNonSystemRolesAreOutOfScope(): void {
    $interrupt = $this->createInterrupt('followed-uuid');
    $metadata = [
      'type' => 'interrupt_request',
      'interrupt_id' => (string) $interrupt->uuid(),
    ];
    $userTurn = $this->createMessage($metadata, MessageRole::USER);
    $assistantTurn = $this->createMessage($metadata, MessageRole::ASSISTANT);
    $systemNoise = $this->createMessage($metadata);

    $this->drive();

    $this->assertTrue($this->stillExists($userTurn));
    $this->assertTrue($this->stillExists($assistantTurn));
    $this->assertFalse($this->stillExists($systemNoise));
    $this->assertStringContainsString('Deleted 1 noise', $this->soleStatusMessage());
  }

  /**
   * The cleanup spans several passes and carries its counter across them.
   *
   * 105 candidates against a batch of 100 is two passes, with the deletions
   * split across the boundary. A survivor is seeded on each side so a pass
   * that lost the predicate is caught in the same run.
   */
  public function testCleanupSpansPassesAndAccumulatesTheCount(): void {
    $linked = $this->createInterrupt('followed-uuid');
    $unlinked = $this->createInterrupt();

    $noise = [];
    $survivors = [];
    for ($i = 0; $i < 105; $i++) {
      if ($i === 3 || $i === 104) {
        $survivors[] = $this->createMessage([
          'type' => 'interrupt_request',
          'interrupt_id' => (string) $unlinked->uuid(),
        ]);
        continue;
      }
      $noise[] = $this->createMessage([
        'type' => 'interrupt_request',
        'interrupt_id' => (string) $linked->uuid(),
      ]);
    }

    $observed = $this->drive();

    $this->assertCount(2, $observed, 'The batch size of 100 decides the pass count.');
    $this->assertEqualsWithDelta(100 / 105, $this->passFinished($observed, 0), 0.0001);
    $this->assertSame(1.0, $this->passFinished($observed, 1));
    foreach ($noise as $index => $message) {
      $this->assertFalse($this->stillExists($message),
        sprintf('Noise message %d survived; a pass boundary dropped it.', $index));
    }
    foreach ($survivors as $message) {
      $this->assertTrue($this->stillExists($message));
    }
    $this->assertStringContainsString('Deleted 103 noise', $this->soleStatusMessage());
  }

  /**
   * A message deleted between passes does not strand the update.
   */
  public function testDeletedMessageDoesNotStrandTheUpdate(): void {
    $unlinked = $this->createInterrupt();
    $doomed = NULL;
    for ($i = 0; $i < 105; $i++) {
      $message = $this->createMessage([
        'type' => 'interrupt_request',
        'interrupt_id' => (string) $unlinked->uuid(),
      ]);
      if ($i === 104) {
        $doomed = $message;
      }
    }
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $doomed);

    $sandbox = NULL;
    flowdrop_session_post_update_clean_linked_interrupt_request_messages($sandbox);
    $this->assertIsArray($sandbox);
    $this->assertLessThan(1.0, $this->sandboxFinished($sandbox));

    $doomed->delete();

    for ($pass = 0; $pass < 20; $pass++) {
      flowdrop_session_post_update_clean_linked_interrupt_request_messages($sandbox);
      $this->assertIsArray($sandbox);
      if ($this->sandboxFinished($sandbox) >= 1.0) {
        return;
      }
    }
    $this->fail('A deleted message left the sandbox below #finished 1 forever.');
  }

  /**
   * A site with no messages finishes in one pass, and a rerun deletes nothing.
   */
  public function testEmptySiteAndRerunAreBothNoOps(): void {
    $this->assertSame([1.0], $this->drive());

    $interrupt = $this->createInterrupt('followed-uuid');
    $noise = $this->createMessage([
      'type' => 'interrupt_request',
      'interrupt_id' => (string) $interrupt->uuid(),
    ]);
    $keeper = $this->createMessage(['type' => 'tool_result']);
    $this->drive();
    $this->assertFalse($this->stillExists($noise));

    $this->assertSame([1.0], $this->drive());

    $this->assertTrue($this->stillExists($keeper));
  }

}
