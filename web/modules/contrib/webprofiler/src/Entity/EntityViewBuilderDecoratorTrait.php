<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

use Drupal\Core\Entity\EntityInterface;

/**
 * Records the entities an entity view builder renders.
 *
 * A class that uses this trait extends an entity view builder class.
 */
trait EntityViewBuilderDecoratorTrait {

  /**
   * The entities this view builder rendered.
   *
   * @var array<int|string, \Drupal\Core\Entity\EntityInterface>
   */
  protected array $webprofilerEntities = [];

  /**
   * Whether view() is running, so viewMultiple() does not record again.
   */
  protected bool $webprofilerInView = FALSE;

  /**
   * Return the entities this view builder rendered.
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   The entities this view builder rendered.
   */
  public function getEntities(): array {
    return $this->webprofilerEntities;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A render array for the entity.
   */
  public function view(EntityInterface $entity, $view_mode = 'full', $langcode = NULL) {
    $this->webprofilerEntities[] = $entity;

    $this->webprofilerInView = TRUE;
    try {
      return parent::view($entity, $view_mode, $langcode);
    }
    finally {
      $this->webprofilerInView = FALSE;
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $entities
   *   An array of entities implementing EntityInterface to view.
   * @param string $view_mode
   *   (optional) The view mode that should be used to render the entity.
   * @param string|null $langcode
   *   (optional) For which language the entity should be rendered, defaults to
   *   the current content language.
   *
   * @return array<int|string, mixed>
   *   A render array for the entities, indexed by the same keys as the
   *   entities array passed in $entities.
   */
  public function viewMultiple(array $entities = [], $view_mode = 'full', $langcode = NULL) {
    if (!$this->webprofilerInView) {
      $this->webprofilerEntities = \array_merge($this->webprofilerEntities, $entities);
    }

    return parent::viewMultiple($entities, $view_mode, $langcode);
  }

}
