<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Plugin\QueueWorker;

use Drupal\Core\Database\DatabaseException;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\FailureRecorder;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Queue worker for pipeline execution via runtime.
 *
 * Failure policy: a failing item must never take the queue down with it.
 * The orchestrator already catches engine-level failures internally and
 * marks the pipeline FAILED, so an exception reaching this worker is
 * either infrastructure trouble or a broken item:
 *
 * - Malformed payloads, unknown actions and missing pipelines are logged
 *   and consumed — retrying them can never succeed.
 * - Database-layer failures are retried by re-queueing the item with an
 *   attempt counter, capped at MAX_ATTEMPTS; past the cap the pipeline is
 *   marked FAILED so it cannot linger in RUNNING forever.
 * - An item for a run another executor currently holds is delayed
 *   (DelayedRequeueException), never consumed.
 * - Any other throwable marks the pipeline FAILED and consumes the item.
 *
 * SuspendQueueException is deliberately never thrown here: it would halt
 * processing of every other pipeline in the queue for the rest of the
 * cron run over a single bad item.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @QueueWorker(
 * id = "flowdrop_runtime_pipeline_execution",
 * title = @Translation("FlowDrop Runtime Pipeline Execution"),
 * cron = {"time" = 60}
 * )
 */
class PipelineExecutionWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Records pipeline failures so the status change survives a refused save.
   */
  protected FailureRecorderInterface $failureRecorder;

  /**
   * Maximum delivery attempts for an item that hits database-layer errors.
   */
  public const MAX_ATTEMPTS = 3;

  /**
   * Constructs a PipelineExecutionWorker.
   *
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator $asynchronousOrchestrator
   *   The asynchronous orchestrator service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory, used to re-queue retryable items.
   * @param \Drupal\flowdrop_pipeline\Service\FailureRecorderInterface|null $failureRecorder
   *   The failure recorder (optional; defaults to the built-in one).
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorResolver|null $pipelineExecutorResolver
   *   Resolves the engine a resumed run declares (optional; without it a
   *   resume runs through the sync loop).
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    $plugin_definition,
    protected AsynchronousOrchestrator $asynchronousOrchestrator,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected QueueFactory $queueFactory,
    ?FailureRecorderInterface $failureRecorder = NULL,
    protected ?PipelineExecutorResolver $pipelineExecutorResolver = NULL,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->failureRecorder = $failureRecorder ?? new FailureRecorder($loggerFactory->get("flowdrop_runtime"));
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
      $container->get("flowdrop_runtime.asynchronous_orchestrator"),
      $container->get("entity_type.manager"),
      $container->get("logger.factory"),
      $container->get("queue"),
      $container->get("flowdrop_pipeline.failure_recorder"),
      $container->get("flowdrop_runtime.pipeline_executor_resolver"),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $logger = $this->loggerFactory->get("flowdrop_runtime");

    if (!is_array($data) || !isset($data["pipeline_id"])) {
      // A payload without a pipeline id can never become processable —
      // consume it instead of letting it cycle through the queue.
      $logger->error("Discarding malformed pipeline execution item: pipeline_id is required.");
      return;
    }

    $pipeline_id = $data["pipeline_id"];
    if (!is_string($pipeline_id) && !is_int($pipeline_id)) {
      $logger->error("Discarding malformed pipeline execution item: pipeline_id is not scalar.");
      return;
    }
    $action = $data["action"] ?? "execute";
    $rawAttempts = $data["attempts"] ?? 0;
    $attempts = is_numeric($rawAttempts) ? (int) $rawAttempts : 0;

    $pipeline = $this->entityTypeManager->getStorage("flowdrop_pipeline")->load($pipeline_id);
    if (!$pipeline instanceof FlowDropPipelineRuntimeInterface) {
      $logger->warning("Discarding execution item for pipeline @id: pipeline no longer exists.", [
        "@id" => $pipeline_id,
      ]);
      return;
    }

    try {
      $logger->info("Processing pipeline @id with action @action", [
        "@id" => $pipeline_id,
        "@action" => $action,
      ]);

      switch ($action) {
        case "execute":
        case "reevaluate":
          $this->asynchronousOrchestrator->executePipeline($pipeline);
          break;

        case "start":
          $this->asynchronousOrchestrator->startPipeline($pipeline);
          break;

        case "resume":
          // An answer given while another executor held the run (ORC-14).
          $interruptId = $data["interrupt_id"] ?? NULL;
          $jobId = $data["job_id"] ?? NULL;
          $this->asynchronousOrchestrator->resumePipeline(
            $pipeline,
            is_string($interruptId) ? $interruptId : NULL,
            is_numeric($jobId) ? (int) $jobId : NULL,
            $this->pipelineExecutorResolver?->getExecutorForPipeline($pipeline),
          );
          break;

        default:
          // An unknown action will not become valid on retry.
          $logger->error("Discarding execution item for pipeline @id: unknown action @action.", [
            "@id" => $pipeline_id,
            "@action" => $action,
          ]);
          return;
      }

      $logger->info("Successfully processed pipeline @id", ["@id" => $pipeline_id]);
    }
    catch (DelayedRequeueException $e) {
      // The run's claim is held elsewhere (ORC-14): keep the item for later.
      throw $e;
    }
    catch (DatabaseException | \PDOException $e) {
      // Infrastructure failure: worth retrying, but bounded. Re-create the
      // item with an incremented attempt counter (queue items are
      // immutable, so a plain release would retry without ever counting).
      // If createItem itself fails because the database is unreachable,
      // that exception escapes to the queue runner, which keeps the item
      // for a later run — the correct backstop. The rest of the payload
      // travels along: a resume item's interrupt and job ids are what let
      // the retry reset the answered job (INT-3).
      if ($attempts + 1 < self::MAX_ATTEMPTS) {
        $logger->warning("Database failure while processing pipeline @id (attempt @attempt of @max), re-queueing: @message", [
          "@id" => $pipeline_id,
          "@attempt" => $attempts + 1,
          "@max" => self::MAX_ATTEMPTS,
          "@message" => $e->getMessage(),
        ]);
        $this->queueFactory->get("flowdrop_runtime_pipeline_execution")->createItem([
          "pipeline_id" => $pipeline_id,
          "action" => $action,
          "attempts" => $attempts + 1,
        ] + $data);
        return;
      }
      $this->failPipeline($pipeline, $e, sprintf("gave up after %d attempts", self::MAX_ATTEMPTS));
    }
    catch (\Throwable $e) {
      // The orchestrator handles engine failures internally, so anything
      // reaching this point is unexpected. Retrying would not change the
      // outcome: record the terminal state and consume the item.
      $this->failPipeline($pipeline, $e, "unexpected failure");
    }
  }

  /**
   * Marks a pipeline as failed so it does not linger in RUNNING.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline being processed.
   * @param \Throwable $exception
   *   The failure cause.
   * @param string $reason
   *   Short reason recorded in the log entry.
   */
  protected function failPipeline(FlowDropPipelineRuntimeInterface $pipeline, \Throwable $exception, string $reason): void {
    $this->loggerFactory->get("flowdrop_runtime")->error("Pipeline @id failed (@reason): @message", [
      "@id" => $pipeline->id(),
      "@reason" => $reason,
      "@message" => $exception->getMessage(),
    ]);

    $message = "Queue processing failed: " . $exception->getMessage();
    if ($pipeline instanceof EntityInterface) {
      // Fail-safe: the status transition must land even if the message
      // cannot be stored (#3592447).
      $this->failureRecorder->markFailed($pipeline, fn () => $pipeline->save(), $message, $exception);
      return;
    }
    $pipeline->markAsFailed($message);
  }

}
