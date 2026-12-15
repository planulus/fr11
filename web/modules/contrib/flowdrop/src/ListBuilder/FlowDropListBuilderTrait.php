<?php

declare(strict_types=1);

namespace Drupal\flowdrop\ListBuilder;

use Drupal\Core\Entity\Query\QueryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Filtering, sorting and paging for FlowDrop's content entity lists.
 *
 * One entity query does it all: the list's filters, the sort the header asks
 * for (through ListSort, so it holds in any language), the id as tiebreaker
 * and the pager. A list adds its filters in applyFilters() and its filter
 * form in filterForm().
 *
 * Classes using this trait MUST:
 * - Extend \Drupal\Core\Entity\EntityListBuilder
 * - Implement getSortableFields()
 * - Set the $requestStack property
 *
 * @internal
 */
trait FlowDropListBuilderTrait {

  use ListBuilderRequestTrait;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected RequestStack $requestStack;

  /**
   * Returns the header fields the list may sort by.
   *
   * @return string[]
   *   The fields; each must be a header's "field".
   */
  abstract protected function getSortableFields(): array;

  /**
   * Adds the list's filter conditions from the request.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $query
   *   The list query.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request carrying the filter parameters.
   */
  protected function applyFilters(QueryInterface $query, Request $request): void {}

  /**
   * The filter form shown above the table, or NULL for none.
   *
   * @return array<string, mixed>|null
   *   The form render array.
   */
  protected function filterForm(): ?array {
    return NULL;
  }

  /**
   * Whether the list query checks entity access.
   *
   * @return bool
   *   TRUE unless a list explains why its route permission is enough.
   */
  protected function checkEntityAccess(): bool {
    return TRUE;
  }

  /**
   * Builds the filtered, sorted and paged list of entity IDs.
   *
   * @return array<int|string>
   *   The entity IDs of the current page.
   */
  protected function getEntityIds(): array {
    $query = $this->buildListQuery();
    if ($this->limit) {
      $query->pager($this->limit);
    }
    /** @var array<int|string> $ids */
    $ids = $query->execute();
    return $ids;
  }

  /**
   * The list query with filters and sort, without a pager.
   *
   * @return \Drupal\Core\Entity\Query\QueryInterface
   *   The query.
   */
  protected function buildListQuery(): QueryInterface {
    $request = $this->currentRequest();
    $query = $this->getStorage()->getQuery()->accessCheck($this->checkEntityAccess());
    $this->applyFilters($query, $request);

    [$field, $direction] = ListSort::resolve($this->buildHeader(), $request, $this->getSortableFields());
    if ($field !== NULL) {
      $query->sort($field, $direction);
    }
    // Rows with the same sort value (saved within the same second) list the
    // newest first, so paging never shows a row twice or skips one.
    $query->sort((string) $this->entityType->getKey('id'), 'DESC');
    return $query;
  }

  /**
   * Counts the entities that pass the list's filters, on all pages.
   *
   * @return int
   *   The count.
   */
  protected function countFiltered(): int {
    $query = $this->getStorage()->getQuery()->accessCheck($this->checkEntityAccess());
    $this->applyFilters($query, $this->currentRequest());
    $count = $query->count()->execute();
    return is_numeric($count) ? (int) $count : 0;
  }

  /**
   * Adds the sortable header and the filter form.
   *
   * @return array<string, mixed>
   *   The render array for the list.
   */
  public function render(): array {
    /** @var array<string, mixed> $build */
    $build = parent::render();

    $table = is_array($build['table'] ?? NULL) ? $build['table'] : [];
    $table['#header'] = $this->buildHeader();
    $attributes = is_array($table['#attributes'] ?? NULL) ? $table['#attributes'] : [];
    $classes = is_array($attributes['class'] ?? NULL) ? $attributes['class'] : [];
    $classes[] = 'sortable-table';
    $attributes['class'] = $classes;
    $table['#attributes'] = $attributes;
    $build['table'] = $table;

    $filterForm = $this->filterForm();
    if ($filterForm !== NULL) {
      $filterForm['#weight'] = -10;
      $build['filter_form'] = $filterForm;
    }
    return $build;
  }

}
