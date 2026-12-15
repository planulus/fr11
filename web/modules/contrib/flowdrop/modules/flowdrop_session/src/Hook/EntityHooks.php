<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Hook;

use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Entity hook implementations for the flowdrop_session module.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class EntityHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_entity_base_field_info().
   *
   * Adds session_id to flowdrop_pipeline. The reference lives here because
   * flowdrop_session depends on flowdrop_pipeline; declaring it in the
   * pipeline entity class would make pipeline impossible to install without
   * session also being enabled.
   *
   * @return array<string, \Drupal\Core\Field\BaseFieldDefinition>
   *   The base field definitions added to the entity type.
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    $fields = [];

    if ($entity_type->id() === 'flowdrop_pipeline') {
      $fields['session_id'] = BaseFieldDefinition::create('entity_reference')
        ->setLabel($this->t('Session ID'))
        ->setDescription($this->t('The playground session this pipeline belongs to.'))
        ->setSetting('target_type', 'flowdrop_session')
        ->setSetting('handler', 'default')
        ->setDisplayConfigurable('form', TRUE)
        ->setDisplayConfigurable('view', TRUE);
    }

    return $fields;
  }

  /**
   * Implements hook_ENTITY_TYPE_view_alter() for flowdrop_session.
   *
   * Core titles an entity page by the rendered label field whenever the build
   * has one, and that title wins over the route's title callback. The stored
   * name is not a title (SessionController::viewTitle() uses the workflow),
   * so the field is dropped from the full build and the callback decides.
   * Other view modes keep it.
   *
   * @param array<string, mixed> $build
   *   The render array of the entity view.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The session.
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The view display in use.
   */
  #[Hook('flowdrop_session_view_alter')]
  public function sessionViewAlter(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display): void {
    if (($build['#view_mode'] ?? NULL) === 'full') {
      unset($build['name']);
    }
  }

}
