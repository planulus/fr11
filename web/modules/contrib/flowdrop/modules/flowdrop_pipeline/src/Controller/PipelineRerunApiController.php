<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Queue\QueueFactory;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Service\PipelineRerunService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * API door for re-running a finished pipeline.
 *
 * The JSON counterpart of the admin Re-run confirm form: the same permission
 * (the route's `_permission`) plus update access on the pipeline, the same
 * PipelineRerunService::createRerun() and the same queueing.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PipelineRerunApiController extends ControllerBase {

  use ApiResponseTrait;

  /**
   * Constructs a PipelineRerunApiController.
   */
  public function __construct(
    private readonly PipelineRerunService $rerunService,
    private readonly QueueFactory $queueFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(PipelineRerunService::class),
      $container->get('queue'),
    );
  }

  /**
   * Re-runs a finished pipeline: 202 with the new pipeline's id and status.
   *
   * 404 for an unknown id, 403 without update access to the pipeline, 409
   * when the run is still active or its workflow is gone.
   */
  public function rerun(string $pipeline_id): JsonResponse {
    $pipeline = $this->entityTypeManager()->getStorage('flowdrop_pipeline')->load($pipeline_id);
    if (!$pipeline instanceof FlowDropPipelineInterface) {
      return $this->errorResponse('Pipeline not found', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    }
    if (!$pipeline->access('update')) {
      return $this->errorResponse('Access denied', Response::HTTP_FORBIDDEN, ApiErrorCode::ACCESS_DENIED);
    }

    try {
      $new = $this->rerunService->createRerun($pipeline);
    }
    catch (\RuntimeException $e) {
      return $this->errorResponse($e->getMessage(), Response::HTTP_CONFLICT, NULL);
    }

    $new->markAsStarted();
    $new->save();
    $this->queueFactory->get('flowdrop_runtime_pipeline_execution')->createItem([
      'pipeline_id' => $new->id(),
      'action' => 'execute',
      'timestamp' => time(),
    ]);

    return $this->successResponse([
      'pipeline_id' => (string) $new->id(),
      'status' => $new->getStatus(),
    ], Response::HTTP_ACCEPTED);
  }

}
