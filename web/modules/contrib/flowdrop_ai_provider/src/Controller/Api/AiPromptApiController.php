<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Controller\Api;

use Drupal\ai\Entity\AiPromptInterface;
use Drupal\ai\Entity\AiPromptTypeInterface;
use Drupal\ai\Service\AiPromptManager;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API controller for AI Prompt management.
 *
 * Delegates CRUD operations to the AI module's AiPromptManager service.
 *
 * @internal
 */
final class AiPromptApiController extends ControllerBase {

  use ApiResponseTrait;

  /**
   * Constructs a new AiPromptApiController.
   */
  public function __construct(
    protected readonly AiPromptManager $aiPromptManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('ai.prompt_manager'),
    );
  }

  /**
   * Lists AI prompts, optionally filtered by type.
   */
  public function listPrompts(Request $request): JsonResponse {
    try {
      $type = $request->query->get('type', '');
      $types = array_filter(
        array_map('trim', explode(',', (string) $type)),
      );

      // When no type filter is given, fetch all available types.
      if (empty($types)) {
        $types = array_keys($this->aiPromptManager->getTypes());
      }

      $entities = !empty($types)
        ? $this->aiPromptManager->getPromptsByTypes($types)
        : [];

      $prompts = [];
      foreach ($entities as $entity) {
        if ($entity instanceof AiPromptInterface) {
          $edit_url = '';
          try {
            $edit_url = $entity->toUrl('edit-form')->toString();
          }
          catch (\Exception) {
          }
          $prompts[] = [
            'id' => $entity->id(),
            'label' => $entity->label(),
            'type' => $entity->bundle(),
            'prompt' => $entity->getPrompt(),
            'edit_url' => $edit_url,
          ];
        }
      }

      return $this->successResponse($prompts);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_ai_provider')->error(
        'Error listing AI prompts: @error',
        ['@error' => $e->getMessage()],
      );

      return $this->errorResponse(
        'Failed to list AI prompts',
        Response::HTTP_INTERNAL_SERVER_ERROR,
        ApiErrorCode::INTERNAL_ERROR,
      );
    }
  }

  /**
   * Creates a new AI prompt.
   */
  public function createPrompt(Request $request): JsonResponse {
    try {
      $data = $this->decodeJsonRequest($request);

      if (empty($data['label'])) {
        return $this->errorResponse(
          'Prompt label is required',
          Response::HTTP_BAD_REQUEST,
          ApiErrorCode::INVALID_REQUEST_BODY,
        );
      }

      if (empty($data['prompt'])) {
        return $this->errorResponse(
          'Prompt text is required',
          Response::HTTP_BAD_REQUEST,
          ApiErrorCode::INVALID_REQUEST_BODY,
        );
      }

      $type = $data['type'] ?? 'flowdrop';

      // Verify the prompt type exists.
      $type_entities = $this->aiPromptManager->getTypes();
      if (!isset($type_entities[$type])) {
        return $this->errorResponse(
          "Prompt type '{$type}' does not exist",
          Response::HTTP_BAD_REQUEST,
          ApiErrorCode::INVALID_REQUEST_BODY,
        );
      }

      $workflow_id = (string) ($data['workflowId'] ?? '');
      $id = $data['id'] ?? $this->generateMachineName($data['label'], $workflow_id);

      $entity = $this->aiPromptManager->upsertPrompt([
        'id' => $id,
        'label' => $data['label'],
        'type' => $type,
        'prompt' => $data['prompt'],
      ]);

      $edit_url = '';
      try {
        $edit_url = $entity->toUrl('edit-form')->toString();
      }
      catch (\Exception) {
      }

      return $this->successResponse([
        'id' => $entity->id(),
        'label' => $entity->label(),
        'type' => $entity->bundle(),
        'prompt' => $entity->getPrompt(),
        'edit_url' => $edit_url,
      ], Response::HTTP_CREATED);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_ai_provider')->error(
        'Error creating AI prompt: @error',
        ['@error' => $e->getMessage()],
      );

      return $this->errorResponse(
        'Failed to create AI prompt',
        Response::HTTP_INTERNAL_SERVER_ERROR,
        ApiErrorCode::INTERNAL_ERROR,
      );
    }
  }

  /**
   * Lists available AI prompt types.
   */
  public function listPromptTypes(): JsonResponse {
    try {
      $entities = $this->aiPromptManager->getTypes();

      $types = [];
      foreach ($entities as $entity) {
        if ($entity instanceof AiPromptTypeInterface) {
          $types[] = [
            'id' => $entity->id(),
            'label' => $entity->label(),
            'variables' => $entity->getVariables(),
          ];
        }
      }

      return $this->successResponse($types);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_ai_provider')->error(
        'Error listing AI prompt types: @error',
        ['@error' => $e->getMessage()],
      );

      return $this->errorResponse(
        'Failed to list AI prompt types',
        Response::HTTP_INTERNAL_SERVER_ERROR,
        ApiErrorCode::INTERNAL_ERROR,
      );
    }
  }

  /**
   * Autocomplete search for AI prompts.
   *
   * Returns a flat JSON array compatible with the FormAutocomplete
   * component. Supports label search via ?q= and type filter via ?type=.
   */
  public function autocompletePrompts(Request $request): JsonResponse {
    try {
      $query = mb_strtolower(trim((string) $request->query->get('q', '')));
      $type = $request->query->get('type', '');
      $types = array_filter(
        array_map('trim', explode(',', (string) $type)),
      );

      if (empty($types)) {
        $types = array_keys($this->aiPromptManager->getTypes());
      }

      $entities = !empty($types)
        ? $this->aiPromptManager->getPromptsByTypes($types)
        : [];

      $results = [];
      foreach ($entities as $entity) {
        if (!$entity instanceof AiPromptInterface) {
          continue;
        }
        // Filter by query string if provided.
        if ($query !== '' && !str_contains(mb_strtolower((string) $entity->label()), $query)) {
          continue;
        }
        $results[] = [
          'value' => $entity->id(),
          'label' => $entity->label(),
          'type' => $entity->bundle(),
        ];
      }

      $add_url = '';
      try {
        $add_url = Url::fromRoute('entity.ai_prompt.add_form')->toString();
      }
      catch (\Exception) {
      }

      return new JsonResponse([
        'results' => $results,
        'add_url' => $add_url,
      ]);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_ai_provider')->error(
        'Error searching AI prompts: @error',
        ['@error' => $e->getMessage()],
      );

      return new JsonResponse([
        'results' => [],
        'add_url' => '',
      ], Response::HTTP_INTERNAL_SERVER_ERROR);
    }
  }

  /**
   * Generates a machine name from a human-readable label.
   *
   * When a workflow ID is provided the resulting name follows the pattern
   * `{workflow_id}__{sanitized_label}` (double underscore separator).
   *
   * @param string $label
   *   The human-readable label.
   * @param string $workflow_id
   *   Optional workflow ID to prefix the machine name with.
   *
   * @return string
   *   A machine-safe identifier (max 128 characters).
   */
  protected function generateMachineName(string $label, string $workflow_id = ''): string {
    $machine_name = strtolower($label);
    $machine_name = preg_replace('/[^a-z0-9_]+/', '_', $machine_name);
    $machine_name = trim($machine_name, '_');

    if ($workflow_id !== '') {
      $workflow_part = strtolower($workflow_id);
      $workflow_part = preg_replace('/[^a-z0-9_]+/', '_', $workflow_part);
      $workflow_part = trim($workflow_part, '_');
      $machine_name = $workflow_part . '__' . $machine_name;
    }

    return substr($machine_name, 0, 128);
  }

}
