<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration\Unit;

use Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelper;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Pins how "which engine runs this?" is answered when nobody said.
 *
 * The resolution order is a chain of four steps, and every step matters:
 * a presave event must stay synchronous (the entity save is still in
 * flight, so a queued run would observe the pre-save state), then the
 * trigger module's own default, then the site-wide FlowDrop default, and
 * finally the hard-coded asynchronous fallback. An unknown plugin id never
 * fatals — it warns and degrades to the caller's fallback.
 *
 * @group flowdrop_orchestration
 */
#[Group('flowdrop_orchestration')]
#[CoversClass(OrchestratorHelper::class)]
class OrchestratorDefaultResolutionTest extends UnitTestCase {

  /**
   * The plugin ids the stubbed plugin manager knows about.
   */
  private const KNOWN = [
    OrchestratorHelperInterface::SYNCHRONOUS,
    OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
    OrchestratorHelperInterface::ASYNCHRONOUS,
    OrchestratorHelperInterface::STATEGRAPH,
  ];

  /**
   * The last warning the helper logged, if any.
   */
  private ?string $warning = NULL;

  /**
   * Builds a helper over the given config values.
   *
   * @param string|null $triggerDefault
   *   The `flowdrop_trigger.settings:default_orchestrator` value, or NULL.
   * @param string|null $flowdropDefault
   *   The `flowdrop.settings:execution.default_orchestrator` value, or NULL.
   * @param list<string> $known
   *   The plugin ids the manager should report as available.
   *
   * @return \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelper
   *   The helper under test.
   */
  private function helper(
    ?string $triggerDefault = NULL,
    ?string $flowdropDefault = NULL,
    array $known = self::KNOWN,
  ): OrchestratorHelper {
    $pluginManager = $this->createMock(OrchestratorPluginManager::class);
    $pluginManager->method('hasDefinition')
      ->willReturnCallback(static fn (string $id): bool => in_array($id, $known, TRUE));
    $pluginManager->method('createInstance')
      ->willReturnCallback(function (string $id): OrchestratorPluginInterface {
        $plugin = $this->createMock(OrchestratorPluginInterface::class);
        $plugin->method('getType')->willReturn($id);
        return $plugin;
      });

    $configFactory = $this->getConfigFactoryStub([
      'flowdrop_trigger.settings' => $triggerDefault === NULL
        ? []
        : ['default_orchestrator' => $triggerDefault],
      'flowdrop.settings' => $flowdropDefault === NULL
        ? []
        : ['execution' => ['default_orchestrator' => $flowdropDefault]],
    ]);

    $logger = $this->createMock(LoggerInterface::class);
    $logger->method('warning')
      ->willReturnCallback(function (string $message, array $context = []): void {
        $replacements = [];
        foreach ($context as $key => $value) {
          $replacements[(string) $key] = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
        }
        $this->warning = strtr($message, $replacements);
      });

    return new OrchestratorHelper($pluginManager, $configFactory, $logger);
  }

  /**
   * A presave event resolves to synchronous whatever the settings say.
   *
   * Covers spec-registry: ORC-2 (presave wins the resolution chain — the
   * save is still in flight, so the run must happen in-request).
   */
  public function testPresaveEventForcesSynchronous(): void {
    $helper = $this->helper(
      triggerDefault: OrchestratorHelperInterface::ASYNCHRONOUS,
      flowdropDefault: OrchestratorHelperInterface::STATEGRAPH,
    );

    $this->assertSame(
      OrchestratorHelperInterface::SYNCHRONOUS,
      $helper->resolveDefault('entity.node.presave'),
    );
    // Any event carrying ".presave" qualifies; the prefix is not fixed.
    $this->assertSame(
      OrchestratorHelperInterface::SYNCHRONOUS,
      $helper->resolveDefault('flowdrop.custom.presave.something'),
    );
  }

  /**
   * A non-presave event falls to the trigger module's default first.
   *
   * Covers spec-registry: ORC-2 (trigger settings are consulted before the
   * general FlowDrop settings).
   */
  public function testTriggerSettingsWinOverFlowdropSettings(): void {
    $helper = $this->helper(
      triggerDefault: OrchestratorHelperInterface::ASYNCHRONOUS,
      flowdropDefault: OrchestratorHelperInterface::SYNCHRONOUS,
    );

    $this->assertSame(
      OrchestratorHelperInterface::ASYNCHRONOUS,
      $helper->resolveDefault('entity.node.insert'),
    );
    $this->assertSame(OrchestratorHelperInterface::ASYNCHRONOUS, $helper->resolveDefault());
  }

  /**
   * Without a trigger default the general FlowDrop setting decides.
   *
   * Covers spec-registry: ORC-2 (third step of the chain).
   */
  public function testFlowdropSettingsUsedWhenTriggerDefaultAbsent(): void {
    $helper = $this->helper(
      triggerDefault: NULL,
      flowdropDefault: OrchestratorHelperInterface::SYNCHRONOUS,
    );

    $this->assertSame(OrchestratorHelperInterface::SYNCHRONOUS, $helper->resolveDefault());
  }

