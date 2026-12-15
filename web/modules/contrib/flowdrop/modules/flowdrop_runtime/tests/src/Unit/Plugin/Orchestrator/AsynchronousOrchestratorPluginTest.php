<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Plugin\Orchestrator;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_runtime\Plugin\Orchestrator\AsynchronousOrchestratorPlugin;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Pins the plugin-owned behavior of the asynchronous orchestrator wrapper.
 *
 * Orchestrate() is a pure delegation to the injected AsynchronousOrchestrator
 * service (already pinned by AsynchronousOrchestratorQueuedResponseTest and
 * siblings in Service/Orchestrator). What the plugin layer owns instead, and
 * is otherwise unexecuted, is: which container service create() wires in,
 * getType() (ORC-1), and the queue/pipeline/retry/jitter configuration-form
 * round trip — building defaults, reading submitted values back with type
 * coercion and malformed-input tolerance. None of that reaches the service.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(AsynchronousOrchestratorPlugin::class)]
class AsynchronousOrchestratorPluginTest extends UnitTestCase {

  /**
   * Builds a plugin instance over a mocked service.
   *
   * @return array{0: AsynchronousOrchestratorPlugin, 1: AsynchronousOrchestrator&MockObject}
   *   The plugin and the service mock it delegates to.
   */
  private function pluginWithMockService(): array {
    $service = $this->createMock(AsynchronousOrchestrator::class);
    $plugin = new AsynchronousOrchestratorPlugin([], 'flowdrop_runtime:asynchronous', [], $service);
    $plugin->setStringTranslation($this->getStringTranslationStub());
    return [$plugin, $service];
  }

  /**
   * Builds a form-state mock returning the given `orchestrator_settings`.
   *
   * @param array<string, mixed> $values
   *   The value tree `getValue('orchestrator_settings')` should return.
   */
  private function formStateWith(array $values): FormStateInterface&MockObject {
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('getValue')
      ->with('orchestrator_settings')
      ->willReturn($values);
    return $formState;
  }

  /**
   * Reads a value at a nested array path, asserting each hop is an array.
   *
   * BuildConfigurationForm()/submitConfigurationForm()/
   * getDefaultConfiguration() all return `array<string, mixed>`, so every
   * nested read is `mixed` to static analysis; this narrows one hop at a
   * time instead of chaining offset access on `mixed`.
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
   * Create() pulls the asynchronous orchestrator service from the container.
   *
   * This is the only DI wiring this plugin owns; getting the service id
   * wrong silently substitutes the wrong execution engine.
   */
  public function testCreatePullsAsynchronousOrchestratorFromContainer(): void {
    $service = $this->createMock(AsynchronousOrchestrator::class);
    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->once())
      ->method('get')
      ->with('flowdrop_runtime.asynchronous_orchestrator')
      ->willReturn($service);

    $plugin = AsynchronousOrchestratorPlugin::create($container, [], 'flowdrop_runtime:asynchronous', []);

