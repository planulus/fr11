<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Controller\Api;

use Drupal\ai\Guardrail\AiGuardrailRepository;
use Drupal\ai\Guardrail\AiGuardrailSetInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Url;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * API controller for listing AI Guardrail Sets.
 *
 * @internal
 */
final class GuardrailSetApiController extends ControllerBase {

  use ApiResponseTrait;

  public function __construct(
    protected readonly AiGuardrailRepository $guardrailRepository,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(AiGuardrailRepository::class),
      $container->get('logger.factory')->get('flowdrop_ai_provider'),
    );
  }

  /**
   * Autocomplete search for guardrail sets.
   */
  public function autocompleteGuardrailSets(Request $request): JsonResponse {
    try {
      $query = strtolower(trim($request->query->get('q', '')));
      $sets = $this->guardrailRepository->getAllGuardrailSets();
      $results = [];

      foreach ($sets as $set) {
        if ($query === '' || str_contains(strtolower((string) $set->label()), $query)) {
          $results[] = [
            'value' => $set->id(),
            'label' => $set->label(),
          ];
        }
      }

      $add_url = '';
      try {
        $add_url = Url::fromRoute('entity.ai_guardrail_set.add_form')->toString();
      }
      catch (\Exception) {
      }

      return $this->successResponse([
        'results' => $results,
        'add_url' => $add_url,
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error('Guardrail set autocomplete failed: @message', [
        '@message' => $e->getMessage(),
      ]);
      return $this->errorResponse('Failed to search guardrail sets.', JsonResponse::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Returns full details for a single guardrail set.
   */
  public function getGuardrailSet(string $guardrail_set_id): JsonResponse {
    try {
      $set = $this->guardrailRepository->getGuardrailSetById($guardrail_set_id);
      if ($set === NULL) {
        return $this->errorResponse('Guardrail set not found.', JsonResponse::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      [$pre, $post] = $this->loadGuardrailDetails($set);

      $edit_url = '';
      try {
        $edit_url = $set->toUrl('edit-form')->toString();
      }
      catch (\Exception) {
      }

      return $this->successResponse([
        'id' => $set->id(),
        'label' => $set->label(),
        'description' => $set->get('description') ?? '',
        'stop_threshold' => $set->getStopThreshold(),
        'pre_generate_guardrails' => $pre,
        'post_generate_guardrails' => $post,
        'edit_url' => $edit_url,
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to load guardrail set @id: @message', [
        '@id' => $guardrail_set_id,
        '@message' => $e->getMessage(),
      ]);
      return $this->errorResponse('Failed to load guardrail set.', JsonResponse::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Loads guardrail entity details for a guardrail set.
   *
   * Uses ConfigEntityBase::get() to read the guardrail IDs from the
   * exported config structure. The interface methods (getPreGenerateGuardrails
   * / getPostGenerateGuardrails) return instantiated plugin objects, but we
   * need entity metadata (id, label, edit URL) instead.
   *
   * @param \Drupal\ai\Guardrail\AiGuardrailSetInterface $set
   *   The guardrail set entity.
   *
   * @return array{0: array, 1: array}
   *   A tuple of [pre_guardrails, post_guardrails] serialized arrays.
   */
  private function loadGuardrailDetails(AiGuardrailSetInterface $set): array {
    $guardrailStorage = $this->entityTypeManager()->getStorage('ai_guardrail');

    $preIds = $set->get('pre_generate_guardrails')['plugin_id'] ?? [];
    $postIds = $set->get('post_generate_guardrails')['plugin_id'] ?? [];
    $guardrails = $guardrailStorage->loadMultiple(array_unique(array_merge($preIds, $postIds)));

    $pre = [];
    foreach ($preIds as $guardrailId) {
      if (isset($guardrails[$guardrailId])) {
        $pre[] = $this->serializeGuardrail($guardrails[$guardrailId]);
      }
    }

    $post = [];
    foreach ($postIds as $guardrailId) {
      if (isset($guardrails[$guardrailId])) {
        $post[] = $this->serializeGuardrail($guardrails[$guardrailId]);
      }
    }

    return [$pre, $post];
  }

  /**
   * Serializes a guardrail entity to an array.
   *
   * @param \Drupal\Core\Entity\EntityInterface $guardrail
   *   The guardrail entity.
   *
   * @return array{id: string, label: string, edit_url: string}
   *   The serialized guardrail.
   */
  private function serializeGuardrail(EntityInterface $guardrail): array {
    $edit_url = '';
    try {
      $edit_url = $guardrail->toUrl('edit-form')->toString();
    }
    catch (\Exception) {
    }

    return [
      'id' => $guardrail->id(),
      'label' => $guardrail->label(),
      'edit_url' => $edit_url,
    ];
  }

}
