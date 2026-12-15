<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The same declared turn with the Playground installed.
 *
 * The InterfaceTurnTest of flowdrop_session runs a declared chat turn
 * without the Playground and finds only the conversation in the room. With
 * the Playground installed the same turn writes the same conversation, and
 * the Playground's observers add their reporting rows beside it: the
 * `started` notice and one job log row per node, all `origin: playground`.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
final class PlaygroundInterfaceTurnTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_session_test', 'flowdrop_playground'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_playground']);
  }

  /**
   * A declared chat turn: the conversation, plus the Playground's reports.
   */
  public function testDeclaredTurnCarriesThePlaygroundReports(): void {
    $workflow = $this->createStateGraphWorkflow('pg_declared', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $workflow
      ->setInputPorts([
        ['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
      ])
      ->setOutputPorts([
        ['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply'],
      ])
      ->save();
    $session = $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));

    $result = $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), 'Hello', new TurnOptions(wait: TRUE));
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status);

    $rows = $this->container->get(RoomReaderInterface::class)->read($session, MessageQuery::earliest(MessageQuery::MAX_LIMIT));
    $conversation = array_values(array_filter($rows, static fn ($row): bool => $row->getOrigin() !== Origin::Playground));
    $this->assertSame(
      [[MessageRole::USER, 'Hello', Origin::User], [MessageRole::ASSISTANT, 'Hello', Origin::Workflow]],
      array_map(static fn ($row): array => [$row->getRole(), $row->getContent(), $row->getOrigin()], $conversation),
      'The conversation is what it is without the Playground.',
    );

    $reports = array_values(array_filter($rows, static fn ($row): bool => $row->getOrigin() === Origin::Playground));
    $this->assertNotEmpty($reports);
    $this->assertSame('started', $reports[0]->getContent());
    $this->assertSame(
      ['chat_input.1', 'chat_output.1'],
      array_values(array_map(
        static fn ($row): ?string => $row->getNodeId(),
        array_filter($reports, static fn ($row): bool => $row->getRole() === MessageRole::LOG),
      )),
      'One job log row per node.',
    );
  }

}
