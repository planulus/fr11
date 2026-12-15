<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Service\MessageProcessorInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Queue worker for fire-and-forget workflow execution.
 *
 * Processes queued workflows that were submitted via fire-and-forget mode.
 * This allows the parent workflow to complete without waiting for child
 * workflows to finish.
 *
 * @QueueWorker(
 *   id = "workflow_executor_queue",
 *   title = @Translation("Workflow Executor Queue"),
 *   cron = {"time" = 120}
 * )
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class WorkflowExecutionQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs a WorkflowExecutionQueueWorker object.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_session\Room\RoomRepositoryInterface $roomRepository
   *   Creates the run's session.
   * @param \Drupal\flowdrop_session\Service\MessageProcessorInterface $messageProcessor
   *   The message processor for workflow execution.
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_workflow_executor logger channel.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Posts the trigger message.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected RoomRepositoryInterface $roomRepository,
    protected MessageProcessorInterface $messageProcessor,
    protected LoggerInterface $logger,
    protected RoomWriterInterface $roomWriter,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get("entity_type.manager"),
      $container->get(RoomRepositoryInterface::class),
      $container->get("flowdrop_session.execution_service"),
      $container->get("logger.channel.flowdrop_workflow_executor"),
      $container->get(RoomWriterInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @param array{workflow_id: string, input_data: array<string, mixed>, parent_context: array<string, mixed>} $data
   *   The queue item data.
   */
  public function processItem($data): void {
    $workflowId = $data["workflow_id"] ?? "";
    $inputData = $data["input_data"] ?? [];
    $parentContext = $data["parent_context"] ?? [];
    $toolBinding = $data[WorkflowExecutionService::TOOL_BINDING_METADATA_KEY] ?? NULL;

    if (empty($workflowId)) {
      $this->logger->error("Queue item missing workflow_id.");
      return;
    }

    // Load the workflow.
    $workflow = $this->entityTypeManager
      ->getStorage("flowdrop_workflow")
      ->load($workflowId);

    if (!$workflow instanceof WorkflowDefinitionInterface) {
      $this->logger->error("Workflow not found: @id", ["@id" => $workflowId]);
      return;
    }

    try {
      // Build metadata for the session.
      $workflowChain = $parentContext["workflow_chain"] ?? [];
      $currentDepth = $parentContext["execution_depth"] ?? 1;

      $metadata = [
        "workflow_executor_input" => $inputData,
        "workflow_executor_parent_context" => [
          "execution_depth" => $currentDepth,
          "workflow_chain" => $workflowChain,
          "queued_execution" => TRUE,
        ],
      ];

      // Create the playground session.
      $sessionName = "WorkflowExecutor (queued): {$workflow->label()}";
      $session = $this->roomRepository->create(
        RoomSpec::forWorkflow($workflow)->named($sessionName)->meta($metadata),
      );

      // The triggering message. No person typed it, so it is the engine's.
      $messageMetadata = [
        "inputs" => $inputData,
        "triggered_by" => "workflow_executor_queue",
      ];
      // The caller's tool binding (already authorized when the item was
      // queued) rides on the trigger message, where the session path lifts
      // it into the orchestration options.
      if (is_array($toolBinding)) {
        $messageMetadata[WorkflowExecutionService::TOOL_BINDING_METADATA_KEY] = $toolBinding;
      }
      $message = $this->roomWriter->post(
        $session,
        MessageDraft::user("Execute workflow (queued)")->from(Origin::Engine)->meta($messageMetadata),
      );

      // IMPORTANT: Call processMessage to actually execute the workflow.
      // This goes through the orchestrator and creates a pipeline entity
      // that shows up in /admin/flowdrop/pipelines.
      $this->messageProcessor->processMessage($message);

      $this->logger->info("Executed queued workflow '@workflow' (session: @session)", [
        "@workflow" => $workflow->label(),
        "@session" => $session->id(),
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to execute queued workflow '@workflow': @message", [
        "@workflow" => $workflowId,
        "@message" => $e->getMessage(),
      ]);
      // Re-throw to mark item as failed and retry.
      throw $e;
    }
  }

}
