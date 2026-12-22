<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Base;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Base\AiVdbProviderClientBase;
use Drupal\ai\Exception\AiQuotaException;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\Exception\AiUnsafePromptException;
use Drupal\ai_search\EmbeddingStrategyInterface;
use Drupal\ai_search\Plugin\Exception\EmbeddingStrategyException;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Item\ItemInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Tests indexing when some items fail to embed.
 *
 * @group ai
 */
#[Group('ai')]
#[CoversMethod(AiVdbProviderClientBase::class, 'indexItems')]
#[CoversMethod(AiVdbProviderClientBase::class, 'getMaximumConsecutiveEmbeddingFailures')]
#[RunTestsInSeparateProcesses]
#[AllowMockObjectsWithoutExpectations]
class AiVdbProviderClientBaseIndexItemsTest extends KernelTestBase {

  /**
   * The changed time of the first queued item.
   */
  protected const QUEUED_TIME = 1000;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'key',
    'search_api',
    'ai',
    'ai_search',
  ];

  /**
   * The search index.
   *
   * @var \Drupal\search_api\IndexInterface
   */
  protected IndexInterface $index;

  /**
   * The vector database client under test.
   *
   * @var \Drupal\ai\Base\AiVdbProviderClientBase
   */
  protected AiVdbProviderClientBase $client;

  /**
   * The IDs of the items inserted into the collection, in order.
   *
   * @var string[]
   */
  protected array $insertedItemIds = [];

  /**
   * The IDs of the items the embedding strategy was called for, in order.
   *
   * @var string[]
   */
  protected array $embeddedItemIds = [];

  /**
   * A logger that captures every record logged during a test.
   *
   * @var \Psr\Log\AbstractLogger
   */
  protected AbstractLogger $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);

    $this->index = Index::create([
      'id' => 'test_index',
      'name' => 'Test index',
      'server' => 'test_server',
      'tracker_settings' => ['default' => []],
    ]);

    // Stub every abstract method, and record the inserted items.
    $this->client = $this->getMockBuilder(AiVdbProviderClientBase::class)
      ->setConstructorArgs([
        'test_vdb',
        [],
        $this->container->get('config.factory'),
        $this->container->get('key.repository'),
        $this->container->get('event_dispatcher'),
        $this->container->get('entity_field.manager'),
        $this->container->get('messenger'),
      ])
      ->onlyMethods([
        'getClient',
        'getConfig',
        'ping',
        'isSetup',
        'getCollections',
        'createCollection',
        'dropCollection',
        'insertIntoCollection',
        'deleteFromCollection',
        'querySearch',
        'vectorSearch',
        'getVdbIds',
        'prepareFilters',
      ])
      ->getMock();
    $this->client->method('getVdbIds')->willReturn([]);
    $this->client->method('insertIntoCollection')
      ->willReturnCallback(function (string $collection_name, array $data): void {
        $this->insertedItemIds[] = $data['drupal_entity_id'];
      });

    $this->logger = new class() extends AbstractLogger {

      /**
       * The captured log records.
       *
       * @var array<int, array{level: mixed, message: string, context: array}>
       */
      public array $records = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->records[] = [
          'level' => $level,
          'message' => (string) $message,
          'context' => $context,
        ];
      }

    };
    $this->container->get('logger.factory')->addLogger($this->logger);
  }

  /**
   * Indexes items whose embeddings succeed or fail as given.
   *
   * @param array<string, \Exception|null> $outcomes
   *   The exception the embedding strategy throws for each item, keyed by item
   *   ID, or NULL when the item embeds successfully.
   *
   * @return string[]
   *   The item IDs returned as indexed.
   */
  protected function indexItems(array $outcomes): array {
    $items = [];
    $fields_helper = $this->container->get('search_api.fields_helper');
    $database = $this->container->get('database');
    foreach (array_keys($outcomes) as $position => $item_id) {
      $item = $fields_helper->createItem($this->index, $item_id);
      $item->setFieldsExtracted(TRUE);
      $items[$item_id] = $item;
      // Queue the item, the oldest first.
      $database->insert('search_api_item')
        ->fields([
          'index_id' => $this->index->id(),
          'datasource' => 'entity:node',
          'item_id' => $item_id,
          'changed' => static::QUEUED_TIME + $position,
          'status' => 1,
        ])
        ->execute();
    }

    $strategy = $this->createStub(EmbeddingStrategyInterface::class);
    $strategy->method('getEmbedding')
      ->willReturnCallback(function (string $embedding_engine, string $chat_model, array $configuration, array $fields, ItemInterface $item) use ($outcomes): array {
        $item_id = $item->getId();
        $this->embeddedItemIds[] = $item_id;
        if ($outcomes[$item_id] !== NULL) {
          throw $outcomes[$item_id];
        }
        return [
          [
            'id' => $item_id . ':1',
            'values' => [0.1, 0.2, 0.3],
            'metadata' => [],
          ],
        ];
      });

    $configuration = [
      'embeddings_engine' => 'test__model',
      'chat_model' => 'test__chat',
      'embedding_strategy_configuration' => [],
      'database_settings' => [
        'collection' => 'test_collection',
        'database_name' => 'default',
      ],
    ];
    return $this->client->indexItems($configuration, $this->index, $items, $strategy);
  }

  /**
   * Creates the exception a strategy throws when an item fails to embed.
   *
   * @param \Exception|null $cause
   *   The exception thrown by the embeddings provider, if any.
   *
   * @return \Drupal\ai_search\Plugin\Exception\EmbeddingStrategyException
   *   The exception.
   */
  protected function embeddingFailure(?\Exception $cause = NULL): EmbeddingStrategyException {
    $cause ??= new \RuntimeException('Provider rejected the input');
    return new EmbeddingStrategyException('Failed to embed chunk: ' . $cause->getMessage(), 0, $cause);
  }

  /**
   * Gets the IDs of the items logged as failed to embed.
   *
   * @return string[]
   *   The item IDs, in the order they were logged.
   */
  protected function getLoggedFailedItemIds(): array {
    $item_ids = [];
    foreach ($this->logger->records as $record) {
      if ($record['message'] === 'Failed to embed item @id: @message') {
        $this->assertSame('ai_search', $record['context']['channel']);
        $item_ids[] = $record['context']['@id'];
      }
    }
    return $item_ids;
  }

  /**
   * Gets the changed time of each queued item.
   *
   * @return array<string, int>
   *   The changed times, keyed by item ID.
   */
  protected function getQueuedTimes(): array {
    return array_map('intval', $this->container->get('database')
      ->select('search_api_item', 'sai')
      ->fields('sai', ['item_id', 'changed'])
      ->condition('index_id', $this->index->id())
      ->orderBy('item_id')
      ->execute()
      ->fetchAllKeyed());
  }

  /**
   * Tests that an item that fails to embed moves to the end of the queue.
   */
  #[DataProvider('providerIndexingOrders')]
  public function testFailedItemMovesToEndOfQueue(string $indexing_order, ?int $expected_changed): void {
    $this->index->set('tracker_settings', ['default' => ['indexing_order' => $indexing_order]]);
    $expected_changed ??= $this->container->get('datetime.time')->getRequestTime();

    $indexed = $this->indexItems([
      'item/1' => $this->embeddingFailure(),
      'item/2' => NULL,
      'item/3' => NULL,
    ]);

    $this->assertSame(['item/2', 'item/3'], $indexed);
    $this->assertSame([
      'item/1' => $expected_changed,
      'item/2' => static::QUEUED_TIME + 1,
      'item/3' => static::QUEUED_TIME + 2,
    ], $this->getQueuedTimes());
  }

  /**
   * Data provider for testFailedItemMovesToEndOfQueue().
   *
   * @return array<string, array{string, int|null}>
   *   The indexing order, and the expected changed time of the failed item, or
   *   NULL for the request time.
   */
  public static function providerIndexingOrders(): array {
    return [
      // The oldest change is indexed first, so the failed item gets the newest.
      'fifo' => ['fifo', NULL],
      // The newest change is indexed first, so the failed item gets the oldest.
      'lifo' => ['lifo', 0],
    ];
  }

  /**
   * Tests that the indexed items are returned when several items fail in a row.
   *
   * An exception would make Search API discard the items indexed earlier in
   * the batch.
   */
  public function testConsecutiveEmbeddingFailuresReturnIndexedItems(): void {
    $indexed = $this->indexItems([
      'item/1' => NULL,
      'item/2' => $this->embeddingFailure(),
      'item/3' => $this->embeddingFailure(),
      'item/4' => $this->embeddingFailure(new \RuntimeException('Provider unavailable')),
      'item/5' => NULL,
    ]);

    $this->assertSame(['item/1'], $indexed);
    $this->assertSame(['item/1'], $this->insertedItemIds);
    // Indexing stops at the limit, so item/5 stays queued for the next run.
    $this->assertSame(['item/1', 'item/2', 'item/3', 'item/4'], $this->embeddedItemIds);
    // The last failure is reported by the message that stops indexing.
    $this->assertSame(['item/2', 'item/3'], $this->getLoggedFailedItemIds());
    $this->assertContains('Stopped after 3 items in a row failed to embed. Last error: Failed to embed chunk: Provider unavailable', array_column($this->logger->records, 'message'));
    $this->assertSame(static::QUEUED_TIME + 4, $this->getQueuedTimes()['item/5']);
  }

  /**
   * Tests that an item that fails to embed does not block the other items.
   */
  public function testFailedItemDoesNotBlockOtherItems(): void {
    $indexed = $this->indexItems([
      'item/1' => $this->embeddingFailure(),
      'item/2' => NULL,
      'item/3' => NULL,
    ]);

    // The failed item is not returned, so Search API retries it later.
    $this->assertSame(['item/2', 'item/3'], $indexed);
    $this->assertSame(['item/2', 'item/3'], $this->insertedItemIds);
    $this->assertSame(['item/1'], $this->getLoggedFailedItemIds());
  }

  /**
   * Tests that a rate limit or an exceeded quota stops indexing at once.
   */
  #[DataProvider('providerEmbeddingLimits')]
  public function testEmbeddingLimitStopsIndexing(string $exception_class): void {
    $failure = $this->embeddingFailure(new $exception_class('Embedding limit reached'));

    try {
      $this->indexItems([
        'item/1' => $failure,
        'item/2' => NULL,
      ]);
      $this->fail('The embedding limit should stop the indexing run.');
    }
    catch (EmbeddingStrategyException $e) {
      $this->assertSame($failure, $e);
    }
    $this->assertSame(['item/1'], $this->embeddedItemIds);
    $this->assertSame([], $this->insertedItemIds);
    $this->assertSame([], $this->getLoggedFailedItemIds());
  }

  /**
   * Data provider for testEmbeddingLimitStopsIndexing().
   *
   * @return array<string, array{string}>
   *   The provider exception classes.
   */
  public static function providerEmbeddingLimits(): array {
    return [
      'rate limit' => [AiRateLimitException::class],
      'quota' => [AiQuotaException::class],
    ];
  }

  /**
   * Tests that several items failing in a row stop indexing.
   */
  public function testConsecutiveEmbeddingFailuresStopIndexing(): void {
    $last_failure = $this->embeddingFailure(new \RuntimeException('Provider unavailable'));

    try {
      $this->indexItems([
        'item/1' => $this->embeddingFailure(),
        'item/2' => $this->embeddingFailure(),
        'item/3' => $last_failure,
        'item/4' => NULL,
      ]);
      $this->fail('Three items failing in a row should stop the indexing run.');
    }
    catch (EmbeddingStrategyException $e) {
      $this->assertSame('Stopped after 3 items in a row failed to embed. Last error: Failed to embed chunk: Provider unavailable', $e->getMessage());
      $this->assertSame($last_failure, $e->getPrevious());
    }
    $this->assertSame(['item/1', 'item/2', 'item/3'], $this->embeddedItemIds);
    $this->assertSame([], $this->insertedItemIds);
    // The last failure is reported by the exception, not logged twice.
    $this->assertSame(['item/1', 'item/2'], $this->getLoggedFailedItemIds());
  }

  /**
   * Tests that a successful item resets the count of failed items.
   */
  public function testSuccessfulItemResetsEmbeddingFailureCount(): void {
    $indexed = $this->indexItems([
      'item/1' => $this->embeddingFailure(),
      'item/2' => $this->embeddingFailure(),
      'item/3' => NULL,
      'item/4' => $this->embeddingFailure(),
      'item/5' => $this->embeddingFailure(),
      'item/6' => NULL,
    ]);

    $this->assertSame(['item/3', 'item/6'], $indexed);
    $this->assertSame(['item/3', 'item/6'], $this->insertedItemIds);
    $this->assertSame(['item/1', 'item/2', 'item/4', 'item/5'], $this->getLoggedFailedItemIds());
  }

  /**
   * Tests that an unsafe prompt skips the item and resets the failure count.
   *
   * The provider answered the request, so it is available.
   */
  public function testUnsafePromptResetsEmbeddingFailureCount(): void {
    $indexed = $this->indexItems([
      'item/1' => $this->embeddingFailure(),
      'item/2' => $this->embeddingFailure(),
      'item/3' => new AiUnsafePromptException('Unsafe prompt'),
      'item/4' => $this->embeddingFailure(),
      'item/5' => NULL,
    ]);

    $this->assertSame(['item/5'], $indexed);
    $this->assertSame(['item/5'], $this->insertedItemIds);
    $this->assertSame(['item/1', 'item/2', 'item/4'], $this->getLoggedFailedItemIds());
  }

  /**
   * Tests that a single item that fails to embed still throws.
   *
   * The chunk-slicing backend indexes one item at a time and relies on the
   * exception to keep the item's chunk progress unchanged.
   */
  public function testSingleFailedItemThrows(): void {
    $failure = $this->embeddingFailure();

    try {
      $this->indexItems(['item/1' => $failure]);
      $this->fail('A single item that fails to embed should throw.');
    }
    catch (EmbeddingStrategyException $e) {
      $this->assertSame($failure, $e);
    }
    $this->assertSame([], $this->insertedItemIds);
    // The caller reports the exception, so it is not logged here as well.
    $this->assertSame([], $this->getLoggedFailedItemIds());
  }

  /**
   * Tests that indexing throws when every item failed to embed.
   */
  public function testAllItemsFailedThrows(): void {
    $last_failure = $this->embeddingFailure();

    try {
      $this->indexItems([
        'item/1' => $this->embeddingFailure(),
        'item/2' => $last_failure,
      ]);
      $this->fail('Indexing should throw when every item failed to embed.');
    }
    catch (EmbeddingStrategyException $e) {
      $this->assertSame($last_failure, $e);
    }
    $this->assertSame([], $this->insertedItemIds);
    $this->assertSame(['item/1'], $this->getLoggedFailedItemIds());
  }

}
