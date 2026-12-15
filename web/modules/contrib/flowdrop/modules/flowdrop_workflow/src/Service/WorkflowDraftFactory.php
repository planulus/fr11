<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Drupal\flowdrop_workflow\Event\WorkflowSaveRequestEvent;
use Drupal\flowdrop_workflow\Utility\InterfaceRequestMapper;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Builds an UNSAVED workflow from the editor's draft.
 *
 * The draft is the body the editor would PUT to save: `name`, `description`,
 * `nodes`, `edges`, `metadata`, `interface`, and the keys other modules read
 * on save (flowdrop_playground's `playground`). It is read exactly as the
 * update route reads it, onto a new, never-saved entity, so the Doctor's
 * diagnostics, which take a {@see WorkflowDefinitionInterface}, run on the
 * draft unchanged. The result is never saved: nothing here, or in what
 * receives it, may call save().
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class WorkflowDraftFactory {

  /**
   * Constructs a WorkflowDraftFactory.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Builds the unsaved workflow for a draft.
   *
   * @param string $id
   *   The id of the workflow the draft belongs to.
   * @param array<string, mixed> $draft
   *   The draft, in the shape of the workflow update request body.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   A new, unsaved workflow carrying the draft.
   *
   * @throws \Drupal\flowdrop\Exception\ApiBadRequestException
   *   When a part of the draft has the wrong shape.
   */
  public function create(string $id, array $draft): WorkflowDefinitionInterface {
    foreach (['nodes', 'edges'] as $key) {
      if (array_key_exists($key, $draft) && !is_array($draft[$key])) {
        throw new ApiBadRequestException(sprintf('draft.%s must be an array', $key), ApiErrorCode::INVALID_REQUEST_BODY);
      }
    }

    $name = $draft['name'] ?? $id;
    $workflow = $this->entityTypeManager->getStorage('flowdrop_workflow')->create([
      'id' => $id,
      'label' => is_string($name) && $name !== '' ? $name : $id,
    ]);
    if (!$workflow instanceof WorkflowDefinitionInterface) {
      throw new \LogicException('The flowdrop_workflow storage did not create a workflow definition.');
    }

    if (isset($draft['description']) && is_string($draft['description'])) {
      $workflow->setDescription($draft['description']);
    }
    $workflow->setNodes(is_array($draft['nodes'] ?? NULL) ? $draft['nodes'] : []);
    $workflow->setEdges(is_array($draft['edges'] ?? NULL) ? $draft['edges'] : []);
    if (isset($draft['metadata']) && is_array($draft['metadata'])) {
      $metadata = [];
      foreach ($draft['metadata'] as $key => $value) {
        $metadata[(string) $key] = $value;
      }
      $workflow->setMetadata($metadata);
    }

    (new InterfaceRequestMapper())->apply($workflow, $draft);

    // Let other modules read their keys of the draft onto it, as a save would
    // (flowdrop_playground's chat settings). The problems a subscriber would
    // refuse the save for are not this API's business: they are findings the
    // diagnostics report on their own.
    $this->eventDispatcher->dispatch(new WorkflowSaveRequestEvent($workflow, $draft));

    return $workflow;
  }

}
