<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configuration form for managing visual types for FlowDrop nodes.
 *
 * Site builders can define the available visual types that determine
 * how nodes appear in the workflow editor.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class VisualTypesSettingsForm extends ConfigFormBase {

  /**
   * Narrows a mixed value to an array.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return array<mixed>
   *   The narrowed value, or an empty array.
   */
  private static function arrayValue(mixed $value): array {
    return is_array($value) ? $value : [];
  }

  /**
   * Reads a trimmed string cell from a row array.
   *
   * @param array<mixed> $row
   *   The row data.
   * @param string $key
   *   The cell key.
   *
   * @return string
   *   The trimmed string value; empty when absent or not a string.
   */
  private static function trimmedCell(array $row, string $key): string {
    $value = $row[$key] ?? "";
    return is_string($value) ? trim($value) : "";
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return "flowdrop_node_type_visual_types_settings";
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   The editable configuration names.
   */
  protected function getEditableConfigNames(): array {
    return ["flowdrop_node_type.settings"];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config("flowdrop_node_type.settings");
    $visualTypes = self::arrayValue($config->get("visual_types"));

    $form["description"] = [
      "#type" => "markup",
      "#markup" => "<p>" . $this->t("Define the available visual types for FlowDrop nodes. These types determine how nodes appear in the workflow editor. Site builders can select from these types when configuring node types. Empty rows are automatically removed when saving.") . "</p>",
    ];

    $form["visual_types"] = [
      "#type" => "fieldset",
      "#title" => $this->t("Visual Types"),
      "#tree" => TRUE,
      "#prefix" => '<div id="visual-types-wrapper">',
      "#suffix" => "</div>",
    ];

    // Initialize items storage on first load.
    if (!$form_state->has("visual_types_items")) {
      $typesArray = [];
      foreach ($visualTypes as $key => $value) {
        $value = self::arrayValue($value);
        $typesArray[] = [
          "key" => $key,
          "label" => $value["label"] ?? "",
          "description" => $value["description"] ?? "",
        ];
      }
      $form_state->set("visual_types_items", $typesArray);
    }

    // Get the current items from storage.
    $typesArray = self::arrayValue($form_state->get("visual_types_items"));

    // Always append an empty row for easy additions.
    $typesArray[] = ["key" => "", "label" => "", "description" => ""];

    // Build table header. The rows are collected in a local first: a render
    // array mixes "#property" scalars with child row arrays, so its value type
    // is genuinely mixed rather than the shape inferred from this initialiser.
    /** @var array<string|int, mixed> $itemsTable */
    $itemsTable = [
      "#type" => "table",
      "#header" => [
        $this->t("Machine Name"),
        $this->t("Label"),
        $this->t("Description"),
        $this->t("Operations"),
      ],
      "#empty" => $this->t("No visual types defined yet."),
    ];

    foreach ($typesArray as $i => $typeData) {
      $typeData = self::arrayValue($typeData);
      $isEmptyRow = empty($typeData["key"]) && empty($typeData["label"]);

      // The row is collected in a local and assigned as one unit, so the
      // cells stay typed while the table itself remains mixed-valued.
      $row = [];
      $row["key"] = [
        "#type" => "textfield",
        "#title" => $this->t("Machine Name"),
        "#title_display" => "invisible",
        "#default_value" => $typeData["key"] ?? "",
        "#size" => 15,
        "#pattern" => "[a-z0-9_]+",
        "#placeholder" => $this->t("e.g., custom"),
      ];

      $row["label"] = [
        "#type" => "textfield",
        "#title" => $this->t("Label"),
        "#title_display" => "invisible",
        "#default_value" => $typeData["label"] ?? "",
        "#size" => 20,
        "#placeholder" => $this->t("e.g., Custom Type"),
      ];

      $row["description"] = [
        "#type" => "textfield",
        "#title" => $this->t("Description"),
        "#title_display" => "invisible",
        "#default_value" => $typeData["description"] ?? "",
        "#size" => 40,
        "#placeholder" => $this->t("Brief description"),
      ];

      // Only show remove button for non-empty rows.
      if (!$isEmptyRow) {
        $row["remove"] = [
          "#type" => "submit",
          "#value" => $this->t("Remove"),
          "#name" => "remove_" . $i,
          "#submit" => ["::removeTypeCallback"],
          "#ajax" => [
            "callback" => "::updateVisualTypesCallback",
            "wrapper" => "visual-types-wrapper",
          ],
          "#limit_validation_errors" => [],
        ];
      }
      else {
        // Empty placeholder for the operations column on empty rows.
        $row["remove"] = [
          "#markup" => "",
        ];
      }

      $itemsTable[$i] = $row;
    }

    $form["visual_types"]["items"] = $itemsTable;

    /** @var array<string, mixed> $form */
    $form = parent::buildForm($form, $form_state);
    return $form;
  }

  /**
   * Callback for removing a visual type.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function removeTypeCallback(array &$form, FormStateInterface $form_state): void {
    $triggeringElement = $form_state->getTriggeringElement();
    $name = $triggeringElement["#name"] ?? "";

    if (is_string($name) && preg_match('/remove_(\d+)/', $name, $matches)) {
      $indexToRemove = (int) $matches[1];

      // Get current items from user input (filtering out empty rows).
      $items = $this->getItemsFromUserInput($form_state, TRUE);

      // Remove the item at the specified index.
      unset($items[$indexToRemove]);
      $items = array_values($items);

      // Update storage with the modified items.
      // An empty row will be automatically added in buildForm().
      $form_state->set("visual_types_items", $items);
    }

    $form_state->setRebuild();
  }

  /**
   * Extract items data from user input.
   *
   * Since we use #limit_validation_errors => [], getValue() doesn't work.
   * We need to read directly from user input.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param bool $filterEmpty
   *   Whether to filter out empty rows (rows with no key and no label).
   *
   * @return array<int, array<string, string>>
   *   Array of item data.
   */
  protected function getItemsFromUserInput(FormStateInterface $form_state, bool $filterEmpty = FALSE): array {
    $userInput = $form_state->getUserInput();
    $inputItems = self::arrayValue(self::arrayValue($userInput["visual_types"] ?? NULL)["items"] ?? NULL);
    $items = [];

    foreach ($inputItems as $item) {
      if (is_array($item)) {
        $key = self::trimmedCell($item, "key");
        $label = self::trimmedCell($item, "label");
        $description = self::trimmedCell($item, "description");

        // Skip empty rows if filtering is enabled.
        if ($filterEmpty && empty($key) && empty($label)) {
          continue;
        }

        $items[] = [
          "key" => $key,
          "label" => $label,
          "description" => $description,
        ];
      }
    }

    // Fall back to stored items if no user input yet.
    if (empty($items) && !$filterEmpty) {
      foreach (self::arrayValue($form_state->get("visual_types_items")) as $item) {
        if (is_array($item)) {
          $items[] = [
            "key" => self::trimmedCell($item, "key"),
            "label" => self::trimmedCell($item, "label"),
            "description" => self::trimmedCell($item, "description"),
          ];
        }
      }
    }

    return $items;
  }

  /**
   * AJAX callback to update the visual types section.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The updated form element.
   */
  public function updateVisualTypesCallback(array &$form, FormStateInterface $form_state): array {
    /** @var array<string, mixed> $section */
    $section = self::arrayValue($form["visual_types"] ?? NULL);
    return $section;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $items = self::arrayValue($form_state->getValue(["visual_types", "items"]));
    $itemsElements = self::arrayValue(self::arrayValue($form["visual_types"] ?? NULL)["items"] ?? NULL);
    $keys = [];

    foreach ($items as $index => $item) {
      $item = self::arrayValue($item);
      $key = self::trimmedCell($item, "key");
      $label = self::trimmedCell($item, "label");

      // Skip empty rows.
      if (empty($key) && empty($label)) {
        continue;
      }

      $rowElement = self::arrayValue($itemsElements[$index] ?? NULL);
      $keyElement = self::arrayValue($rowElement["key"] ?? NULL);
      $labelElement = self::arrayValue($rowElement["label"] ?? NULL);

      // Validate that both key and label are provided.
      if (!empty($key) && empty($label)) {
        $form_state->setError(
          $labelElement,
          $this->t("Label is required when machine name is provided.")
        );
      }

      if (empty($key) && !empty($label)) {
        $form_state->setError(
          $keyElement,
          $this->t("Machine name is required when label is provided.")
        );
      }

      // Validate machine name format.
      // \z (not $) anchors to the true end of the subject: $ also matches
      // just before a trailing "\n", which would let "port\n" through as
      // if it were the valid name "port" (DYN-3).
      if (!empty($key) && !preg_match('/^[a-z0-9_]+\z/', $key)) {
        $form_state->setError(
          $keyElement,
          $this->t("Machine name must contain only lowercase letters, numbers, and underscores.")
        );
      }

      // Check for duplicate keys.
      if (!empty($key)) {
        if (in_array($key, $keys, TRUE)) {
          $form_state->setError(
            $keyElement,
            $this->t("Duplicate machine name: @key", ["@key" => $key])
          );
        }
        $keys[] = $key;
      }
    }

    // Ensure at least one visual type is defined.
    if (empty($keys)) {
      $form_state->setErrorByName(
        "visual_types",
        $this->t("At least one visual type must be defined.")
      );
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $items = self::arrayValue($form_state->getValue(["visual_types", "items"]));
    $visualTypes = [];

    foreach ($items as $item) {
      $item = self::arrayValue($item);
      $key = self::trimmedCell($item, "key");
      $label = self::trimmedCell($item, "label");
      $description = self::trimmedCell($item, "description");

      if (!empty($key) && !empty($label)) {
        $visualTypes[$key] = [
          "label" => $label,
          "description" => $description,
        ];
      }
    }

    $this->config("flowdrop_node_type.settings")
      ->set("visual_types", $visualTypes)
      ->save();

    parent::submitForm($form, $form_state);
  }

}
