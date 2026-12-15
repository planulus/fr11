<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ui_components\Form\Trait;

use Drupal\Core\Url;

/**
 * Builds the filter forms above the FlowDrop admin listings.
 *
 * The listings are plain controllers rather than views, so they reproduce the
 * exposed-filter markup by hand. The structure is load-bearing: the filter
 * widgets and the actions must be direct children of the form, each carrying a
 * views-exposed-form__item class. Wrapping them in a container collapses the
 * whole row into a single flex child, which leaves the buttons misaligned
 * against the widgets and the form flush against the table below it.
 *
 * @internal
 */
trait ExposedFilterFormTrait {

  /**
   * Assembles a filter form from its filter elements.
   *
   * @param array<string, mixed> $form
   *   The form render array being built.
   * @param array<string, array<string, mixed>> $filters
   *   The filter elements, keyed by form key, in display order.
   * @param \Drupal\Core\Url $reset_url
   *   The collection route to submit to and to reset back to.
   *
   * @return array<string, mixed>
   *   The assembled form.
   */
  protected function buildExposedFilterForm(array $form, array $filters, Url $reset_url): array {
    $action = $reset_url->toString();

    $form['#method'] = 'get';
    $form['#action'] = $action;
    $attributes = is_array($form['#attributes'] ?? NULL) ? $form['#attributes'] : [];
    $classes = is_array($attributes['class'] ?? NULL) ? $attributes['class'] : [];
    $classes[] = 'views-exposed-form';
    $classes[] = 'flowdrop-exposed-filters';
    $attributes['class'] = $classes;
    $form['#attributes'] = $attributes;
    $attached = is_array($form['#attached'] ?? NULL) ? $form['#attached'] : [];
    $libraries = is_array($attached['library'] ?? NULL) ? $attached['library'] : [];
    $libraries[] = 'flowdrop_ui_components/exposed-filters';
    $attached['library'] = $libraries;
    $form['#attached'] = $attached;

    $last = array_key_last($filters);
    foreach ($filters as $key => $element) {
      $wrapper = is_array($element['#wrapper_attributes'] ?? NULL) ? $element['#wrapper_attributes'] : [];
      $wrapper_classes = is_array($wrapper['class'] ?? NULL) ? $wrapper['class'] : [];
      $wrapper_classes[] = 'views-exposed-form__item';
      // The last filter carries the wider gap before the buttons.
      if ($key === $last) {
        $wrapper_classes[] = 'views-exposed-form__item--preceding-actions';
      }
      $wrapper['class'] = $wrapper_classes;
      $element['#wrapper_attributes'] = $wrapper;
      $form[$key] = $element;
    }

    $form['actions'] = [
      '#type' => 'actions',
      '#attributes' => [
        'class' => [
          'views-exposed-form__item',
          'views-exposed-form__item--actions',
        ],
      ],
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Filter'),
      ],
      'reset' => [
        '#type' => 'link',
        '#title' => $this->t('Reset'),
        '#url' => $reset_url,
        '#attributes' => ['class' => ['button']],
      ],
    ];

    // A GET form carries its state in the query string, so the build id and
    // token would only pollute the resulting URL.
    foreach (['form_build_id', 'form_token', 'form_id'] as $internal) {
      $element = is_array($form[$internal] ?? NULL) ? $form[$internal] : [];
      $element['#access'] = FALSE;
      $form[$internal] = $element;
    }

    return $form;
  }

}
