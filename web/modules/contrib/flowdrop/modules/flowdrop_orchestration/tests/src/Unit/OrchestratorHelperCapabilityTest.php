<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelper;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the definition-driven capability queries.
 *
 * Capability flags live ONLY on the plugin definition (the `Orchestrator`
 * attribute's `capabilities` list); there is no runtime method API for them.
 * These queries gate real behavior — isStateGraph() selects entity
 * checkpoint storage for sessions — so the definition read is pinned here.
 *
 * @group flowdrop_orchestration
 */
#[Group('flowdrop_orchestration')]
#[CoversClass(OrchestratorHelper::class)]
class OrchestratorHelperCapabilityTest extends UnitTestCase {

  /**
   * Builds a helper over a fixed set of plugin definitions.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   Plugin definitions keyed by plugin id.
   *
   * @return \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelper
   *   The helper under test.
   */
  private function helperWithDefinitions(array $definitions): OrchestratorHelper {
    $pluginManager = $this->createMock(OrchestratorPluginManager::class);
    $pluginManager->method('hasDefinition')
      ->willReturnCallback(static fn (string $id): bool => isset($definitions[$id]));
    $pluginManager->method('getDefinition')
      ->willReturnCallback(static fn (string $id): array => $definitions[$id]);

    return new OrchestratorHelper(
      $pluginManager,
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(LoggerInterface::class),
    );
  }

  /**
   * Capability verdicts come from the definition's capabilities list.
   *
   * Covers spec-registry: ORC-5 (capability queries are definition-driven;
   * `stateful` marks the stategraph engine, `synchronous_execution` without
   * `stateful` marks the direct/sync engines).
   */
  public function testCapabilityQueriesAreDefinitionDriven(): void {
    $helper = $this->helperWithDefinitions([
      'stategraph' => ['capabilities' => ['synchronous_execution', 'stateful']],
      'synchronous' => ['capabilities' => ['synchronous_execution']],
      'asynchronous' => ['capabilities' => ['async_execution']],
      'bare' => [],
    ]);

    $this->assertTrue($helper->hasCapability('stategraph', 'stateful'));
    $this->assertFalse($helper->hasCapability('synchronous', 'stateful'));

    $this->assertTrue($helper->isStateGraph('stategraph'));
    $this->assertFalse($helper->isStateGraph('synchronous'));

    // Synchronous means synchronous_execution WITHOUT stateful — the
    // stategraph engine is synchronous in mechanics but must not be treated
    // as the plain sync engine.
    $this->assertTrue($helper->isSynchronous('synchronous'));
    $this->assertFalse($helper->isSynchronous('stategraph'));
    $this->assertFalse($helper->isSynchronous('asynchronous'));

    // A definition without a capabilities list has no capabilities.
    $this->assertFalse($helper->hasCapability('bare', 'synchronous_execution'));
  }

  /**
   * An unknown plugin id has no capabilities.
   *
   * Covers spec-registry: ORC-5 (definition-driven, so no definition means
   * no capabilities).
   */
  public function testUnknownPluginHasNoCapabilities(): void {
    $helper = $this->helperWithDefinitions([]);

    $this->assertFalse($helper->hasCapability('missing', 'stateful'));
    $this->assertFalse($helper->isStateGraph('missing'));
    $this->assertFalse($helper->isSynchronous('missing'));
  }

}