    $this->assertInstanceOf(AsynchronousOrchestratorPlugin::class, $plugin);
  }

  /**
   * Orchestrate() is a pure pass-through to the injected service.
   */
  public function testOrchestrateDelegatesToService(): void {
    [$plugin, $service] = $this->pluginWithMockService();

    $request = new OrchestrationRequest('wf_1', 'pipe_1', [], [], []);
    $response = new OrchestrationResponse('exec_1', 'queued', [], 0.0, []);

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

    $this->assertSame('flowdrop_runtime:asynchronous', $plugin->getType());
  }

  /**
   * The build form carries every strategy section plus the shared pair.
   *
   * Queue/pipeline/retry/jitter sections, plus the shared priority/timeout
   * pair, all defaulted from getDefaultConfiguration().
   */
  public function testBuildConfigurationFormAddsAllStrategySections(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->createMock(FormStateInterface::class);

    $form = $plugin->buildConfigurationForm([], $formState, []);

    $this->assertSame('', $this->nestedValue($form, 'queue', 'queue_name', '#default_value'));
    $this->assertSame(10, $this->nestedValue($form, 'queue', 'batch_size', '#default_value'));
    $this->assertSame('new', $this->nestedValue($form, 'pipeline', 'pipeline_mode', '#default_value'));
    $this->assertSame('skip', $this->nestedValue($form, 'pipeline', 'overlap_policy', '#default_value'));
    $this->assertTrue($this->nestedValue($form, 'retry', 'retry_enabled', '#default_value'));
    $this->assertSame(3, $this->nestedValue($form, 'retry', 'retry_max_attempts', '#default_value'));
    $this->assertFalse($this->nestedValue($form, 'jitter', 'jitter_enabled', '#default_value'));
    $this->assertSame(0, $this->nestedValue($form, 'jitter', 'jitter_min_seconds', '#default_value'));
    $this->assertSame(30, $this->nestedValue($form, 'jitter', 'jitter_max_seconds', '#default_value'));
    $this->assertSame('normal', $this->nestedValue($form, 'priority', '#default_value'));
  }

  /**
   * Explicit settings override the defaults the form falls back to.
   */
  public function testBuildConfigurationFormHonorsSuppliedSettings(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->createMock(FormStateInterface::class);

    $form = $plugin->buildConfigurationForm([], $formState, [
      'queue_name' => 'custom_queue',
      'batch_size' => 25,
      'retry' => ['enabled' => FALSE],
    ]);

    $this->assertSame('custom_queue', $this->nestedValue($form, 'queue', 'queue_name', '#default_value'));
    $this->assertSame(25, $this->nestedValue($form, 'queue', 'batch_size', '#default_value'));
    $this->assertFalse($this->nestedValue($form, 'retry', 'retry_enabled', '#default_value'));
  }

  /**
   * SubmitConfigurationForm() round-trips every section with coercion.
   *
   * Numeric and boolean coercion is applied to submitted string form
   * values.
   */
  public function testSubmitConfigurationFormCoercesSubmittedValues(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->formStateWith([
      'priority' => 'high',
      'timeout' => '120',
      'queue' => ['queue_name' => 'jobs', 'batch_size' => '5'],
      'pipeline' => [
        'pipeline_mode' => 'reuse',
        'pipeline_id' => 'pipe_9',
        'overlap_policy' => 'buffer',
      ],
      'retry' => [
        'retry_enabled' => '1',
        'retry_max_attempts' => '7',
        'retry_delay' => '15',
      ],
      'jitter' => [
        'jitter_enabled' => '1',
        'jitter_min_seconds' => '2',
        'jitter_max_seconds' => '20',
      ],
    ]);

    $config = $plugin->submitConfigurationForm([], $formState);

    $this->assertSame('high', $config['priority']);
    $this->assertSame(120, $config['timeout']);
    $this->assertSame('jobs', $config['queue_name']);
    $this->assertSame(5, $config['batch_size']);
    $this->assertSame('reuse', $config['pipeline_mode']);
    $this->assertSame('pipe_9', $config['pipeline_id']);
    $this->assertSame('buffer', $config['overlap_policy']);
    $this->assertSame([
      'enabled' => TRUE,
      'max_attempts' => 7,
      'delay' => 15,
    ], $config['retry']);
    $this->assertSame([
      'enabled' => TRUE,
      'min_seconds' => 2,
      'max_seconds' => 20,
    ], $config['jitter']);
  }

  /**
   * A missing `orchestrator_settings` value degrades to the defaults.
   *
   * Rather than emitting a warning or fataling on array access against a
   * non-array.
   */
  public function testSubmitConfigurationFormFallsBackWhenValuesAreNotAnArray(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('getValue')->with('orchestrator_settings')->willReturn(NULL);

    $config = $plugin->submitConfigurationForm([], $formState);

    $this->assertSame('', $config['queue_name']);
    $this->assertSame(10, $config['batch_size']);
    $this->assertSame('new', $config['pipeline_mode']);
    $this->assertSame('skip', $config['overlap_policy']);
    $this->assertSame([
      'enabled' => TRUE,
      'max_attempts' => 3,
      'delay' => 60,
    ], $config['retry']);
    $this->assertSame([
      'enabled' => FALSE,
      'min_seconds' => 0,
      'max_seconds' => 30,
    ], $config['jitter']);
  }

  /**
   * GetDefaultConfiguration() reports the plugin's own id and full shape.
   *
   * The full strategy-specific default shape covers
   * queue/pipeline/retry/jitter.
   */
  public function testGetDefaultConfigurationReportsOwnTypeAndFullShape(): void {
    [$plugin] = $this->pluginWithMockService();

    $defaults = $plugin->getDefaultConfiguration();

    $this->assertSame('flowdrop_runtime:asynchronous', $defaults['type']);
    $this->assertSame('', $defaults['queue_name']);
    $this->assertSame(10, $defaults['batch_size']);
    $this->assertSame('new', $defaults['pipeline_mode']);
    $this->assertSame('skip', $defaults['overlap_policy']);
    $this->assertSame([
      'enabled' => TRUE,
      'max_attempts' => 3,
      'delay' => 60,
    ], $defaults['retry']);
    $this->assertSame([
      'enabled' => FALSE,
      'min_seconds' => 0,
      'max_seconds' => 30,
    ], $defaults['jitter']);
  }

}
