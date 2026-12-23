<?php

namespace Drupal\Tests\search_api\Unit\Views;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Cache\Context\ContextCacheKeys;
use Drupal\search_api\Plugin\views\cache\SearchApiTagCache;
use Drupal\search_api\Plugin\views\query\SearchApiQuery;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\Query\ResultSetInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\views\Plugin\views\display\DisplayPluginBase;
use Drupal\views\ViewEntityInterface;
use Drupal\views\ViewExecutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Tests the Search API Views cache plugins with aborted queries.
 *
 * @group search_api
 */
#[Group('search_api')]
#[CoversClass(SearchApiTagCache::class)]
class SearchApiTagCacheTest extends UnitTestCase {

  /**
   * Tests that results of an aborted query are not written to the cache.
   */
  public function testCacheSetSkipsAbortedQuery(): void {
    $search_api_query = $this->createStub(QueryInterface::class);
    $search_api_query->method('getOriginalQuery')
      ->willReturn($this->createStub(QueryInterface::class));

    $query = $this->createStub(SearchApiQuery::class);
    $query->method('getSearchApiQuery')->willReturn($search_api_query);
    $query->method('getSearchApiResults')
      ->willReturn($this->createStub(ResultSetInterface::class));
    $query->method('shouldAbort')->willReturn(TRUE);
    $query->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    $query->method('getCacheContexts')->willReturn([]);
    $query->method('getCacheTags')->willReturn([]);

    $cache = $this->createCachePlugin($query);
    $cache->expects($this->atLeastOnce())->method('cacheSetMaxAge')->willReturn(Cache::PERMANENT);
    $cache->expects($this->atLeastOnce())->method('getCacheTags')->willReturn([]);

    $backend = $this->createMock(CacheBackendInterface::class);
    $backend->expects($this->never())->method('set');
    $cache->setCacheBackend($backend);

    $cache->cacheSet('results');
  }

  /**
   * Tests that the results key can be generated for an aborted query.
   */
  public function testGenerateResultsKeySkipsPreExecuteOnAbortedQuery(): void {
    $search_api_query = $this->createMock(QueryInterface::class);
    $search_api_query->expects($this->never())->method('preExecute');

    $query = $this->createStub(SearchApiQuery::class);
    $query->method('getSearchApiQuery')->willReturn($search_api_query);
    $query->method('shouldAbort')->willReturn(TRUE);

    $cache = $this->createCachePlugin($query);

    $display = $this->createStub(DisplayPluginBase::class);
    $display->display = ['id' => 'block_1'];
    $display->method('getCacheMetadata')->willReturn(new CacheableMetadata());
    $cache->displayHandler = $display;

    $contexts_manager = $this->createStub(CacheContextsManager::class);
    $contexts_manager->method('convertTokensToKeys')
      ->willReturn(new ContextCacheKeys([]));
    $cache->setCacheContextsManager($contexts_manager);

    $this->assertStringStartsWith('test_view:block_1:results:', $cache->generateResultsKey());
  }

  /**
   * Creates a partially mocked cache plugin for the given Views query.
   */
  protected function createCachePlugin(SearchApiQuery $query): SearchApiTagCache&MockObject {
    $storage = $this->createStub(ViewEntityInterface::class);
    $storage->method('id')->willReturn('test_view');
    $view = $this->createStub(ViewExecutable::class);
    $view->storage = $storage;
    $view->build_info = [];

    $cache = $this->getMockBuilder(SearchApiTagCache::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getQuery', 'getView', 'cacheSetMaxAge', 'getCacheTags'])
      ->getMock();
    $cache->expects($this->atLeastOnce())->method('getQuery')->willReturn($query);
    $cache->expects($this->atLeastOnce())->method('getView')->willReturn($view);
    return $cache;
  }

}
