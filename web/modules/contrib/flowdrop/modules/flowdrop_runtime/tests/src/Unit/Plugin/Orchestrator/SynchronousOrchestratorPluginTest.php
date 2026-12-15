<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Plugin\Orchestrator;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_runtime\Plugin\Orchestrator\SynchronousOrchestratorPlugin;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Pins the plugin-owned behavior of the synchronous orchestrator wrapper.
 *
 * The plugin itself carries no execution logic — orchestrate() is a pure
 * delegation to the injected SynchronousOrchestrator service, which is
 * already pinned by the Service/Orchestrator test suite. What belongs to
 * the plugin layer, and is otherwise unexecuted, is: which container
 * service create() wires in, that getType() returns the namespaced plugin
 * id verbatim (ORC-1), and the minimal configuration-form contract.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousOrchestratorPlugin::class)]
class SynchronousOrchestratorPluginTest extends UnitTestCase {

  /**
   * Builds a plugin instance over a mocked service.
   *
   * @return array{0: SynchronousOrchestratorPlugin, 1: SynchronousOrchestrator&\PHPUnit\Framework\MockObject\MockObject}
   *   The plugin and the service mock it delegates to.
   */
  private function pluginWithMockService(): array {
    $service = $this->createMock(SynchronousOrchestrator::class);
    $plugin = new SynchronousOrchestratorPlugin([], 'flowdrop_runtime:synchronous', [], $service);
    $plugin->setStringTranslation($this->getStringTranslationStub());
    return [$plugin, $service];
  }

  /**
   * Reads a value at a nested array path, asserting each hop is an array.
   *
   * BuildConfigurationForm()/getDefaultConfiguration() return
   * `array<string, mixed>`, so every nested read is `mixed` to static
   * analysis; this narrows one hop at a time instead of chaining offset
   * access on `mixed`.
   */
  private function nestedValue(mixed $value, int|string ...$path): mixed {
    foreach ($path as $key) {
      $this->assertIsArray($value);
      $this->assertArrayHasKey($key, $value);
      $value = $value[$key];
    }
    return $value;
  }

  /**
   * Create() pulls the synchronous orchestrator service from the container.
   *
   * This is the only DI wiring this plugin owns; getting the service id
   * wrong silently substitutes the wrong execution engine.
   */
  public function testCreatePullsSynchronousOrchestratorFromContainer(): void {
    $service = $this->createMock(SynchronousOrchestrator::class);
    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->once())
      ->method('get')
      ->with('flowdrop_runtime.synchronous_orchestrator')
      ->willReturn($service);

    $plugin = SynchronousOrchestratorPlugin::create($container, [], 'flowdrop_runtime:synchronous', []);

    $this->assertInstanceOf(SynchronousOrchestratorPlugin::class, $plugin);
  }

  /**
   * Orchestrate() is a pure pass-through to the injected service.
   *
   * The plugin must neither alter the request nor the response — the
   * service's return value is the plugin's return value, identically.
   */
  public function testOrchestrateDelegatesToService(): void {
    [$plugin, $service] = $this->pluginWithMockService();

    $request = new OrchestrationRequest('wf_1', 'pipe_1', [], [], []);
    $response = new OrchestrationResponse('exec_1', 'completed', ['ok' => TRUE], 0.5, []);

    $service->expects($this->once())
      ->method('orchestrate')
      ->with($this->identicalTo($request))
      ->willReturn($response);

    $this->assertSame($response, $plugin->orchestrate($request));
  }

  /**
   * GetType() returns the namespaced plugin id verbatim.
   *
   * Covers spec-registry: ORC-1 (each strategy returns its namespaced
   * plugin id verbatim from getType()).
   */
  public function testGetTypeReturnsNamespacedPluginId(): void {
    [$plugin] = $this->pluginWithMockService();

    $this->assertSame('flowdrop_runtime:synchronous', $plugin->getType());
  }

  /**
   * The config form has no fields beyond the base class's shared pair.
   *
   * No strategy-specific fields beyond the shared priority/timeout pair
   * from the base class.
   */
  public function testBuildConfigurationFormAddsOnlyInfoAndCommonFields(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->createMock(FormStateInterface::class);

    $form = $plugin->buildConfigurationForm([], $formState, []);

    $this->assertArrayHasKey('info', $form);
    $this->assertArrayHasKey('priority', $form);
    $this->assertArrayHasKey('timeout', $form);
    $this->assertSame('normal', $this->nestedValue($form, 'priority', '#default_value'));
    $this->assertSame(300, $this->nestedValue($form, 'timeout', '#default_value'));
  }

  /**
   * GetDefaultConfiguration() reports this plugin's own id as the type.
   */
  public function testGetDefaultConfigurationReportsOwnType(): void {
    [$plugin] = $this->pluginWithMockService();

    $defaults = $plugin->getDefaultConfiguration();

    $this->assertSame('flowdrop_runtime:synchronous', $defaults['type']);
    $this->assertSame('normal', $defaults['priority']);
    $this->assertSame(300, $defaults['timeout']);
  }

}
