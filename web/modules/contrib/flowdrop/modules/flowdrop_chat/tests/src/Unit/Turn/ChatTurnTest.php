<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_chat\Unit\Turn;

use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_chat\Turn\ChatTurn;
use Drupal\flowdrop_chat\Turn\ServerToolInterface;
use Drupal\flowdrop_chat\Turn\ServerToolRegistry;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The turn value object and the server tool registry.
 *
 * @group flowdrop_chat
 */
#[Group('flowdrop_chat')]
#[CoversClass(ChatTurn::class)]
#[CoversClass(ServerToolRegistry::class)]
class ChatTurnTest extends UnitTestCase {

  /**
   * A turn round-trips through the memory backend's array shape.
   */
  public function testRoundTrip(): void {
    $tools = ChatTurn::normalizeTools([
      ['name' => 'batch', 'description' => 'Batch', 'input_schema' => ['type' => 'object'], 'readOnly' => FALSE],
    ], ChatTurn::ORIGIN_BROWSER);
    $turn = (new ChatTurn('t1', $tools, 'summary', 100))->withRoundUsed()->withPendingCalls(['c1' => 'batch']);

    $copy = ChatTurn::fromArray($turn->toArray());

    $this->assertNotNull($copy);
    $this->assertSame('t1', $copy->getTurnId());
    $this->assertSame(1, $copy->getRounds());
    $this->assertSame(['c1' => 'batch'], $copy->getPendingCalls());
    $this->assertSame('summary', $copy->getWorkflowSummary());
    $this->assertSame(100, $copy->getStartedAt());
    $this->assertSame('browser', $copy->getToolOrigin('batch'));
    $this->assertNull($copy->getToolOrigin('nope'));
    $this->assertSame([
      ['name' => 'batch', 'description' => 'Batch', 'input_schema' => ['type' => 'object']],
    ], $copy->getToolDefinitions());
    $this->assertFalse($copy->isExpired(100 + ChatTurn::TTL_SECONDS));
    $this->assertTrue($copy->isExpired(101 + ChatTurn::TTL_SECONDS));
    $this->assertNull(ChatTurn::fromArray('garbage'));
    $this->assertNull(ChatTurn::fromArray(['turnId' => 't']));
  }

  /**
   * NormalizeTools keeps valid records, stamps the origin, dedupes by name.
   */
  public function testNormalizeTools(): void {
    $tools = ChatTurn::normalizeTools([
      ['name' => 'a', 'description' => 'A', 'input_schema' => [], 'readOnly' => TRUE, 'origin' => 'server'],
      ['name' => 'a', 'description' => 'dup', 'input_schema' => []],
      ['name' => 'B', 'description' => 'upper case', 'input_schema' => []],
      ['name' => str_repeat('x', 65), 'description' => 'too long', 'input_schema' => []],
      ['name' => 'c', 'description' => 'no schema'],
      ['name' => 'd', 'input_schema' => []],
      'nope',
    ], ChatTurn::ORIGIN_BROWSER);

    $this->assertSame([
      ['name' => 'a', 'description' => 'A', 'input_schema' => [], 'readOnly' => TRUE, 'origin' => 'browser'],
    ], $tools);
    // Without a stamp the record's own origin is kept, browser by default.
    $kept = ChatTurn::normalizeTools([
      ['name' => 'a', 'description' => 'A', 'input_schema' => [], 'origin' => 'server'],
      ['name' => 'b', 'description' => 'B', 'input_schema' => []],
    ], NULL);
    $this->assertSame(['server', 'browser'], array_column($kept, 'origin'));
  }

  /**
   * On a name clash the server tool wins; browser tools come first otherwise.
   */
  public function testMergeCatalogue(): void {
    $browser = ChatTurn::normalizeTools([
      ['name' => 'list_nodes', 'description' => 'b', 'input_schema' => []],
      ['name' => 'site_x', 'description' => 'browser pretending', 'input_schema' => []],
    ], ChatTurn::ORIGIN_BROWSER);
    $server = ChatTurn::normalizeTools([
      ['name' => 'site_x', 'description' => 'server', 'input_schema' => []],
    ], ChatTurn::ORIGIN_SERVER);

    $merged = ChatTurn::mergeCatalogue($browser, $server);

    $this->assertSame(['list_nodes', 'site_x'], array_column($merged, 'name'));
    $this->assertSame('server', $merged[1]['origin']);
    $this->assertSame('server', $merged[1]['description']);
  }

  /**
   * The registry exposes tagged tools under a site_ prefix with origin server.
   */
  public function testServerToolRegistry(): void {
    $tool = new class implements ServerToolInterface {

      /**
       * {@inheritdoc}
       */
      public function getName(): string {
        return 'recent_runs';
      }

      /**
       * {@inheritdoc}
       */
      public function getDescription(): string {
        return 'Recent runs';
      }

      /**
       * {@inheritdoc}
       */
      public function getInputSchema(): array {
        return ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer']]];
      }

      /**
       * {@inheritdoc}
       */
      public function isReadOnly(): bool {
        return TRUE;
      }

      /**
       * {@inheritdoc}
       */
      public function execute(array $args, WorkflowDefinitionInterface $workflow, AccountInterface $account): mixed {
        return ['runs' => []];
      }

    };
    $registry = new ServerToolRegistry([$tool]);

    $expected = [
      [
        'name' => 'site_recent_runs',
        'description' => 'Recent runs',
        'input_schema' => ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer']]],
        'readOnly' => TRUE,
        'origin' => 'server',
      ],
    ];
    $this->assertSame($expected, $registry->getCatalogue());
    $this->assertSame($tool, $registry->get('site_recent_runs'));
    $this->assertNull($registry->get('recent_runs'));
    $this->assertSame([], (new ServerToolRegistry())->getCatalogue());
  }

}
