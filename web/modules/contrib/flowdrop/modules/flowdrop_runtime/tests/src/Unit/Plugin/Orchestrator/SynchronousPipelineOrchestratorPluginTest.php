<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Plugin\Orchestrator;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_runtime\Plugin\Orchestrator\SynchronousPipelineOrchestratorPlugin;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Pins the plugin-owned behavior of the synchronous pipeline wrapper.
 *
 * Orchestrate() is a pure delegation to the injected
 * SynchronousPipelineOrchestrator service, already pinned by the
 * SynchronousPipelineOrchestrator*Test suite in Service/Orchestrator. What
 * belongs to the plugin layer, and has no test referencing this class by
 * name at all before this file, is: which container service create() wires
 * in, getType() (ORC-1), the pipeline/jobs/retry configuration-form round
 * trip, and the "reuse mode requires a pipeline id" form validation that
 * this plugin adds on top of the base no-op.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousPipelineOrchestratorPlugin::class)]
class SynchronousPipelineOrchestratorPluginTest extends UnitTestCase {

  /**
   * Builds a plugin instance over a mocked service.
   *
   * @return array{0: SynchronousPipelineOrchestratorPlugin, 1: SynchronousPipelineOrchestrator&MockObject}
   *   The plugin and the service mock it delegates to.
   */
  private function pluginWithMockService(): array {
    $service = $this->createMock(SynchronousPipelineOrchestrator::class);
    $plugin = new SynchronousPipelineOrchestratorPlugin([], 'flowdrop_runtime:synchronous_pipeline', [], $service);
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
   * Create() pulls the synchronous pipeline orchestrator from the container.
   *
   * This is the only DI wiring this plugin owns; getting the service id
   * wrong silently substitutes the wrong execution engine.
   */
  public function testCreatePullsSynchronousPipelineOrchestratorFromContainer(): void {
    $service = $this->createMock(SynchronousPipelineOrchestrator::class);
    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->once())
      ->method('get')
      ->with('flowdrop_runtime.synchronous_pipeline_orchestrator')
      ->willReturn($service);

    $plugin = SynchronousPipelineOrchestratorPlugin::create($container, [], 'flowdrop_runtime:synchronous_pipeline', []);

    $this->assertInstanceOf(SynchronousPipelineOrchestratorPlugin::class, $plugin);
  }

  /**
   * Orchestrate() is a pure pass-through to the injected service.
   */
  public function testOrchestrateDelegatesToService(): void {
    [$plugin, $service] = $this->pluginWithMockService();

    $request = new OrchestrationRequest('wf_1', 'pipe_1', [], [], []);
    $response = new OrchestrationResponse('exec_1', 'completed', [], 0.2, []);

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

    $this->assertSame('flowdrop_runtime:synchronous_pipeline', $plugin->getType());
  }

  /**
   * The build form carries every strategy section plus the shared pair.
   *
   * Pipeline/jobs/retry sections, plus the shared priority/timeout pair,
   * all defaulted from getDefaultConfiguration().
   */
  public function testBuildConfigurationFormAddsAllStrategySections(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->createMock(FormStateInterface::class);

    $form = $plugin->buildConfigurationForm([], $formState, []);

    $this->assertSame('new', $this->nestedValue($form, 'pipeline', 'pipeline_mode', '#default_value'));
    $this->assertSame('', $this->nestedValue($form, 'pipeline', 'pipeline_id', '#default_value'));
    $this->assertSame(5, $this->nestedValue($form, 'jobs', 'max_concurrent_jobs', '#default_value'));
    $this->assertSame('dependency_order', $this->nestedValue($form, 'jobs', 'job_priority_strategy', '#default_value'));
    $this->assertSame('individual', $this->nestedValue($form, 'retry', 'retry_strategy', '#default_value'));
    $this->assertFalse($this->nestedValue($form, 'retry', 'retry_enabled', '#default_value'));
    $this->assertSame(3, $this->nestedValue($form, 'retry', 'retry_max_attempts', '#default_value'));
    $this->assertSame(5, $this->nestedValue($form, 'retry', 'retry_delay', '#default_value'));
    $this->assertSame('constant', $this->nestedValue($form, 'retry', 'retry_backoff', '#default_value'));
    $this->assertSame('normal', $this->nestedValue($form, 'priority', '#default_value'));
  }

  /**
   * Explicit settings override the defaults the form falls back to.
   */
  public function testBuildConfigurationFormHonorsSuppliedSettings(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->createMock(FormStateInterface::class);

    $form = $plugin->buildConfigurationForm([], $formState, [
      'pipeline_mode' => 'reuse',
      'max_concurrent_jobs' => 12,
      'retry' => ['enabled' => TRUE, 'backoff' => 'exponential'],
    ]);

    $this->assertSame('reuse', $this->nestedValue($form, 'pipeline', 'pipeline_mode', '#default_value'));
    $this->assertSame(12, $this->nestedValue($form, 'jobs', 'max_concurrent_jobs', '#default_value'));
    $this->assertTrue($this->nestedValue($form, 'retry', 'retry_enabled', '#default_value'));
    $this->assertSame('exponential', $this->nestedValue($form, 'retry', 'retry_backoff', '#default_value'));
  }

