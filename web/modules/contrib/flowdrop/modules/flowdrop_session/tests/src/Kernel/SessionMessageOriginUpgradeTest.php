<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the `origin` column: its install on an existing site and the backfill.
 *
 * The update hook adds an empty column; the post-update infers a value for
 * every row stored before it, batched, touching only rows still NULL. The
 * entity stamps the inferred value on any row saved without one, so nothing
 * written in between is left NULL either.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
class SessionMessageOriginUpgradeTest extends KernelTestBase {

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
    $this->container->get('module_handler')->loadInclude('flowdrop_session', 'install');
    $this->container->get('module_handler')->loadInclude('flowdrop_session', 'post_update.php');

    $session = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->create(['name' => 'origin fixture']);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    $session->save();
    $this->session = $session;
  }

  /**
   * The update installs the column on a site without it, and repeats cleanly.
   */
  public function testUpdateInstallsTheColumnIdempotently(): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    $definition = $manager->getFieldStorageDefinition('origin', 'flowdrop_session_message');
    $this->assertNotNull($definition);
    $manager->uninstallFieldStorageDefinition($definition);
    $schema = \Drupal::database()->schema();
    $this->assertFalse($schema->fieldExists('flowdrop_session_message', 'origin'), 'Pre-state: no origin column.');

    $this->assertStringContainsString('Installed the origin field', flowdrop_session_update_10006());
    $this->assertTrue($schema->fieldExists('flowdrop_session_message', 'origin'));

    $this->assertStringContainsString('nothing to do', flowdrop_session_update_10006());
    $this->assertArrayNotHasKey(
      'flowdrop_session_message',
      $manager->getChangeSummary(),
      'No mismatched entity definition remains for session messages.',
    );
  }

  /**
   * A row saved without an origin gets the inferred one.
   */
  public function testEntityStampsInferredOrigin(): void {
    $reply = $this->createMessage(MessageRole::ASSISTANT, ['source' => 'workflow_execution']);
    $question = $this->createMessage(MessageRole::SYSTEM, ['type' => 'interrupt_request']);

    $this->assertSame(Origin::Workflow->value, $this->storedOrigin($reply));
    $this->assertSame(Origin::Interrupt->value, $this->storedOrigin($question));

    // A stated origin is kept.
    $stated = $this->createMessage(MessageRole::SYSTEM, [], Origin::Playground);
    $this->assertSame(Origin::Playground->value, $this->storedOrigin($stated));
  }

  /**
   * The backfill infers every NULL row and leaves set rows alone.
   */
  public function testBackfillInfersOrigin(): void {
    $rows = [
      'typed' => [$this->createMessage(MessageRole::USER, ['userName' => 'Ada']), Origin::User],
      'trigger' => [$this->createMessage(MessageRole::USER, ['triggered_by' => 'workflow_executor']), Origin::Engine],
      'reply' => [$this->createMessage(MessageRole::ASSISTANT, ['source' => 'workflow_execution']), Origin::Workflow],
      'question' => [$this->createMessage(MessageRole::SYSTEM, ['type' => 'interrupt_request']), Origin::Interrupt],
      'notice' => [$this->createMessage(MessageRole::SYSTEM, ['display' => 'notice']), Origin::Engine],
      'log' => [$this->createMessage(MessageRole::LOG, ['level' => 'info']), Origin::Engine],
    ];
    $kept = $this->createMessage(MessageRole::SYSTEM, [], Origin::Playground);
    $this->nullOrigins();
    \Drupal::database()->update('flowdrop_session_message')
      ->fields(['origin' => Origin::Playground->value])
      ->condition('id', $kept->id())
      ->execute();

    $sandbox = NULL;
    $result = flowdrop_session_post_update_backfill_message_origin($sandbox);
    $this->assertIsArray($sandbox);
    $this->assertSame(1, $sandbox['#finished']);
    $this->assertStringContainsString('6 session message', $result);

    foreach ($rows as $case => [$message, $expected]) {
      $this->assertSame($expected->value, $this->storedOrigin($message), $case);
    }
    $this->assertSame(Origin::Playground->value, $this->storedOrigin($kept), 'A set origin is never overwritten.');

    // Idempotent: nothing left to do.
    $again = NULL;
    $this->assertStringContainsString('0 session message', flowdrop_session_post_update_backfill_message_origin($again));
  }

  /**
   * The backfill hands over between batches and converges.
   */
  public function testBackfillIsBatched(): void {
    $database = \Drupal::database();
    $insert = $database->insert('flowdrop_session_message')
      ->fields(['uuid', 'session_id', 'role', 'content', 'metadata', 'status', 'sequence_number', 'retry_count']);
    for ($i = 0; $i < 1003; $i++) {
      $insert->values([
        'uuid' => \Drupal::service('uuid')->generate(),
        'session_id' => (int) $this->session->id(),
        'role' => $i % 2 === 0 ? MessageRole::USER : MessageRole::ASSISTANT,
        'content' => 'row ' . $i,
        'metadata' => '{}',
        'status' => 'completed',
        'sequence_number' => $i + 1,
        'retry_count' => 0,
      ]);
    }
    $insert->execute();

    $sandbox = NULL;
    $passes = 0;
    do {
      flowdrop_session_post_update_backfill_message_origin($sandbox);
      $this->assertIsArray($sandbox);
      $passes++;
    } while ($sandbox['#finished'] < 1 && $passes < 10);

    $this->assertSame(2, $passes, 'Two batches of 1000 cover 1003 rows.');
    $nulls = $database->select('flowdrop_session_message', 'm')
      ->isNull('m.origin')
      ->countQuery()
      ->execute()
      ?->fetchField();
    $this->assertEquals(0, $nulls);
    $users = $database->select('flowdrop_session_message', 'm')
      ->condition('m.origin', Origin::User->value)
      ->countQuery()
      ->execute()
      ?->fetchField();
    $this->assertEquals(502, $users);
  }

  /**
   * Creates a message through the entity API.
   *
   * @param string $role
   *   The role.
   * @param array<string, mixed> $metadata
   *   The metadata.
   * @param \Drupal\flowdrop_session\Constants\Origin|null $origin
   *   A stated origin, or NULL to leave it to the entity.
   */
  private function createMessage(string $role, array $metadata, ?Origin $origin = NULL): FlowDropSessionMessageInterface {
    $message = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message')
      ->create([
        'session_id' => (int) $this->session->id(),
        'role' => $role,
        'content' => 'fixture',
      ]);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $message);
    $message->setMessageMetadata($metadata);
    if ($origin !== NULL) {
      $message->setOrigin($origin);
    }
    $message->save();
    return $message;
  }

  /**
   * Puts every row back into the pre-backfill state.
   */
  private function nullOrigins(): void {
    \Drupal::database()->update('flowdrop_session_message')
      ->fields(['origin' => NULL])
      ->execute();
  }

  /**
   * The origin column as stored, bypassing the entity.
   */
  private function storedOrigin(FlowDropSessionMessageInterface $message): ?string {
    $value = \Drupal::database()->select('flowdrop_session_message', 'm')
      ->fields('m', ['origin'])
      ->condition('m.id', $message->id())
      ->execute()
      ?->fetchField();
    return is_string($value) ? $value : NULL;
  }

}
