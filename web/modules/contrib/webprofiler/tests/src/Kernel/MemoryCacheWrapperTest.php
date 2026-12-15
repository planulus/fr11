<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Kernel;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webprofiler\Cache\MemoryCacheBackendWrapper;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that wrapped memory cache bins keep the memory cache interface.
 *
 * @group webprofiler
 * @see https://www.drupal.org/project/webprofiler/issues/3579674
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
class MemoryCacheWrapperTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'tracer',
    'webprofiler',
  ];

  /**
   * Tests the cache.memory service through the WebProfiler cache factory.
   */
  public function testMemoryCacheBin(): void {
    if (!$this->container->hasDefinition('cache.memory')) {
      $this->markTestSkipped('This core version does not define the cache.memory service.');
    }

    $class = $this->container->getDefinition('cache.memory')->getClass();
    if (!\is_a((string) $class, MemoryCacheInterface::class, TRUE)) {
      $this->markTestSkipped('This core version does not declare cache.memory as a memory cache.');
    }

    $cache = $this->container->get('cache.memory');

    self::assertInstanceOf(MemoryCacheBackendWrapper::class, $cache);
    self::assertInstanceOf(MemoryCacheInterface::class, $cache);
  }

}