  /**
   * Reuse mode with a pipeline id passes validation untouched.
   */
  public function testValidateConfigurationFormPassesWhenReuseModeHasPipelineId(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->formStateWith([
      'pipeline' => ['pipeline_mode' => 'reuse', 'pipeline_id' => 'pipe_9'],
    ]);

    $formState->expects($this->never())->method('setErrorByName');

    $plugin->validateConfigurationForm([], $formState);
  }

  /**
   * Reuse mode without a pipeline id is rejected with a named form error.
   *
   * This validation is entirely plugin-owned: the base class's
   * validateConfigurationForm() is a documented no-op, so every assertion
   * here exercises logic only this subclass adds.
   */
  public function testValidateConfigurationFormRejectsReuseModeWithoutPipelineId(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->formStateWith([
      'pipeline' => ['pipeline_mode' => 'reuse', 'pipeline_id' => ''],
    ]);

    $formState->expects($this->once())
      ->method('setErrorByName')
      ->with(
        'orchestrator_settings][pipeline][pipeline_id',
        $this->isInstanceOf(\Stringable::class),
      );

    $plugin->validateConfigurationForm([], $formState);
  }

  /**
   * New mode never requires a pipeline id.
   *
   * Regardless of whether one happens to be present.
   */
  public function testValidateConfigurationFormIgnoresPipelineIdInNewMode(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->formStateWith([
      'pipeline' => ['pipeline_mode' => 'new', 'pipeline_id' => ''],
    ]);

    $formState->expects($this->never())->method('setErrorByName');

    $plugin->validateConfigurationForm([], $formState);
  }

  /**
   * A missing `orchestrator_settings` value degrades to the no-id case.
   *
   * Rather than fataling on array access against a non-array.
   */
  public function testValidateConfigurationFormToleratesMissingSettings(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('getValue')->with('orchestrator_settings')->willReturn(NULL);

    $formState->expects($this->never())->method('setErrorByName');

    $plugin->validateConfigurationForm([], $formState);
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
      'priority' => 'critical',
      'timeout' => '600',
      'pipeline' => ['pipeline_mode' => 'singleton', 'pipeline_id' => 'pipe_2'],
      'jobs' => ['max_concurrent_jobs' => '20', 'job_priority_strategy' => 'fifo'],
      'retry' => [
        'retry_strategy' => 'pipeline',
        'retry_enabled' => '1',
        'retry_max_attempts' => '9',
        'retry_delay' => '2',
        'retry_backoff' => 'linear',
      ],
    ]);

    $config = $plugin->submitConfigurationForm([], $formState);

    $this->assertSame('critical', $config['priority']);
    $this->assertSame(600, $config['timeout']);
    $this->assertSame('singleton', $config['pipeline_mode']);
    $this->assertSame('pipe_2', $config['pipeline_id']);
    $this->assertSame(20, $config['max_concurrent_jobs']);
    $this->assertSame('fifo', $config['job_priority_strategy']);
    $this->assertSame('pipeline', $config['retry_strategy']);
    $this->assertSame([
      'enabled' => TRUE,
      'max_attempts' => 9,
      'delay' => 2,
      'backoff' => 'linear',
    ], $config['retry']);
  }

  /**
   * A missing `orchestrator_settings` value degrades to the defaults.
   *
   * Rather than fataling on array access against a non-array.
   */
  public function testSubmitConfigurationFormFallsBackWhenValuesAreNotAnArray(): void {
    [$plugin] = $this->pluginWithMockService();
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('getValue')->with('orchestrator_settings')->willReturn(NULL);

    $config = $plugin->submitConfigurationForm([], $formState);

    $this->assertSame('new', $config['pipeline_mode']);
    $this->assertSame('', $config['pipeline_id']);
    $this->assertSame(5, $config['max_concurrent_jobs']);
    $this->assertSame('dependency_order', $config['job_priority_strategy']);
    $this->assertSame('individual', $config['retry_strategy']);
    $this->assertSame([
      'enabled' => FALSE,
      'max_attempts' => 3,
      'delay' => 5,
      'backoff' => 'constant',
    ], $config['retry']);
  }

  /**
   * GetDefaultConfiguration() reports the plugin's own id and full shape.
   *
   * The full strategy-specific default shape covers pipeline/jobs/retry.
   */
  public function testGetDefaultConfigurationReportsOwnTypeAndFullShape(): void {
    [$plugin] = $this->pluginWithMockService();

    $defaults = $plugin->getDefaultConfiguration();

    $this->assertSame('flowdrop_runtime:synchronous_pipeline', $defaults['type']);
    $this->assertSame('new', $defaults['pipeline_mode']);
    $this->assertSame(5, $defaults['max_concurrent_jobs']);
    $this->assertSame('dependency_order', $defaults['job_priority_strategy']);
    $this->assertSame('individual', $defaults['retry_strategy']);
    $this->assertSame([
      'enabled' => FALSE,
      'max_attempts' => 3,
      'delay' => 5,
      'backoff' => 'constant',
    ], $defaults['retry']);
  }

}
