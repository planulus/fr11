<?php

declare(strict_types=1);

namespace Drupal\flowdrop\ListBuilder;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Filtering, sorting and paging for FlowDrop's config entity lists.
 *
 * Config lists are small, so they load every entity, filter and sort in
 * memory, then cut the page. Sorting goes through ListSort, so it follows the
 * header in any language.
 *
 * Classes using this trait MUST:
 * - Extend \Drupal\Core\Config\Entity\ConfigEntityListBuilder
 * - Have a $requestStack property (RequestStack) and a $pagerManager property
 *   (\Drupal\Core\Pager\PagerManagerInterface)
 * - Implement getSortableFields()
 *
 * @internal
 */
trait FlowDropConfigListBuilderTrait {

  use ListBuilderRequestTrait;

  /**
   * Returns the header fields the list may sort by.
   *
   * @return string[]
   *   The fields; each must be a header's "field".
   */
  abstract protected function getSortableFields(): array;

  /**
   * {@inheritdoc}
   *
   * No query pager: load() filters and sorts the whole set, then pages it. A
   * query pager here would slice to the first page before that, so page 2
   * would come up empty.
   */
  protected function getEntityListQuery(): QueryInterface {
    return $this->getStorage()->getQuery()->accessCheck(TRUE);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   The entities of the current page, filtered and sorted.
   */
  public function load(): array {
    $request = $this->currentRequest();
    /** @var array<int|string, \Drupal\Core\Entity\EntityInterface> $entities */
    $entities = parent::load();
    $entities = $this->filterEntities($entities, $request);

    [$field, $direction] = ListSort::resolve($this->buildHeader(), $request, $this->getSortableFields());
    if ($field !== NULL) {
      $sign = $direction === 'DESC' ? -1 : 1;
      // Stable on equal values: ties keep the entity class's own order.
      $position = array_flip(array_map('strval', array_keys($entities)));
      uasort($entities, function (EntityInterface $a, EntityInterface $b) use ($field, $sign, $position): int {
        $result = $this->sortValue($a, $field) <=> $this->sortValue($b, $field);
        return $result !== 0 ? $sign * $result : $position[(string) $a->id()] <=> $position[(string) $b->id()];
      });
    }

    if (!$this->limit) {
      return $entities;
    }
    $pager = $this->pagerManager->createPager(count($entities), $this->limit);
    return array_slice($entities, $pager->getCurrentPage() * $this->limit, $this->limit, TRUE);
  }

  /**
   * Gives a list's table the sortable header and class.
   *
   * Call it from render() on the parent's table element.
   *
   * @param mixed $table
   *   The table render array from parent::render().
   *
   * @return array<string, mixed>
   *   The table with the sortable header and the sortable-table class.
   */
  protected function sortableTable(mixed $table): array {
    /** @var array<string, mixed> $table */
    $table = is_array($table) ? $table : [];
    $table['#header'] = $this->buildHeader();
    $attributes = is_array($table['#attributes'] ?? NULL) ? $table['#attributes'] : [];
    $classes = is_array($attributes['class'] ?? NULL) ? $attributes['class'] : [];
    $classes[] = 'sortable-table';
    $attributes['class'] = $classes;
    $table['#attributes'] = $attributes;
    return $table;
  }

  /**
   * Drops the entities the request's filters exclude.
   *
   * @param array<int|string, \Drupal\Core\Entity\EntityInterface> $entities
   *   All entities.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request carrying the filter parameters.
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   The entities that pass.
   */
  protected function filterEntities(array $entities, Request $request): array {
    return $entities;
  }

  /**
   * The value an entity sorts by in a column.
   *
   * Labels compare case-insensitively; anything else is read as a config
   * property. Override for computed columns.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param string $field
   *   The header field.
   *
   * @return mixed
   *   The value to compare.
   */
  protected function sortValue(EntityInterface $entity, string $field): mixed {
    if ($field === 'label') {
      return mb_strtolower((string) $entity->label());
    }
    if ($entity instanceof ConfigEntityInterface) {
      $value = $entity->get($field);
      return is_string($value) ? mb_strtolower($value) : $value;
    }
    return NULL;
  }

  /**
   * Searches a needle in a set of strings, case-insensitively.
   *
   * @param string $needle
   *   The search text; empty matches everything.
   * @param array<string|null> $haystacks
   *   The strings to search.
   *
   * @return bool
   *   TRUE when any haystack contains the needle.
   */
  protected static function matchesSearch(string $needle, array $haystacks): bool {
    $needle = mb_strtolower(trim($needle));
    if ($needle === '') {
      return TRUE;
    }
    foreach ($haystacks as $haystack) {
      if ($haystack !== NULL && str_contains(mb_strtolower($haystack), $needle)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
