<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityViewBuilder;

/**
 * A view builder whose view() declares a return type.
 */
class TypedTestViewBuilder extends EntityViewBuilder {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A render array for the entity.
   */
  public function view(EntityInterface $entity, $view_mode = 'full', $langcode = NULL): array {
    return parent::view($entity, $view_mode, $langcode);
  }

}
