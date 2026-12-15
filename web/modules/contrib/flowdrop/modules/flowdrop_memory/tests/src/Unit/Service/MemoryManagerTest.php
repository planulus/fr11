<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\flowdrop_memory\Exception\MemoryBackendException;
use Drupal\flowdrop_memory\Plugin\MemoryBackend\MemoryBackendInterface;
use Drupal\flowdrop_memory\Service\MemoryBackendPluginManager;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests the MemoryManager service.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(MemoryManager::class)]
class MemoryManagerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The plugin manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_memory\Service\MemoryBackendPluginManager>
   */
  private $pluginManager;

  /**
   * The config factory mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Config\ConfigFactoryInterface>
   */
  private $configFactory;

  /**
   * The settings config mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Config\ImmutableConfig>
   */
  private $config;

  /**
   * A backend mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_memory\Plugin\MemoryBackend\MemoryBackendInterface>
   */
  private $backend;

  /**
   * The logger mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * The manager under test.
   *
   * @var \Drupal\flowdrop_memory\Service\MemoryManager
   */
  private MemoryManager $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->pluginManager = $this->prophesize(MemoryBackendPluginManager::class);
    $this->configFactory = $this->prophesize(ConfigFactoryInterface::class);
    $this->config = $this->prophesize(ImmutableConfig::class);
    $this->backend = $this->prophesize(MemoryBackendInterface::class);
    $this->logger = $this->prophesize(LoggerInterface::class);

    $this->configFactory->get('flowdrop_memory.settings')
      ->willReturn($this->config->reveal());

    $this->manager = new MemoryManager(
      $this->pluginManager->reveal(),
      $this->configFactory->reveal(),
      $this->logger->reveal(),
    );
  }

  /**
   * Tests getBackend().
   */
  public function testGetBackendUsesProvidedBackendId(): void {
    $this->config->get('backend_config.entity')->willReturn(NULL);
    $this->pluginManager->createInstance('entity', [])->willReturn($this->backend->reveal());

    $backend = $this->manager->getBackend('entity');

    $this->assertSame($this->backend->reveal(), $backend);
  }

  /**
   * Tests getBackend().
   */
  public function testGetBackendDefaultsToStatic(): void {
    $this->config->get('backend_config.static')->willReturn(NULL);
    $this->pluginManager->createInstance('static', [])->willReturn($this->backend->reveal());

    $backend = $this->manager->getBackend();

    $this->assertSame($this->backend->reveal(), $backend);
  }

  /**
   * Tests getBackend().
   */
  public function testGetBackendPassesBackendConfigToPlugin(): void {
    $this->config->get('backend_config.cached')->willReturn(['cache_bin' => 'render']);
    $this->pluginManager->createInstance('cached', ['cache_bin' => 'render'])
      ->willReturn($this->backend->reveal());

    $backend = $this->manager->getBackend('cached');

    $this->assertSame($this->backend->reveal(), $backend);
  }

  /**
   * Tests getBackend().
   */
  public function testGetBackendCachesInstancePerBackendId(): void {
    $this->config->get('backend_config.static')->willReturn(NULL);
    $this->pluginManager->createInstance('static', [])
      ->willReturn($this->backend->reveal())
      ->shouldBeCalledOnce();

    $first = $this->manager->getBackend('static');
    $second = $this->manager->getBackend('static');

    $this->assertSame($first, $second);
  }

  /**
   * Tests getBackend().
   */
  public function testGetBackendCreatesNewInstanceForDifferentBackendIds(): void {
    $backendA = $this->prophesize(MemoryBackendInterface::class);
    $backendB = $this->prophesize(MemoryBackendInterface::class);

    $this->config->get('backend_config.static')->willReturn(NULL);
    $this->config->get('backend_config.entity')->willReturn(NULL);

    $this->pluginManager->createInstance('static', [])->willReturn($backendA->reveal());
    $this->pluginManager->createInstance('entity', [])->willReturn($backendB->reveal());

    $static = $this->manager->getBackend('static');
    $entity = $this->manager->getBackend('entity');

    $this->assertNotSame($static, $entity);
    $this->assertInstanceOf(MemoryBackendInterface::class, $static);
    $this->assertInstanceOf(MemoryBackendInterface::class, $entity);
  }

  /**
   * Tests get().
   */
  public function testGetProxiesToBackend(): void {
    $this->setupBackend('static');
    $this->backend->get('global', 'scope-1', 'key', NULL)->willReturn('value');

    $result = $this->manager->get('global', 'scope-1', 'key', NULL, 'static');

    $this->assertSame('value', $result);
  }

  /**
   * Tests get().
   */
  public function testGetPassesDefaultToBackend(): void {
    $this->setupBackend('static');
    $this->backend->get('global', '', 'missing', 'fallback')->willReturn('fallback');

    $result = $this->manager->get('global', '', 'missing', 'fallback', 'static');

    $this->assertSame('fallback', $result);
  }

  /**
   * Tests set().
   */
  public function testSetProxiesToBackendWithoutTtl(): void {
    $this->setupBackend('static');
    $this->backend->set('global', '', 'key', 'val', NULL)->shouldBeCalled();

    $this->manager->set('global', '', 'key', 'val', NULL, 'static');
  }

  /**
   * Tests set().
   */
  public function testSetProxiesToBackendWithTtl(): void {
    $this->setupBackend('static');
    $this->backend->set('global', '', 'key', 'val', 300)->shouldBeCalled();

    $this->manager->set('global', '', 'key', 'val', 300, 'static');
  }

  /**
   * Tests set().
   */
  public function testSetThrowsWhenValueExceedsMaxBytes(): void {
    $this->expectException(MemoryBackendException::class);
    $this->expectExceptionMessageMatches('/exceeds the maximum allowed size/');

    $this->backend->set(Argument::cetera())->shouldNotBeCalled();

    $oversized = str_repeat('x', MemoryManager::MAX_VALUE_BYTES + 1);

    $this->setupBackend('static');
    $this->manager->set('global', '', 'key', $oversized, NULL, 'static');
  }

  /**
   * Tests set().
   */
  public function testSetAcceptsValueAtExactMaxBytes(): void {
    $value = str_repeat('x', MemoryManager::MAX_VALUE_BYTES - 2);

    $this->setupBackend('static');
    $this->backend->set('global', '', 'key', $value, NULL)->shouldBeCalled();

    $this->manager->set('global', '', 'key', $value, NULL, 'static');
  }

  /**
   * Tests delete().
   */
  public function testDeleteProxiesToBackend(): void {
    $this->setupBackend('static');
    $this->backend->delete('global', '', 'key')->shouldBeCalled();

    $this->manager->delete('global', '', 'key', 'static');
  }

  /**
   * Tests has().
   */
  public function testHasProxiesToBackendReturningTrue(): void {
    $this->setupBackend('static');
    $this->backend->has('global', '', 'key')->willReturn(TRUE);

    $this->assertTrue($this->manager->has('global', '', 'key', 'static'));
  }

  /**
   * Tests has().
   */
  public function testHasProxiesToBackendReturningFalse(): void {
    $this->setupBackend('static');
    $this->backend->has('global', '', 'key')->willReturn(FALSE);

    $this->assertFalse($this->manager->has('global', '', 'key', 'static'));
  }

  /**
   * Tests keys().
   */
  public function testKeysProxiesToBackend(): void {
    $this->setupBackend('static');
    $this->backend->keys('global', '')->willReturn(['alpha', 'beta']);

    $this->assertSame(['alpha', 'beta'], $this->manager->keys('global', '', 'static'));
  }

  /**
   * Tests clearScope().
   */
  public function testClearScopeProxiesToBackend(): void {
    $this->setupBackend('static');
    $this->backend->clearScope('global', '')->shouldBeCalled();

    $this->manager->clearScope('global', '', 'static');
  }

  /**
   * Sets up the backend mock for a given backend plugin ID.
   *
   * @param string $backendId
   *   The backend plugin ID.
   */
  private function setupBackend(string $backendId): void {
    $this->config->get('backend_config.' . $backendId)->willReturn(NULL);
    $this->config->get('max_value_bytes')->willReturn(NULL);
    $this->config->get('backend_config.' . $backendId . '.max_value_bytes')->willReturn(NULL);
    $this->pluginManager->createInstance($backendId, [])
      ->willReturn($this->backend->reveal());
  }

  /**
   * Tests getMaxValueBytes().
   */
  public function testGetMaxValueBytesFallsBackToTheDefaultWhenAbsent(): void {
    $this->config->get('max_value_bytes')->willReturn(NULL);

    $this->assertSame(MemoryManager::MAX_VALUE_BYTES, $this->manager->getMaxValueBytes());
  }

  /**
   * Tests getMaxValueBytes().
   */
  public function testGetMaxValueBytesFallsBackToTheDefaultForBackendWithNoOverride(): void {
    $this->config->get('max_value_bytes')->willReturn(NULL);
    $this->config->get('backend_config.entity.max_value_bytes')->willReturn(NULL);

    $this->assertSame(MemoryManager::MAX_VALUE_BYTES, $this->manager->getMaxValueBytes('entity'));
  }

  /**
   * Tests getMaxValueBytes().
   */
  public function testGetMaxValueBytesUsesTheFlatSetting(): void {
    $this->config->get('max_value_bytes')->willReturn(2_097_152);

    $this->assertSame(2_097_152, $this->manager->getMaxValueBytes());
  }

  /**
   * Tests getMaxValueBytes().
   */
  public function testGetMaxValueBytesPerBackendOverrideBeatsTheFlatSetting(): void {
    $this->config->get('max_value_bytes')->willReturn(2_097_152);
    $this->config->get('backend_config.entity.max_value_bytes')->willReturn(65_536);

    $this->assertSame(65_536, $this->manager->getMaxValueBytes('entity'));
  }

  /**
   * Tests getMaxValueBytes().
   */
  public function testGetMaxValueBytesWithoutBackendIdIgnoresPerBackendOverrides(): void {
    $this->config->get('max_value_bytes')->willReturn(2_097_152);

    $this->assertSame(2_097_152, $this->manager->getMaxValueBytes());
  }

  /**
   * Tests set().
   */
  public function testSetUsesTheRaisedFlatSettingToPermitLargerValue(): void {
    $this->config->get('backend_config.static')->willReturn(NULL);
    $this->config->get('max_value_bytes')->willReturn(2_097_152);
    $this->config->get('backend_config.static.max_value_bytes')->willReturn(NULL);
    $this->pluginManager->createInstance('static', [])->willReturn($this->backend->reveal());

    $value = str_repeat('x', MemoryManager::MAX_VALUE_BYTES + 1000);
    $this->backend->set('global', '', 'key', $value, NULL)->shouldBeCalled();

    $this->manager->set('global', '', 'key', $value, NULL, 'static');
  }

  /**
   * Tests set().
   */
  public function testSetUsesThePerBackendOverrideEvenBelowTheFlatSetting(): void {
    $this->config->get('backend_config.entity')->willReturn(NULL);
    $this->config->get('max_value_bytes')->willReturn(MemoryManager::MAX_VALUE_BYTES);
    $this->config->get('backend_config.entity.max_value_bytes')->willReturn(1024);
    $this->pluginManager->createInstance('entity', [])->willReturn($this->backend->reveal());

    $this->expectException(MemoryBackendException::class);
    $this->expectExceptionMessageMatches('/exceeds the maximum allowed size of 1024 bytes/');

    $oversized = str_repeat('x', 1025);
    $this->manager->set('global', '', 'key', $oversized, NULL, 'entity');
  }

  /**
   * Tests getMaxValueBytes() with a malformed flat setting.
   *
   * A `settings.php` override is not schema-validated, so a non-numeric
   * value is possible in practice. It must not be silently ignored: a
   * warning is logged once, and the effective limit falls back to the
   * published default.
   */
  public function testGetMaxValueBytesWarnsAndFallsBackForNonNumericFlatValue(): void {
    $this->config->get('max_value_bytes')->willReturn('not-a-number');
    $this->logger->warning(Argument::type('string'), Argument::withEntry('@key', 'max_value_bytes'))
      ->shouldBeCalledOnce();

    $this->assertSame(MemoryManager::MAX_VALUE_BYTES, $this->manager->getMaxValueBytes());
  }

  /**
   * Tests getMaxValueBytes() dedupes the warning across both resolutions.
   *
   * The flat setting is read independently by resolveFlatMaxValueBytes() and
   * resolveMaxValueBytesForBackend() (each memoised under its own key), so
   * without $warnedConfigKeys deduping by config key, asking for both would
   * warn about the same bad `max_value_bytes` twice.
   */
  public function testGetMaxValueBytesWarnsOnceForTheFlatKeySharedByBothResolutions(): void {
    $this->config->get('max_value_bytes')->willReturn('not-a-number');
    $this->config->get('backend_config.entity.max_value_bytes')->willReturn(NULL);
    $this->logger->warning(Argument::type('string'), Argument::withEntry('@key', 'max_value_bytes'))
      ->shouldBeCalledOnce();

    $this->assertSame(MemoryManager::MAX_VALUE_BYTES, $this->manager->getMaxValueBytes());
    $this->assertSame(MemoryManager::MAX_VALUE_BYTES, $this->manager->getMaxValueBytes('entity'));
  }

  /**
   * Tests getMaxValueBytes() accepts a numeric string.
   *
   * `settings.php` values round-trip through PHP arrays, but a value
   * sourced from an environment variable or a YAML override can legitimately
   * arrive as a numeric string rather than an int; that is not the failure
   * mode Finding 2 is about and must keep working.
   */
  public function testGetMaxValueBytesAcceptsNumericStringFlatValue(): void {
    $this->config->get('max_value_bytes')->willReturn('2097152');
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $this->assertSame(2_097_152, $this->manager->getMaxValueBytes());
  }

  /**
   * Tests getMaxValueBytes() with a malformed per-backend override.
   *
   * The same silent-fallback failure mode applies to the per-backend
   * override, not only the flat setting.
   */
  public function testGetMaxValueBytesWarnsAndFallsBackForNonNumericBackendOverride(): void {
    $this->config->get('max_value_bytes')->willReturn(2_097_152);
    $this->config->get('backend_config.entity.max_value_bytes')->willReturn(['unexpected' => 'array']);
    $this->logger->warning(Argument::type('string'), Argument::withEntry('@key', 'backend_config.entity.max_value_bytes'))
      ->shouldBeCalledOnce();

    $this->assertSame(2_097_152, $this->manager->getMaxValueBytes('entity'));
  }

}
