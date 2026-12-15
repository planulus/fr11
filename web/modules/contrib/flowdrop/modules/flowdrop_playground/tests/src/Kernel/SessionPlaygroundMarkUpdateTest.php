<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_playground\PlaygroundSessionMark;
use Drupal\flowdrop_playground\PlaygroundSessionMarker;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the post-update that marks sessions that already hold Playground rows.
 *
 * Post-updates of different modules run in no guaranteed order, so both
 * states of the origin backfill are covered: done (rows say `playground`) and
 * not yet done (rows still NULL, which are counted, not guessed).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
class SessionPlaygroundMarkUpdateTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * The workflow the fixture sessions belong to.
   */
  private ?WorkflowDefinitionInterface $workflow = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view own flowdrop_session']));
    $this->container->get('module_handler')->loadInclude('flowdrop_playground', 'post_update.php');
  }

  /**
   * Origins already backfilled: Playground sessions are marked, others not.
   */
  public function testMarksSessionsWithPlaygroundRows(): void {
    $withPlayground = $this->session('has playground rows');
    $mixed = $this->session('mixed rows');
    $userOnly = $this->session('user rows only');
    $empty = $this->session('no rows');
    $this->message($withPlayground, Origin::Playground);
    $this->message($mixed, Origin::User);
    $this->message($mixed, Origin::Playground);
    $this->message($mixed, Origin::Playground);
    $this->message($userOnly, Origin::User);

    $changed = $this->changedOf($withPlayground);
    $sandbox = NULL;
    $result = flowdrop_playground_post_update_mark_playground_sessions($sandbox);

    $this->assertIsArray($sandbox);
    $this->assertEquals(1, $sandbox['#finished']);
    $this->assertStringContainsString('Marked 2 Playground session', $result);
    $this->assertStringNotContainsString('not checked', $result);
    $this->assertTrue($this->isMarked($withPlayground));
    $this->assertTrue($this->isMarked($mixed));
    $this->assertFalse($this->isMarked($userOnly));
    $this->assertFalse($this->isMarked($empty));
    $this->assertSame($changed, $this->changedOf($withPlayground), 'A mark is not activity: `changed` keeps its value.');

    // Idempotent.
    $again = NULL;
    $this->assertStringContainsString('Marked 0 Playground session', flowdrop_playground_post_update_mark_playground_sessions($again));
    $this->assertTrue($this->isMarked($withPlayground));
  }

  /**
   * Origins not yet backfilled: those sessions stay unmarked and are counted.
   */
  public function testLeavesUnbackfilledSessionsAloneAndCountsThem(): void {
    $pending = $this->session('origins not backfilled');
    $pendingToo = $this->session('also not backfilled');
    $known = $this->session('playground row, plus a NULL one');
    $this->message($pending, Origin::Playground);
    $this->message($pendingToo, Origin::User);
    $this->message($known, Origin::Playground);
    $this->message($known, Origin::User);
    // Put the first, second and the known session's second row back before
    // the origin backfill.
    \Drupal::database()->update('flowdrop_session_message')
      ->fields(['origin' => NULL])
      ->condition('session_id', [(int) $pending->id(), (int) $pendingToo->id()], 'IN')
      ->execute();
    \Drupal::database()->update('flowdrop_session_message')
      ->fields(['origin' => NULL])
      ->condition('session_id', (int) $known->id())
      ->condition('origin', Origin::User->value)
      ->execute();

    $sandbox = NULL;
    $result = flowdrop_playground_post_update_mark_playground_sessions($sandbox);

    $this->assertFalse($this->isMarked($pending), 'A NULL origin is not guessed.');
    $this->assertFalse($this->isMarked($pendingToo));
    $this->assertTrue($this->isMarked($known), 'A session with a Playground row is marked whatever else it holds.');
    $this->assertStringContainsString('Marked 1 Playground session', $result);
    $this->assertStringContainsString('2 session(s) not checked: their message origins are not backfilled yet; run "drush flowdrop:playground:mark-sessions" after this update to mark them.', $result);
  }

  /**
   * Origins backfilled after the update: the marker's later pass marks them.
   *
   * This is what `drush flowdrop:playground:mark-sessions` runs.
   */
  public function testLaterPassMarksSessionsBackfilledAfterTheUpdate(): void {
    $late = $this->session('backfilled late');
    $userOnly = $this->session('user rows, backfilled late');
    $this->message($late, Origin::Playground);
    $this->message($userOnly, Origin::User);
    \Drupal::database()->update('flowdrop_session_message')
      ->fields(['origin' => NULL])
      ->execute();
    $sandbox = NULL;
    flowdrop_playground_post_update_mark_playground_sessions($sandbox);
    $this->assertFalse($this->isMarked($late));
    $marker = $this->container->get(PlaygroundSessionMarker::class);
    $this->assertSame(2, $marker->uncheckedCount());

    // The flowdrop_session backfill runs.
    \Drupal::database()->update('flowdrop_session_message')
      ->fields(['origin' => Origin::Playground->value])
      ->condition('session_id', (int) $late->id())
      ->execute();
    \Drupal::database()->update('flowdrop_session_message')
      ->fields(['origin' => Origin::User->value])
      ->condition('session_id', (int) $userOnly->id())
      ->execute();
    $changed = $this->changedOf($late);

    $this->assertSame(1, $marker->markAll(1));
    $this->assertTrue($this->isMarked($late));
    $this->assertFalse($this->isMarked($userOnly));
    $this->assertSame(0, $marker->uncheckedCount());
    $this->assertSame($changed, $this->changedOf($late), 'A mark is not activity: `changed` keeps its value.');
    $this->assertSame(0, $marker->markAll(), 'A second pass marks nothing.');
  }

  /**
   * The pass hands over between batches and converges.
   */
  public function testBatchesOverSessions(): void {
    $ids = [];
    for ($i = 0; $i < 203; $i++) {
      $session = $this->session('s' . $i);
      $this->message($session, Origin::Playground);
      $ids[] = $session;
    }

    $sandbox = NULL;
    $passes = 0;
    do {
      flowdrop_playground_post_update_mark_playground_sessions($sandbox);
      $this->assertIsArray($sandbox);
      $passes++;
    } while ($sandbox['#finished'] < 1 && $passes < 10);

    $this->assertSame(2, $passes, 'Two batches of 200 cover 203 sessions.');
    $this->assertSame(203, $sandbox['marked']);
    $this->assertTrue($this->isMarked($ids[0]));
    $this->assertTrue($this->isMarked($ids[202]));
  }

  /**
   * Creates an unmarked session.
   */
  private function session(string $name): FlowDropSessionInterface {
    $this->workflow ??= $this->createWorkflow('playground_mark', [], []);
    return $this->container->get(RoomRepositoryInterface::class)
      ->create(RoomSpec::forWorkflow($this->workflow)->named($name));
  }

  /**
   * Adds a message row with the given origin.
   */
  private function message(FlowDropSessionInterface $session, Origin $origin): void {
    $message = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message')
      ->create([
        'session_id' => (int) $session->id(),
        'role' => MessageRole::SYSTEM,
        'content' => 'fixture',
      ]);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $message);
    $message->setOrigin($origin);
    $message->save();
  }

  /**
   * Whether the stored session carries the mark.
   */
  private function isMarked(FlowDropSessionInterface $session): bool {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session');
    $storage->resetCache();
    $loaded = $storage->load((int) $session->id());
    $this->assertInstanceOf(FlowDropSessionInterface::class, $loaded);
    return PlaygroundSessionMark::isMarked($loaded);
  }

  /**
   * The stored `changed` timestamp.
   */
  private function changedOf(FlowDropSessionInterface $session): int {
    $value = \Drupal::database()->select('flowdrop_session', 's')
      ->fields('s', ['changed'])
      ->condition('s.id', $session->id())
      ->execute()
      ?->fetchField();
    return is_numeric($value) ? (int) $value : 0;
  }

}
