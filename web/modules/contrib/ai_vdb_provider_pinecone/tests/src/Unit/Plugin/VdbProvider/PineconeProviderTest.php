<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_vdb_provider_pinecone\Unit\Plugin\VdbProvider;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\ai_vdb_provider_pinecone\Pinecone;
use Drupal\ai_vdb_provider_pinecone\Plugin\VdbProvider\PineconeProvider;
use Drupal\key\KeyInterface;
use Drupal\key\KeyRepositoryInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @coversDefaultClass \Drupal\ai_vdb_provider_pinecone\Plugin\VdbProvider\PineconeProvider
 * @group ai_vdb_provider_pinecone
 */
class PineconeProviderTest extends UnitTestCase {

  /**
   * Tests that vectorSearch() over-fetches by $offset and slices client-side.
   *
   * Pinecone's query API has no server-side offset/skip: it always returns
   * the same top-K nearest neighbors for a given vector and topK, so passing
   * $offset straight through would be silently ignored and every "next page"
   * call would come back identical to the first. This verifies the fix:
   * request topK = $limit + $offset in one call (matches are already ranked
   * by score), then trim the first $offset entries off client-side.
   *
   * @covers ::vectorSearch
   */
  public function testVectorSearchAppliesOffsetClientSide(): void {
    $limit = 2;
    $offset = 3;

    // Five ranked matches; with limit=2/offset=3 we expect the two after
    // skipping the first three: 'd' and 'e'.
    $allMatches = [
      ['id' => 'a', 'score' => 0.95, 'metadata' => ['title' => 'A']],
      ['id' => 'b', 'score' => 0.90, 'metadata' => ['title' => 'B']],
      ['id' => 'c', 'score' => 0.85, 'metadata' => ['title' => 'C']],
      ['id' => 'd', 'score' => 0.80, 'metadata' => ['title' => 'D']],
      ['id' => 'e', 'score' => 0.75, 'metadata' => ['title' => 'E']],
    ];

    $pineconeClient = $this->createMock(Pinecone::class);
    $pineconeClient->expects($this->once())
      ->method('query')
      ->with(
        'my_namespace',
        'default',
        [],
        $limit + $offset,
        [0.1, 0.2],
        FALSE,
        TRUE,
      )
      ->willReturn($allMatches);

    $provider = $this->buildProviderWithClient($pineconeClient);

    $result = $provider->vectorSearch(
      collection_name: 'my_namespace',
      vector_input: [0.1, 0.2],
      output_fields: ['id', 'drupal_entity_id'],
      query: $this->createMock(QueryInterface::class),
      filters: [],
      limit: $limit,
      offset: $offset,
    );

    $this->assertSame(['D', 'E'], array_column($result, 'title'));
  }

  /**
   * Tests that vectorSearch() skips the client-side slice when offset is 0.
   *
   * @covers ::vectorSearch
   */
  public function testVectorSearchWithNoOffsetReturnsAllMatches(): void {
    $matches = [
      ['id' => 'a', 'score' => 0.95, 'metadata' => ['title' => 'A']],
      ['id' => 'b', 'score' => 0.90, 'metadata' => ['title' => 'B']],
    ];

    $pineconeClient = $this->createMock(Pinecone::class);
    $pineconeClient->method('query')->willReturn($matches);

    $provider = $this->buildProviderWithClient($pineconeClient);

    $result = $provider->vectorSearch(
      collection_name: 'my_namespace',
      vector_input: [0.1, 0.2],
      output_fields: ['id', 'drupal_entity_id'],
      query: $this->createMock(QueryInterface::class),
      filters: [],
      limit: 2,
      offset: 0,
    );

    $this->assertSame(['A', 'B'], array_column($result, 'title'));
  }

  /**
   * Builds a PineconeProvider whose getClient() resolves to the client mock.
   *
   * @param \Drupal\ai_vdb_provider_pinecone\Pinecone|\PHPUnit\Framework\MockObject\MockObject $client
   *   The mock to return from the injected Pinecone service's getClient().
   *
   * @return \Drupal\ai_vdb_provider_pinecone\Plugin\VdbProvider\PineconeProvider
   *   The provider under test.
   */
  private function buildProviderWithClient(Pinecone&MockObject $client): PineconeProvider {
    $key = $this->createMock(KeyInterface::class);
    $key->method('getKeyValue')->willReturn('fake-api-key');

    $keyRepository = $this->createMock(KeyRepositoryInterface::class);
    $keyRepository->method('getKey')->willReturn($key);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('api_key')->willReturn('api_key_name');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('ai_vdb_provider_pinecone.settings')->willReturn($config);

    $pineconeService = $this->createMock(Pinecone::class);
    $pineconeService->method('getClient')->willReturn($client);

    return new PineconeProvider(
      pluginId: 'pinecone',
      pluginDefinition: [],
      configFactory: $configFactory,
      keyRepository: $keyRepository,
      eventDispatcher: $this->createMock(EventDispatcherInterface::class),
      entityFieldManager: $this->createMock(EntityFieldManagerInterface::class),
      messenger: $this->createMock(MessengerInterface::class),
      pinecone: $pineconeService,
    );
  }

}
