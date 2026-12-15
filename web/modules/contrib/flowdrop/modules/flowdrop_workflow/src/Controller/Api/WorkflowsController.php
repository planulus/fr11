<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Controller\Api;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityMalformedException;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Drupal\flowdrop_workflow\Api\WorkflowErrorCode;
use Drupal\flowdrop_workflow\DTO\BundleImportResult;
use Drupal\flowdrop_workflow\Event\WorkflowPayloadEvent;
use Drupal\flowdrop_workflow\Event\WorkflowSaveRequestEvent;
use Drupal\flowdrop_workflow\Service\BundleExporter;
use Drupal\flowdrop_workflow\Service\BundleImporter;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\flowdrop_workflow\Utility\InterfaceRequestMapper;
use Drupal\flowdrop_workflow\Utility\WorkflowInterfaceProjection;
use Drupal\flowdrop_workflow\WorkflowAffordances;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * API controller for workflow management.
 *
 * @phpstan-import-type WorkflowInputPortArray from \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
 * @phpstan-import-type WorkflowOutputPortArray from \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class WorkflowsController extends ControllerBase {

  use ApiResponseTrait {
    successResponse as private traitSuccessResponse;
  }

  /**
   * Deprecation notices the request raised, for the success response.
   *
   * @var list<array{code: string, locator: string, message: string}>
   */
  private array $deprecations = [];

  /**
   * Constructs a WorkflowsController.
   */
  public function __construct(
    private readonly WorkflowValidatorInterface $validator,
    private readonly BundleImporter $bundleImporter,
    private readonly BundleExporter $bundleExporter,
    private readonly NodeMetadataResolver $metadataResolver,
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flowdrop_workflow.validator'),
      $container->get('flowdrop_workflow.bundle_importer'),
      $container->get('flowdrop_workflow.bundle_exporter'),
      $container->get('flowdrop_node_type.metadata_resolver'),
      $container->get('event_dispatcher'),
    );
  }

  /**
   * Get all workflows.
   */
  public function getWorkflows(Request $request): JsonResponse {
    try {
      // Get query parameters. Workflows are config entities, so the query is a
      // config entity query: its condition operator set has no LIKE, and
      // CONTAINS is the spelling of a substring match. It takes the bare term —
      // no LIKE escaping, no '%' wrapping — and matches case-insensitively.
      // Read through the scalar accessor: an array-valued parameter is a
      // malformed request this door can name (API-7), not a server failure.
      $search = $this->scalarQueryParameter($request, 'search') ?? '';
      $limit = (int) ($this->scalarQueryParameter($request, 'limit') ?? 50);
      $offset = (int) ($this->scalarQueryParameter($request, 'offset') ?? 0);

      // Validate parameters.
      $limit = max(1, min(100, $limit));
      $offset = max(0, $offset);

      // Get workflows from entity storage.
      $storage = $this->entityTypeManager()->getStorage('flowdrop_workflow');

      // Compute total count via a separate count query before pagination.
      $countQuery = $storage->getQuery();
      if ($search) {
        $countQuery = $countQuery->condition('label', $search, 'CONTAINS');
      }
      $total = (int) $countQuery
        ->accessCheck(TRUE)
        ->count()
        ->execute();

      // Fetch paginated results.
      $query = $storage->getQuery();
      if ($search) {
        $query = $query->condition('label', $search, 'CONTAINS');
      }

      $ids = $query
        ->sort('changed', 'DESC')
        ->accessCheck(TRUE)
        ->range($offset, $limit)
        ->execute();

      $workflows = $storage->loadMultiple($ids);

      $data = [];
      foreach ($workflows as $workflow) {
        if ($workflow instanceof WorkflowDefinitionInterface) {
          $data[] = $this->buildWorkflowResponseData($workflow);
        }
      }

      return $this->paginatedResponse($data, $total, $limit, $offset);

    }
    catch (BadRequestHttpException $e) {
      // A malformed query parameter, answered in this door's own envelope
      // rather than rethrown. The original reason is gone — the subscriber
      // now converts a thrown 400 too, so rethrowing would no longer lose the
      // body — but the two paths answer in different envelopes, and this is a
      // listing endpoint fdnpm parses as `{success, data}`. Keeping the catch
      // keeps the refusal in the same envelope as the success it replaces.
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, ApiErrorCode::INVALID_QUERY_PARAMETER);
    }
    catch (HttpExceptionInterface $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop')->error('Error fetching workflows: @error', ['@error' => $e->getMessage()]);

      return $this->errorResponse('Failed to fetch workflows', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Create a new workflow.
   */
  public function createWorkflow(Request $request): JsonResponse {
    try {
      $data = $this->decodeJsonRequest($request);

      // Validate required fields.
      if (empty($data['name']) || !is_string($data['name'])) {
        throw new ApiBadRequestException('Workflow name is required', ApiErrorCode::INVALID_REQUEST_BODY);
      }

      if (strlen($data['name']) > 255) {
        throw new ApiBadRequestException('Workflow name too long (max 255 characters)', ApiErrorCode::INVALID_REQUEST_BODY);
      }

      // Reject if client-supplied ID exists (prevents silent overwrite).
      $clientId = $data['id'] ?? NULL;
      $clientId = is_string($clientId) ? $clientId : (is_int($clientId) ? (string) $clientId : '');
      if ($clientId !== '') {
        $existing = $this->entityTypeManager()->getStorage('flowdrop_workflow')->load($clientId);
        if ($existing) {
          return $this->errorResponse('A workflow with this ID already exists', Response::HTTP_CONFLICT, WorkflowErrorCode::WORKFLOW_ID_CONFLICT);
        }
      }

      $description = $data['description'] ?? '';

      // Create workflow entity.
      $workflow = $this->entityTypeManager()->getStorage('flowdrop_workflow')->create([
        'id' => $clientId !== '' ? $clientId : $this->generateWorkflowId(),
        'label' => trim($data['name']),
        'description' => is_string($description) ? trim($description) : '',
        'nodes' => $data['nodes'] ?? [],
        'edges' => $data['edges'] ?? [],
        'metadata' => $data['metadata'] ?? [],
        'uid' => $this->currentUser()->id(),
      ]);

      if (!$workflow instanceof WorkflowDefinitionInterface) {
        throw new EntityMalformedException("Workflow creation failed");
      }

      $this->applyInterface($workflow, $data);

      if ($refused = $this->applySaveRequestEvent($workflow, $data)) {
        return $refused;
      }

      if ($invalid = $this->validateStructure($workflow)) {
        return $invalid;
      }

      $workflow->save();

      return $this->successResponse(
        $this->buildWorkflowResponseData($workflow),
        Response::HTTP_CREATED,
      );

    }
    catch (HttpExceptionInterface $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop')->error('Error creating workflow: @error', ['@error' => $e->getMessage()]);

      return $this->errorResponse('Failed to create workflow', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Get a specific workflow by ID.
   */
  public function getWorkflow(Request $request, string $id): JsonResponse {
    try {
      // Get workflow from entity storage.
      $workflow = $this->entityTypeManager()
        ->getStorage('flowdrop_workflow')
        ->load($id);

      if (!$workflow instanceof WorkflowDefinitionInterface) {
        throw new NotFoundHttpException('Workflow not found');
      }

      return $this->successResponse($this->buildWorkflowResponseData($workflow));

    }
    catch (HttpExceptionInterface $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop')->error('Error fetching workflow: @error', ['@error' => $e->getMessage()]);

      return $this->errorResponse('Failed to fetch workflow', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Update an existing workflow.
   */
  public function updateWorkflow(Request $request, string $id): JsonResponse {
    try {
      $data = $this->decodeJsonRequest($request);

      // Get existing workflow.
      $workflow = $this->entityTypeManager()
        ->getStorage('flowdrop_workflow')
        ->load($id);

      if (!$workflow instanceof WorkflowDefinitionInterface) {
        throw new NotFoundHttpException('Workflow not found');
      }
      // Validate required fields.
      if (empty($data['name']) || !is_string($data['name'])) {
        throw new ApiBadRequestException('Workflow name is required', ApiErrorCode::INVALID_REQUEST_BODY);
      }

      if (strlen($data['name']) > 255) {
        throw new ApiBadRequestException('Workflow name too long (max 255 characters)', ApiErrorCode::INVALID_REQUEST_BODY);
      }

      // A present `revision` must match the loaded stamp before anything is
      // mutated; an absent one keeps today's last-write-wins behaviour.
      // `revision`/`can` are top-level response-only keys — never written
      // into the entity below (setLabel/setNodes/setEdges/setMetadata all
      // read other keys only).
      if (array_key_exists('revision', $data) && (is_string($data['revision']) || is_int($data['revision']))) {
        $sent = (string) $data['revision'];
        $current = (string) $workflow->getChanged();
        if ($sent !== $current) {
          return new JsonResponse([
            'success' => FALSE,
            'error' => 'The workflow changed on the server since it was loaded; reload before saving',
            'error_code' => WorkflowErrorCode::CONFLICT,
            'details' => [
              'current' => $current,
              'sent' => $sent,
            ],
          ], Response::HTTP_CONFLICT);
        }
      }

      // Update workflow fields.
      $workflow->setLabel($data['name']);
      if (isset($data['description']) && is_string($data['description'])) {
        $workflow->setDescription($data['description']);
      }

      if (isset($data['nodes'])) {
        $workflow->setNodes($data['nodes']);
      }
      if (isset($data['edges'])) {
        $workflow->setEdges($data['edges']);
      }
      if (isset($data['metadata']) && is_array($data['metadata'])) {
        $metadata = [];
        foreach ($data['metadata'] as $key => $value) {
          $metadata[(string) $key] = $value;
        }
        $workflow->setMetadata($metadata);
      }

      $this->applyInterface($workflow, $data);

      if ($refused = $this->applySaveRequestEvent($workflow, $data)) {
        return $refused;
      }

      if ($invalid = $this->validateStructure($workflow)) {
        return $invalid;
      }

      $workflow->save();

      return $this->successResponse($this->buildWorkflowResponseData($workflow));

    }
    catch (HttpExceptionInterface $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop')->error('Error updating workflow: @error', ['@error' => $e->getMessage()]);

      return $this->errorResponse('Failed to update workflow', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Delete a workflow.
   */
  public function deleteWorkflow(Request $request, string $id): JsonResponse {
    try {
      // Get existing workflow.
      $workflow = $this->entityTypeManager()
        ->getStorage('flowdrop_workflow')
        ->load($id);

      if (!$workflow) {
        throw new NotFoundHttpException('Workflow not found');
      }

      // Delete the workflow.
      $workflow->delete();

      return $this->successResponse(NULL);

    }
    catch (HttpExceptionInterface $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop')->error('Error deleting workflow: @error', ['@error' => $e->getMessage()]);

      return $this->errorResponse('Failed to delete workflow', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Runs the shared structural validator over a prospective workflow.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The unsaved workflow to validate.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   A 422 response describing the failures, or NULL when the workflow is
   *   structurally valid.
   */
  protected function validateStructure(WorkflowDefinitionInterface $workflow): ?JsonResponse {
    $result = $this->validator->validate(
      $workflow->getNodes(),
      $workflow->getEdges(),
      $workflow->getInputPorts(),
      $workflow->getOutputPorts(),
    );
    if ($result->isValid()) {
      return NULL;
    }

    return new JsonResponse([
      'success' => FALSE,
      'error' => 'Workflow validation failed',
      'error_code' => ApiErrorCode::VALIDATION_FAILED,
      'details' => array_map(
        static fn (array $error): array => [
          'code' => $error['code'],
          'message' => $error['message'],
          'locator' => $error['parameter'],
        ],
        $result->toArray()['errors'],
      ),
    ], Response::HTTP_UNPROCESSABLE_ENTITY);
  }

  /**
   * Lets other modules apply their own request keys before the one save.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The unsaved workflow, the request's own keys already applied.
   * @param array<string, mixed> $data
   *   The decoded request body.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   A 422 response listing the subscribers' problems (the shape the
   *   structural validator answers with), or NULL when none refused.
   */
  private function applySaveRequestEvent(WorkflowDefinitionInterface $workflow, array $data): ?JsonResponse {
    $event = new WorkflowSaveRequestEvent($workflow, $data);
    $this->eventDispatcher->dispatch($event);
    if ($event->problems() === []) {
      return NULL;
    }

    return new JsonResponse([
      'success' => FALSE,
      'error' => 'Workflow validation failed',
      'error_code' => ApiErrorCode::VALIDATION_FAILED,
      'details' => $event->problems(),
    ], Response::HTTP_UNPROCESSABLE_ENTITY);
  }

  /**
   * Generate a unique workflow ID.
   *
   * @return string
   *   A unique workflow ID.
   */
  protected function generateWorkflowId(): string {
    return 'workflow_' . bin2hex(random_bytes(8));
  }

  /**
   * Builds the nine-key workflow object every read surface publishes.
   *
   * The sole builder for the shape STORE-14 pins across the list, create,
   * read and update surfaces — `nodes` enriched, `metadata` the read-side
   * value, and an `interface` key appended when the workflow declares ports.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to describe.
   *
   * @return array<string, mixed>
   *   The response data for this workflow.
   */
  private function buildWorkflowResponseData(WorkflowDefinitionInterface $workflow): array {
    $data = [
      'id' => $workflow->id(),
      'name' => $workflow->label(),
      'description' => $workflow->getDescription(),
      'nodes' => $this->metadataResolver->enrichNodes($workflow->getNodes()),
      'edges' => $workflow->getEdges(),
      'metadata' => $workflow->getClientMetadata(),
      'created' => $workflow->getCreated(),
      'changed' => $workflow->getChanged(),
      'uid' => $workflow->getUid(),
      // The loaded revision stamp; the client sends it back on save so a
      // stale PUT can be refused with CONFLICT instead of silently winning.
      'revision' => (string) $workflow->getChanged(),
      // What this user may do, mirroring the update and run routes' permission
      // lists (see WorkflowAffordances); the editor page publishes the same.
      'can' => WorkflowAffordances::forUser($this->currentUser()),
    ];

    $interface = WorkflowInterfaceProjection::fromWorkflow($workflow);
    if ($interface !== NULL) {
      $data['interface'] = $interface;
    }

    // Keys other modules publish (flowdrop_playground adds `playground`).
    $event = new WorkflowPayloadEvent($workflow);
    $this->eventDispatcher->dispatch($event);

    return $event->applyTo($data);
  }

  /**
   * Rewrites the workflow's port lists from a request body's `interface` key.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow being created or updated.
   * @param array<string, mixed> $data
   *   The decoded request body.
   *
   * @see \Drupal\flowdrop_workflow\Utility\InterfaceRequestMapper::apply()
   */
  private function applyInterface(WorkflowDefinitionInterface $workflow, array $data): void {
    $mapper = new InterfaceRequestMapper();
    $mapper->apply($workflow, $data);
    foreach ($mapper->deprecations() as $deprecation) {
      $this->deprecations[] = $deprecation;
    }
  }

  /**
   * Returns a success response, carrying the request's deprecation notices.
   *
   * @param mixed $data
   *   The response data.
   * @param int $status
   *   The HTTP status code.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The standard envelope, plus a `deprecations` list when the request used
   *   something deprecated (absent otherwise).
   */
  protected function successResponse(mixed $data, int $status = Response::HTTP_OK): JsonResponse {
    $response = $this->traitSuccessResponse($data, $status);
    if ($this->deprecations !== []) {
      $response->setData([
        'success' => TRUE,
        'data' => $data,
        'deprecations' => $this->deprecations,
      ]);
    }
    return $response;
  }

  /**
   * Import a workflow from a signed bundle.
   *
   * Accepts a bundle envelope in the request body. Untrusted/unsigned bundles
   * are rejected unless the caller holds the untrusted-import permission AND
   * sends "confirm_untrusted": true. Pass "dry_run": true (body or query) to
   * preview the capability manifest without writing anything.
   */
  public function importWorkflow(Request $request): JsonResponse {
    try {
      $bundle = $this->decodeJsonRequest($request);

      $dryRunValue = $request->query->has('dry_run')
        ? $this->scalarQueryParameter($request, 'dry_run')
        : ($bundle['dry_run'] ?? FALSE);
      $dryRun = filter_var($dryRunValue, FILTER_VALIDATE_BOOL);
      $allowUntrusted = !empty($bundle['confirm_untrusted'])
        && $this->currentUser()->hasPermission('import untrusted flowdrop_workflow');

      $result = $this->bundleImporter->import($bundle, $dryRun, $allowUntrusted);

      return $this->importResponse($result);
    }
    catch (HttpExceptionInterface $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop')->error('Error importing workflow bundle: @error', ['@error' => $e->getMessage()]);

      return $this->errorResponse('Failed to import workflow bundle', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Export a workflow as an unsigned, portable bundle.
   *
   * The result is an unsigned bundle envelope; signing is a publisher
   * operation performed off-site with a private key, never here.
   */
  public function exportWorkflow(Request $request, string $id): JsonResponse {
    try {
      $workflow = $this->entityTypeManager()->getStorage('flowdrop_workflow')->load($id);
      if (!$workflow instanceof WorkflowDefinitionInterface) {
        throw new NotFoundHttpException('Workflow not found');
      }

      return $this->successResponse($this->bundleExporter->export($workflow));
    }
    catch (HttpExceptionInterface $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop')->error('Error exporting workflow: @error', ['@error' => $e->getMessage()]);

      return $this->errorResponse('Failed to export workflow', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Maps a bundle import result to an HTTP response.
   *
   * @param \Drupal\flowdrop_workflow\DTO\BundleImportResult $result
   *   The import outcome.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response, with a status code reflecting the outcome.
   */
  private function importResponse(BundleImportResult $result): JsonResponse {
    $verification = $result->getVerification();
    $signature = [
      'status' => $verification->getStatus(),
      'key_id' => $verification->getKeyId(),
      'reason' => $verification->getReason(),
    ];
    $manifest = $result->getManifest()?->toArray();

    return match ($result->getStatus()) {
      BundleImportResult::UNSUPPORTED_FORMAT => $this->errorResponse(
        'Unsupported bundle format',
        Response::HTTP_UNPROCESSABLE_ENTITY,
        WorkflowErrorCode::BUNDLE_FORMAT_UNSUPPORTED,
      ),

      BundleImportResult::UNTRUSTED_BLOCKED => new JsonResponse([
        'success' => FALSE,
        'error' => 'Bundle publisher is not trusted',
        'error_code' => WorkflowErrorCode::BUNDLE_PUBLISHER_UNTRUSTED,
        'signature' => $signature,
        'hint' => 'Add the publisher under Trusted Publishers, or resend with "confirm_untrusted": true if you hold the untrusted-import permission.',
      ], Response::HTTP_FORBIDDEN),

      BundleImportResult::INVALID => new JsonResponse([
        'success' => FALSE,
        'error' => 'Workflow validation failed',
        'error_code' => ApiErrorCode::VALIDATION_FAILED,
        'signature' => $signature,
        'details' => array_map(
          static fn (array $error): array => [
            'code' => $error['code'],
            'message' => $error['message'],
            'locator' => $error['parameter'],
          ],
          $result->getValidation()?->toArray()['errors'] ?? [],
        ),
      ], Response::HTTP_UNPROCESSABLE_ENTITY),

      BundleImportResult::MISSING_CAPABILITY => new JsonResponse([
        'success' => FALSE,
        'error' => 'Required processors are not installed',
        'error_code' => WorkflowErrorCode::BUNDLE_CAPABILITY_MISSING,
        'signature' => $signature,
        'manifest' => $manifest,
      ], Response::HTTP_UNPROCESSABLE_ENTITY),

      BundleImportResult::CONFLICT => $this->errorResponse(
        'A workflow with this ID already exists',
        Response::HTTP_CONFLICT,
        WorkflowErrorCode::WORKFLOW_ID_CONFLICT,
      ),

      BundleImportResult::PREFLIGHT_OK => $this->successResponse([
        'dry_run' => TRUE,
        'can_apply' => TRUE,
        'signature' => $signature,
        'manifest' => $manifest,
      ]),

      BundleImportResult::APPLIED => $this->successResponse([
        'id' => $result->getWorkflowId(),
        'signature' => $signature,
        'generated_node_types' => $result->getGeneratedNodeTypes(),
        'manifest' => $manifest,
      ], Response::HTTP_CREATED),

      default => $this->errorResponse(
        'Unknown import outcome',
        Response::HTTP_INTERNAL_SERVER_ERROR,
        ApiErrorCode::INTERNAL_ERROR,
      ),
    };
  }

}