  /**
   * An unavailable configured id is skipped, not honored.
   *
   * Covers spec-registry: ORC-2 (each configured step must validate before
   * it is accepted, so an uninstalled engine cannot capture the default).
   */
  public function testUnavailableConfiguredDefaultIsSkipped(): void {
    $helper = $this->helper(
      triggerDefault: 'some_module:removed_engine',
      flowdropDefault: OrchestratorHelperInterface::SYNCHRONOUS,
    );

    $this->assertSame(OrchestratorHelperInterface::SYNCHRONOUS, $helper->resolveDefault());
  }

  /**
   * With nothing configured, the default is asynchronous.
   *
   * Covers spec-registry: ORC-2 (final fallback of the chain).
   */
  public function testFallsBackToAsynchronous(): void {
    $helper = $this->helper();

    $this->assertSame(OrchestratorHelperInterface::ASYNCHRONOUS, $helper->resolveDefault());
  }

  /**
   * The stategraph engine is never the globally resolved default.
   *
   * Covers spec-registry: ORC-4 (STATEGRAPH is a caller-supplied default for
   * session/playground runs, never what the global chain resolves to).
   */
  public function testStateGraphIsNotTheGlobalDefault(): void {
    $this->assertNotSame(
      OrchestratorHelperInterface::STATEGRAPH,
      $this->helper()->resolveDefault(),
    );
  }

  /**
   * The shipped configuration answers async for triggers, sync otherwise.
   *
   * Covers spec-registry: ORC-2 (shipped values: flowdrop.settings =
   * synchronous, flowdrop_trigger.settings = asynchronous, so an installed
   * site resolves asynchronous while a site without the trigger module
   * resolves synchronous).
   */
  public function testShippedDefaultsResolveAsDocumented(): void {
    $withTrigger = $this->helper(
      triggerDefault: 'flowdrop_runtime:asynchronous',
      flowdropDefault: 'flowdrop_runtime:synchronous',
    );
    $this->assertSame(OrchestratorHelperInterface::ASYNCHRONOUS, $withTrigger->resolveDefault());

    $withoutTrigger = $this->helper(
      triggerDefault: NULL,
      flowdropDefault: 'flowdrop_runtime:synchronous',
    );
    $this->assertSame(OrchestratorHelperInterface::SYNCHRONOUS, $withoutTrigger->resolveDefault());
  }

  /**
   * An unknown type warns and degrades to the caller's fallback.
   *
   * Covers spec-registry: ORC-3 (unknown type falls back with a warning
   * rather than throwing).
   */
  public function testUnknownTypeFallsBackWithWarning(): void {
    $helper = $this->helper();

    $instance = $helper->getInstance('some_module:gone', OrchestratorHelperInterface::SYNCHRONOUS);

    $this->assertSame(OrchestratorHelperInterface::SYNCHRONOUS, $instance->getType());
    $this->assertNotNull($this->warning);
    $this->assertStringContainsString('some_module:gone', (string) $this->warning);
    $this->assertStringContainsString(OrchestratorHelperInterface::SYNCHRONOUS, (string) $this->warning);
  }

  /**
   * Without an explicit fallback the fallback is asynchronous.
   *
   * Covers spec-registry: ORC-3 (the implicit fallback is ASYNCHRONOUS).
   */
  public function testImplicitFallbackIsAsynchronous(): void {
    $helper = $this->helper();

    $this->assertSame(
      OrchestratorHelperInterface::ASYNCHRONOUS,
      $helper->getInstance('some_module:gone')->getType(),
    );
  }

  /**
   * A missing fallback is a hard error, not a silent no-op.
   *
   * Covers spec-registry: ORC-3 (neither type nor fallback available
   * throws \RuntimeException).
   */
  public function testMissingFallbackThrows(): void {
    $helper = $this->helper(known: []);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Neither orchestrator type 'flowdrop_runtime:asynchronous' nor fallback 'flowdrop_runtime:asynchronous' is available.");

    $helper->getInstance('some_module:gone');
  }

  /**
   * The literal type "default" is resolved through the chain.
   *
   * Covers spec-registry: ORC-2 (the "default" sentinel is resolved by
   * resolveDefault(), so a form-stored "default" tracks configuration).
   */
  public function testDefaultSentinelResolvesThroughTheChain(): void {
    $helper = $this->helper(triggerDefault: OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE);

    $this->assertSame(
      OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
      $helper->getInstance('default')->getType(),
    );
    $this->assertSame(
      OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
      $helper->getInstanceFromSettings(['type' => 'default'])->getType(),
    );
  }

  /**
   * Settings without a type use the caller-supplied default.
   *
   * Covers spec-registry: ORC-4 (the caller's default — STATEGRAPH for
   * sessions — is what an empty settings array resolves to, bypassing the
   * global chain entirely).
   */
  public function testCallerDefaultUsedWhenSettingsCarryNoType(): void {
    $helper = $this->helper(triggerDefault: OrchestratorHelperInterface::ASYNCHRONOUS);

    $this->assertSame(
      OrchestratorHelperInterface::STATEGRAPH,
      $helper->getInstanceFromSettings([], OrchestratorHelperInterface::STATEGRAPH)->getType(),
    );
  }

}
