<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Hook;

use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Entity hook implementations for the flowdrop_pipeline module.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class EntityHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_entity_base_field_info().
   *
   * Adds pipeline_id to flowdrop_job, so a job's pipeline can be queried
   * directly instead of being reached by walking the pipeline's `job_id`
   * reference field (#3592398). The field is additive: `job_id` stays, keeps
   * being written, and nothing that reads it changes.
   *
   * The reference lives here rather than in
   * FlowDropJob::baseFieldDefinitions() because flowdrop_pipeline depends on
   * flowdrop_job, so declaring a reference to `flowdrop_pipeline` on the job
   * entity class would make flowdrop_job impossible to install without
   * flowdrop_pipeline also being enabled — core resolves an entity_reference
   * field's target type eagerly while building the entity schema
   * (EntityReferenceItem::propertyDefinitions()) and throws a FieldException
   * for a target type that is not defined. Exactly the arrangement
   * flowdrop_session already uses for `session_id` on flowdrop_pipeline; see
   * the note beside `tool_plan` in FlowDropPipeline::baseFieldDefinitions().
   *
   * @return array<string, \Drupal\Core\Field\BaseFieldDefinition>
   *   The base field definitions added to the entity type.
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    $fields = [];

    if ($entity_type->id() === 'flowdrop_job') {
      $fields['pipeline_id'] = BaseFieldDefinition::create('entity_reference')
        ->setLabel($this->t('Pipeline'))
        ->setDescription($this->t('The pipeline this job belongs to. Set on creation; NULL only for jobs created before 2.6.0 that the backfill has not reached, or for in-memory runs that have no pipeline entity.'))
        ->setSetting('target_type', 'flowdrop_pipeline')
        ->setSetting('handler', 'default')
        ->setDisplayConfigurable('form', FALSE)
        ->setDisplayConfigurable('view', FALSE);
    }

    return $fields;
  }

  /**
   * Implements hook_ENTITY_TYPE_view_alter() for flowdrop_pipeline.
   *
   * Core titles an entity page by the rendered label field whenever the build
   * has one, and that title wins over the route's title callback. The stored
   * label is a UTC timestamp, and the page is titled by its workflow instead
   * (PipelineController::viewTitle()); the template shows the label itself, so
   * the field is dropped from the full build and the callback decides. Other
   * view modes keep it.
   *
   * @param array<string, mixed> $build
   *   The render array of the entity view.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The pipeline.
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The view display in use.
   */
  #[Hook('flowdrop_pipeline_view_alter')]
  public function pipelineViewAlter(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display): void {
    if (($build['#view_mode'] ?? NULL) === 'full') {
      unset($build['label']);
    }
  }

}
