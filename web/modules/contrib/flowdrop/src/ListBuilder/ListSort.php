<?php

declare(strict_types=1);

namespace Drupal\flowdrop\ListBuilder;

use Drupal\Core\Utility\TableSort;
use Symfony\Component\HttpFoundation\Request;

/**
 * Works out which column an admin list sorts by.
 *
 * Core's TableSort matches the "order" query parameter against the rendered
 * header text, so the lookup holds in every language; the field comes from
 * the header's "field" key. A column that is not in the sortable fields falls
 * back to the header's default ("sort" key).
 *
 * @internal
 */
final class ListSort {

  private function __construct() {}

  /**
   * Resolves the sort field and direction for a list.
   *
   * @param array<string|int, mixed> $header
   *   The list's header, as buildHeader() returns it.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request carrying "order" and "sort".
   * @param string[] $sortable
   *   The fields the list may sort by.
   *
   * @return array{0: string|null, 1: 'ASC'|'DESC'}
   *   The field (NULL when no column applies) and the direction.
   */
  public static function resolve(array $header, Request $request, array $sortable): array {
    // TableSort compares the parameter with the header text loosely; a
    // TranslatableMarkup header compares as its translated string.
    $context = TableSort::getContextFromRequest($header, $request);
    $field = is_string($context['sql'] ?? NULL) ? $context['sql'] : NULL;
    $direction = $context['sort'] === TableSort::DESC ? 'DESC' : 'ASC';

    if ($field !== NULL && in_array($field, $sortable, TRUE)) {
      return [$field, $direction];
    }

    // The requested column is not sortable: use the header's default.
    foreach ($header as $column) {
      if (is_array($column) && isset($column['sort'], $column['field']) && is_string($column['field']) && in_array($column['field'], $sortable, TRUE)) {
        return [$column['field'], $column['sort'] === TableSort::DESC ? 'DESC' : 'ASC'];
      }
    }
    return [NULL, 'ASC'];
  }

}
