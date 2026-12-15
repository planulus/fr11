<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Hook;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop_ai_provider\Service\AiPromptResolver;

/**
 * Entity hooks for the FlowDrop AI Provider module.
 */
final class EntityHooks {

  public function __construct(
    protected readonly AiPromptResolver $aiPromptResolver,
  ) {
  }

  /**
   * Implements hook_entity_presave().
   *
   * Resolves ai_prompt entity references in the system_prompt field
   * of ai_agent entities before they are saved.
   */
  #[Hook('entity_presave')]
  public function entityPresave(EntityInterface $entity): void {
    if ($entity->getEntityTypeId() !== 'ai_agent') {
      return;
    }

    if (!$entity instanceof FieldableEntityInterface) {
      return;
    }

    $systemPrompt = $entity->get('system_prompt')->getString() ?? '';
    if ($systemPrompt === '' || !$this->aiPromptResolver->isReference($systemPrompt)) {
      return;
    }

    try {
      $resolved = $this->aiPromptResolver->resolve($systemPrompt);
      $entity->set('system_prompt', $resolved);
    }
    catch (\RuntimeException) {
      // Keep the original value if resolution fails.
    }
  }

}
