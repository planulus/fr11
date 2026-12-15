<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flowdrop_trigger\Service\EventTypePluginManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base class for trigger settings category forms.
 *
 * Provides common functionality for category-specific trigger settings forms.
 * Each category (entity, form, user) extends this base class to provide
 * its own configuration form.
 *
 * This architecture allows contrib modules to:
 * - Add their own category settings forms by extending this base class.
 * - Register their forms via routing and local tasks.
 * - Follow consistent patterns for settings management.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @phpstan-import-type EventTypeDefinitionArray from \Drupal\flowdrop_trigger\Service\EventTypePluginManager
 */
abstract class TriggerSettingsCategoryFormBase extends ConfigFormBase {

  /**
   * The event type plugin manager.
   *
   * @var \Drupal\flowdrop_trigger\Service\EventTypePluginManager
   */
  protected EventTypePluginManager $eventTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->eventTypeManager = $container->get("plugin.manager.flowdrop_event_type");
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   An array of configuration object names that are editable.
   */
  abstract protected function getEditableConfigNames(): array;

  /**
   * Get the category ID this form handles.
   *
   * @return string
   *   The category ID (e.g., "entity", "form", "user").
   */
  abstract protected function getCategoryId(): string;

  /**
   * Get the category label for display purposes.
   *
   * @return string
   *   The human-readable category label.
   */
  abstract protected function getCategoryLabel(): string;

  /**
   * Get event types for this category.
   *
   * @return array<string, EventTypeDefinitionArray>
   *   Array of event type definitions keyed by plugin ID.
   */
  protected function getCategoryEventTypes(): array {
    $eventTypesByCategory = $this->eventTypeManager->getEventTypesByCategory();
    return $eventTypesByCategory[$this->getCategoryId()] ?? [];
  }

  /**
   * Build the enabled/disabled toggle field.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form element array.
   */
  protected function buildEnabledField(FormStateInterface $form_state): array {
    $config = $this->config($this->getEditableConfigNames()[0]);

    return [
      "#type" => "checkbox",
      "#title" => $this->t("Enable @category event triggers", [
        "@category" => $this->getCategoryLabel(),
      ]),
      "#description" => $this->t("When disabled, no @category events will trigger workflows.", [
        "@category" => strtolower($this->getCategoryLabel()),
      ]),
      "#default_value" => $config->get("enabled") ?? TRUE,
    ];
  }

  /**
   * Build the event types selection field.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form element array.
   */
  protected function buildEventTypesField(FormStateInterface $form_state): array {
    $config = $this->config($this->getEditableConfigNames()[0]);
    $eventTypes = $this->getCategoryEventTypes();
    $allowedEventTypes = $config->get("allowed_event_types");
    $allowedEventTypes = is_array($allowedEventTypes)
      ? array_values(array_filter($allowedEventTypes, "is_string"))
      : [];

    $options = [];
    foreach ($eventTypes as $eventTypeId => $definition) {
      $label = $definition["label"] ?? $eventTypeId;
      $options[$eventTypeId] = $label instanceof \Stringable ? (string) $label : $eventTypeId;
    }

    $element = [
      "#type" => "details",
      "#title" => $this->t("Event Types"),
      "#open" => !empty($allowedEventTypes),
      "#description" => $this->t("Select which @category event types should trigger workflows. If none selected, all @category event types are allowed.", [
        "@category" => strtolower($this->getCategoryLabel()),
      ]),
      "#tree" => TRUE,
    ];

    $checkboxes = [
      "#type" => "checkboxes",
      "#title" => $this->t("Allowed Event Types"),
      "#options" => $options,
      "#default_value" => array_combine($allowedEventTypes, $allowedEventTypes),
    ];

    // Add descriptions for each event type.
    foreach ($eventTypes as $eventTypeId => $definition) {
      $description = $definition["description"] ?? "";
      if (!empty($description)) {
        $descriptionString = $description instanceof \Stringable ? (string) $description : $description;
        $checkboxes[$eventTypeId] = ["#description" => $descriptionString];
      }
    }

    $element["allowed_event_types"] = $checkboxes;

    return $element;
  }

  /**
   * Filter checkbox values to get only checked items.
   *
   * @param mixed $values
   *   The checkbox values from form state. Non-array input (malformed form
   *   submissions) yields an empty list.
   *
   * @return list<int|string>
   *   Array of checked item keys, reindexed.
   */
  protected function filterCheckboxValues(mixed $values): array {
    if (!is_array($values)) {
      return [];
    }
    $filtered = array_filter(
      $values,
      fn($value) => $value !== 0 && $value !== FALSE && $value !== NULL && $value !== ""
    );
    return array_keys($filtered);
  }

  /**
   * Filter textarea values to get clean array of lines.
   *
   * @param mixed $value
   *   The textarea value (newline-separated). Non-string input (malformed
   *   form submissions) yields an empty list.
   *
   * @return list<string>
   *   Array of non-empty trimmed lines.
   */
  protected function filterTextareaValues(mixed $value): array {
    if (!is_string($value)) {
      return [];
    }
    $lines = explode("\n", $value);
    $filtered = array_filter(
      array_map("trim", $lines),
      fn($line) => $line !== ""
    );
    return array_values($filtered);
  }

  /**
   * Convert array to textarea value.
   *
   * @param mixed $values
   *   Array of values (typically a stored config list). Non-array input
   *   yields an empty string; non-stringable elements are skipped.
   *
   * @return string
   *   Newline-separated string.
   */
  protected function arrayToTextarea(mixed $values): string {
    if (!is_array($values)) {
      return "";
    }
    return implode("\n", array_filter($values, "is_string"));
  }

  /**
   * Narrows a mixed config value to a list of strings.
   *
   * @param mixed $value
   *   The raw config value.
   *
   * @return list<string>
   *   The narrowed list.
   */
  protected static function configStringList(mixed $value): array {
    return is_array($value) ? array_values(array_filter($value, "is_string")) : [];
  }

  /**
   * Reads a key from a nested form-state value that may not be an array.
   *
   * @param mixed $wrapper
   *   The wrapper value from form state.
   * @param string $key
   *   The nested key.
   *
   * @return mixed
   *   The nested value, or NULL when the wrapper is not an array.
   */
  protected static function nestedValue(mixed $wrapper, string $key): mixed {
    return is_array($wrapper) ? ($wrapper[$key] ?? NULL) : NULL;
  }

}
