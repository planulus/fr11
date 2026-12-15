<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_session\Traits\SessionHttpTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\flowdrop_playground\Traits\BindsPlaygroundChatTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Playground's per-session routes are aliases of the session surface.
 *
 * Since #3592465 the session HTTP surface lives in flowdrop_session under
 * /api/flowdrop/sessions/{uuid}. The Playground paths stay for one minor,
 * and three things must hold for each of them:
 *
 * - Access is the session entity's, decided exactly as on the successor:
 *   the same owner / stranger / observer / anonymous verdicts. The custom
 *   access callbacks that used to re-implement the entity handler are gone.
 * - The answer is the successor's answer, byte for byte, where the alias
 *   points at the same controller; the send-message door keeps its own
 *   200 + user-row reply.
 * - Every response says it is deprecated (`Deprecation`, successor `Link`).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
class PlaygroundSessionAccessTest extends WorkflowExecutionTestBase {

  use BindsPlaygroundChatTrait;

  use SessionHttpTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * The workflow sessions are bound to.
   */
  protected WorkflowDefinitionInterface $workflow;

  /**
   * An ordinary chat user owning the fixture session.
   */
  protected AccountInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();

    $this->workflow = $this->createStateGraphWorkflow('session_access', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);

    $this->owner = $this->createUser([
      'view own flowdrop_session',
      'delete own flowdrop_session',
      'execute session workflow',
    ]);
  }

  /**
   * Creates an idle session owned by the given account.
   */
  protected function createSessionOwnedBy(AccountInterface $owner): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => $this->workflow->id(),
      'name' => 'Access fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => $owner->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Each alias and its successor reach the same verdict for every caller.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   * Covers spec-registry: PLAY-7 (the aliases decide access like the
   * session surface).
   */
  public function testAliasAccessMatchesTheSessionSurface(): void {
    $session = $this->createSessionOwnedBy($this->owner);
    $uuid = (string) $session->uuid();

    $callers = [
      'owner' => $this->owner,
      'stranger' => $this->createUser([
        'view own flowdrop_session',
        'delete own flowdrop_session',
        'execute session workflow',
      ]),
      'observer' => $this->createUser(['view any flowdrop_session', 'execute session workflow']),
      'observer without execute' => $this->createUser(['view any flowdrop_session']),
      'supervisor' => $this->createUser([
        'view any flowdrop_session',
        'edit any flowdrop_session',
        'execute session workflow',
      ]),
      'playground admin' => $this->createUser(['administer flowdrop_playground']),
      'anonymous' => NULL,
    ];
    // [method, alias suffix, successor suffix]. Each body is chosen so a
    // caller who passes access gets a non-403 answer without changing state:
    // an empty turn is a 400, stopping an idle session a 409.
    $pairs = [
      ['GET', '', ''],
      ['GET', '/messages', '/messages'],
      ['POST', '/messages', '/turn'],
      ['POST', '/stop', '/stop'],
    ];

    foreach ($callers as $label => $account) {
      foreach ($pairs as [$method, $aliasSuffix, $successorSuffix]) {
        $alias = $this->callSessionApi($method, "/api/flowdrop/playground/sessions/$uuid$aliasSuffix", $account, '{}');
        $successor = $this->callSessionApi($method, "/api/flowdrop/sessions/$uuid$successorSuffix", $account, '{}');
        $this->assertSame(
          $successor->getStatusCode() === 403,
          $alias->getStatusCode() === 403,
          sprintf('%s: %s %s and its successor disagree (%d vs %d).', $label, $method, $aliasSuffix ?: '/', $alias->getStatusCode(), $successor->getStatusCode()),
        );
      }
    }

    // The verdicts themselves, on the alias: drive is a write plus execute.
    $verdict = fn (string $method, string $suffix, ?AccountInterface $account): int =>
      $this->callSessionApi($method, "/api/flowdrop/playground/sessions/$uuid$suffix", $account, '{}')->getStatusCode();
    $this->assertSame(409, $verdict('POST', '/stop', $this->owner));
    $this->assertSame(409, $verdict('POST', '/stop', $callers['supervisor']));
    $this->assertSame(403, $verdict('POST', '/stop', $callers['observer']), 'view any is not write');
    $this->assertSame(403, $verdict('POST', '/stop', $callers['stranger']));
    $this->assertSame(403, $verdict('POST', '/stop', NULL));
    $this->assertSame(200, $verdict('GET', '', $callers['observer']));
    $this->assertSame(403, $verdict('GET', '', $callers['stranger']));
    // The Playground's own admin permission no longer bypasses session
    // access: the entity handler decides, and it does not know it.
    $this->assertSame(403, $verdict('GET', '', $callers['playground admin']));

    // Delete: the owner's "delete own"; nobody else here.
    $this->assertSame(403, $verdict('DELETE', '', $callers['observer']));
    $this->assertSame(403, $verdict('DELETE', '', $callers['stranger']));
    $this->assertSame(200, $verdict('DELETE', '', $this->owner));
  }

  /**
   * An alias answers exactly what its successor answers.
   *
   * Covers spec-registry: PLAY-7 (identical bodies on the aliases).
   */
  public function testAliasesAnswerIdenticalBodies(): void {
    $session = $this->createSessionOwnedBy($this->owner);
    $uuid = (string) $session->uuid();
    $writer = $this->container->get(RoomWriterInterface::class);
    $writer->post($session, MessageDraft::user('hello'));

    foreach (['' => '', '/messages?latest=1&limit=5' => '/messages?latest=1&limit=5'] as $aliasSuffix => $successorSuffix) {
      $alias = $this->callSessionApi('GET', "/api/flowdrop/playground/sessions/$uuid$aliasSuffix", $this->owner);
      $successor = $this->callSessionApi('GET', "/api/flowdrop/sessions/$uuid$successorSuffix", $this->owner);
      $this->assertSame(200, $alias->getStatusCode());
      $this->assertSame($successor->getContent(), $alias->getContent(), "GET $aliasSuffix");
    }

    $alias = $this->callSessionApi('POST', "/api/flowdrop/playground/sessions/$uuid/stop", $this->owner);
    $successor = $this->callSessionApi('POST', "/api/flowdrop/sessions/$uuid/stop", $this->owner);
    $this->assertSame(409, $alias->getStatusCode());
    $this->assertSame($successor->getContent(), $alias->getContent(), 'POST /stop');

    $alias = $this->decodeSessionApi($this->callSessionApi('POST', "/api/flowdrop/playground/sessions/$uuid/reset", $this->owner));
    $successor = $this->decodeSessionApi($this->callSessionApi('POST', "/api/flowdrop/sessions/$uuid/reset", $this->owner));
    $this->assertSame(array_keys($successor), array_keys($alias), 'POST /reset');
    $this->assertIsArray($alias['data']);
    $this->assertIsArray($successor['data']);
    $this->assertSame(array_keys($successor['data']), array_keys($alias['data']));

    // The send-message alias keeps its own reply: the user's row, 200.
    $sent = $this->callSessionApi('POST', "/api/flowdrop/playground/sessions/$uuid/messages", $this->owner, '{"content": "again"}');
    $this->assertSame(200, $sent->getStatusCode(), (string) $sent->getContent());
    $row = $this->decodeSessionApi($sent)['data'];
    $this->assertIsArray($row);
    $this->assertSame('again', $row['content']);
  }

  /**
   * Every alias response is marked deprecated and names its successor.
   *
   * Covers spec-registry: PLAY-7 (the aliases announce their successor).
   */
  public function testAliasesAnnounceTheirSuccessor(): void {
    $session = $this->createSessionOwnedBy($this->owner);
    $uuid = (string) $session->uuid();

    $cases = [
      ['GET', '', ''],
      ['GET', '/messages', '/messages'],
      ['POST', '/stop', '/stop'],
      ['POST', '/reset', '/reset'],
    ];
    foreach ($cases as [$method, $suffix, $successor]) {
      $response = $this->callSessionApi($method, "/api/flowdrop/playground/sessions/$uuid$suffix", $this->owner);
      $this->assertTrue($response->headers->has('Deprecation'), "$method $suffix");
      $this->assertStringContainsString("/api/flowdrop/sessions/$uuid$successor>", (string) $response->headers->get('Link'), "$method $suffix");
    }

    // The interrupt list moved too.
    $response = $this->callSessionApi('GET', "/api/flowdrop/playground/sessions/$uuid/interrupts", $this->createUser(['view any flowdrop interrupts']));
    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($response->headers->has('Deprecation'));
    $this->assertStringContainsString("/api/flowdrop/sessions/$uuid/interrupts>", (string) $response->headers->get('Link'));
    $moved = $this->callSessionApi('GET', "/api/flowdrop/sessions/$uuid/interrupts", $this->createUser(['view any flowdrop interrupts']));
    $this->assertSame(200, $moved->getStatusCode());
    $this->assertFalse($moved->headers->has('Deprecation'));
    $this->assertSame($moved->getContent(), $response->getContent());
  }

  /**
   * {@inheritdoc}
   *
   * Every chat fixture is bound through the workflow's Playground settings.
   */
  protected function createStateGraphWorkflow(string $id, array $nodes, array $edges, array $orchestratorSettings = []): WorkflowDefinitionInterface {
    return $this->bindPlaygroundChatIfChat(parent::createStateGraphWorkflow($id, $nodes, $edges, $orchestratorSettings), $nodes);
  }

}
