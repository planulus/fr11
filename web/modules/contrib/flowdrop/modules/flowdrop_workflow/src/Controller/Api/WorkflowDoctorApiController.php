<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Controller\Api;

use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Drupal\flowdrop_workflow\Api\WorkflowErrorCode;
use Drupal\flowdrop_workflow\Service\WorkflowDraftDoctor;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The workflow Doctor for the editor: diagnose a draft, answer a remedy.
 *
 * Neither route saves anything. They work on the editor's unsaved draft
 * (sent in the body) and answer what the canvas needs: the problems, and the
 * editor operations that apply a remedy. See WorkflowDraftDoctor.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class WorkflowDoctorApiController extends ControllerBase {

  use ApiResponseTrait;

  /**
   * Constructs a WorkflowDoctorApiController.
   */
  public function __construct(
    private readonly WorkflowDraftDoctor $draftDoctor,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('flowdrop_workflow.draft_doctor'));
  }

  /**
   * Diagnoses the draft in the body: `{"problems": [...]}`.
   *
   * The body is the draft, in the shape of the workflow update request body
   * (`name`, `nodes`, `edges`, `metadata`, `interface`, `playground`).
   */
  public function diagnose(Request $request, string $id): JsonResponse {
    $this->requireWorkflow($id);
    $draft = $this->decodeJsonRequest($request);

    return $this->successResponse(['problems' => $this->draftDoctor->diagnose($id, $draft)]);
  }

  /**
   * Answers a remedy as editor operations: `{"operations": [...]}`.
   *
   * The body is `{draft, code, remedy, target, params?}`: the draft, the
   * problem's `code` and `id` (as `target`), the chosen remedy's id and its
   * optional params. Answers 409 when the problem is no longer in the draft.
   */
  public function remedy(Request $request, string $id): JsonResponse {
    $this->requireWorkflow($id);
    $body = $this->decodeJsonRequest($request);

    $draft = $body['draft'] ?? NULL;
    if (!is_array($draft)) {
      throw new ApiBadRequestException('draft must be an object', ApiErrorCode::INVALID_REQUEST_BODY);
    }
    $strings = [];
    foreach (['code', 'remedy', 'target'] as $key) {
      $value = $body[$key] ?? NULL;
      if (!is_string($value) || $value === '') {
        throw new ApiBadRequestException(sprintf('%s is required', $key), ApiErrorCode::INVALID_REQUEST_BODY);
      }
      $strings[$key] = $value;
    }
    $params = $body['params'] ?? [];
    if (!is_array($params)) {
      throw new ApiBadRequestException('params must be an object', ApiErrorCode::INVALID_REQUEST_BODY);
    }
    $draftMap = [];
    foreach ($draft as $key => $value) {
      $draftMap[(string) $key] = $value;
    }
    $paramMap = [];
    foreach ($params as $key => $value) {
      $paramMap[(string) $key] = $value;
    }

    $operations = $this->draftDoctor->remedy($id, $draftMap, $strings['code'], $strings['remedy'], $strings['target'], $paramMap);
    if ($operations === NULL) {
      return $this->errorResponse('The problem is no longer present in the draft; diagnose again.', Response::HTTP_CONFLICT, WorkflowErrorCode::CONFLICT);
    }

    return $this->successResponse(['operations' => $operations]);
  }

  /**
   * Refuses a workflow that does not exist (the draft belongs to a saved one).
   */
  private function requireWorkflow(string $id): void {
    $workflow = $this->entityTypeManager()->getStorage('flowdrop_workflow')->load($id);
    if (!$workflow instanceof WorkflowDefinitionInterface) {
      throw new NotFoundHttpException('Workflow not found');
    }
  }

}
