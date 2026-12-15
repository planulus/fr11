<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Plugin\Orchestrator;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_orchestration\Attribute\Orchestrator;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginBase;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Synchronous workflow orchestrator plugin.
 *
 * Executes workflows directly without requiring pipeline entities. Uses the
 * ExecutionGraph for determining execution order and the DependencyGraph for
 * data resolution at runtime.
 *
 * This plugin delegates to the SynchronousOrchestrator service which is
 * configured with all required dependencies including the WorkflowStateManager
 * for snapshot generation.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[Orchestrator(
  id: "synchronous",
  label: new TranslatableMarkup("Synchronous Orchestrator"),
  description: "Executes workflows synchronously with real-time updates",
  capabilities: [
    "synchronous_execution",
    "retry_support",
    "error_recovery",
    "workflow_compilation",
    "direct_execution",
    "interrupt_support",
  ],
)]
class SynchronousOrchestratorPlugin extends OrchestratorPluginBase implements ContainerFactoryPluginInterface {
  /**
   * The underlying synchronous orchestrator service.
   *
   * @var \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator
   */
  protected SynchronousOrchestrator $orchestratorService;

  /**
   * Constructs a new SynchronousOrchestratorPlugin.
   *
   * @param array<string, mixed> $configuration
   *   A configuration array.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator $orchestratorService
   *   The synchronous orchestrator service (fully configured with all deps).
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    SynchronousOrchestrator $orchestratorService,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->orchestratorService = $orchestratorService;
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get("flowdrop_runtime.synchronous_orchestrator"),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function orchestrate(OrchestrationRequest $request): OrchestrationResponse {
    return $this->orchestratorService->orchestrate($request);
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state, array $settings): array {
    // Merge with defaults to ensure all settings have values.
    $settings = array_merge($this->getDefaultConfiguration(), $settings);

    // Synchronous orchestrator has minimal configuration.
    // Just use the common fields (priority, timeout) from parent.
    $form["info"] = [
      "#type" => "markup",
      "#markup" => "<p>" . $this->t("The synchronous orchestrator executes workflows immediately in the current request. It provides real-time updates and is best suited for short-running workflows.") . "</p>",
    ];

    // Add common fields from parent (priority, timeout).
    $form = parent::buildConfigurationForm($form, $form_state, $settings);

    return $form;
  }

}
