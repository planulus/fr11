<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Cache;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;

/**
 * Wraps a memory cache backend to track calls to the cache backend.
 *
 * Services that take a memory cache, such as the cache.memory bin, keep the
 * MemoryCacheInterface type when the backend is wrapped.
 */
class MemoryCacheBackendWrapper extends CacheBackendWrapper implements MemoryCacheInterface {

}
