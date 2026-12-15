<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

/**
 * Builds the frontend-facing metadata for an interrupt_request message.
 *
 * Its `type = 'interrupt_request'` key is the frontend's discriminator for
 * the interrupt bubble, and nothing else: the row's status (pending) and
 * origin (interrupt) are stated on the MessageDraft by the writer, not
 * derived from this key.
 *
 * The HITL node processors (Confirmation/Choice/TextInput/FormInput) all throw
 * `schema_form` interrupts and encode their UI shape inside the schema. The
 * frontend dispatcher still discriminates on the older type strings
 * (confirmation/choice/text/form/review), so the type has to be translated
 * back into that vocabulary or the bubble renders with no controls at all —
 * the frontend's fallback label for an unknown type is literally
 * "Action Required".
 *
 * This lived twice: once inline in SessionExecutionService for the fresh-run
 * path, once (partially, and stale) in SessionInterruptResolvedSubscriber for
 * the resume path. The resume copy never translated the type, so every
 * interrupt after the first in a session rendered blank. Both paths now
 * delegate here so they cannot drift again.
 *
 * Owned by flowdrop_session rather than flowdrop_interrupt because the
 * dependency runs flowdrop_interrupt -> flowdrop_session; the reverse would
 * be circular.
 *
 * @internal Not `@api`. The vocabulary this translates into is the frontend
 * library's current dispatcher, not a published contract — the direction of
 * travel is the frontend learning `schema_form` and this bridge going away.
 * Freezing it would outlive its reason.
 */
final class InterruptPresentationMetadata {

  /**
   * Builds the flat message metadata the frontend library expects.
   *
   * The library's extractInterruptMetadata() reads these as top-level fields
   * rather than nested inside schema/options.
   *
   * @param array<string, mixed> $interrupt
   *   The interrupt envelope from the orchestration response metadata
   *   (`metadata['interrupt']['interrupt']`).
   * @param string|null $executionId
   *   The executing pipeline id, or NULL when unknown.
   *
   * @return array<string, mixed>
   *   The message metadata, keyed for the frontend.
   */
  public function build(array $interrupt, ?string $executionId): array {
    $rawType = $interrupt['type'] ?? 'unknown';
    $type = is_string($rawType) ? $rawType : 'unknown';
    $schema = $interrupt['schema'] ?? NULL;
    $options = $interrupt['options'] ?? NULL;

    // Translate the consolidated entity type into the frontend's vocabulary.
    // Only for the message payload — the pipeline's pending_interrupt_type
    // keeps the authoritative entity type.
    if ($type === 'schema_form' && is_array($schema)) {
      $type = $this->derivePresentationType(self::stringKeyed($schema));
    }

    $metadata = [
      'type' => 'interrupt_request',
      'interrupt_id' => is_string($interrupt['id'] ?? NULL) ? $interrupt['id'] : NULL,
      'interrupt_type' => $type,
      'schema' => $schema,
      'options' => $options,
      'default_value' => $interrupt['defaultValue'] ?? NULL,
      'node_id' => $interrupt['nodeId'] ?? NULL,
      // Surface the originating workflow so UIs can render attribution when
      // an interrupt comes from a sub-workflow embedded in the session
      // stream. Read by InterruptBubble's footer.
      'workflow_id' => $interrupt['workflowId'] ?? NULL,
      'execution_id' => $executionId,
      'allow_cancel' => TRUE,
    ];

    if ($type === 'confirmation') {
      $metadata += $this->confirmationLabels($schema, $options);
    }
    if ($type === 'choice' && (!is_array($options) || $options === [])) {
      $metadata = $this->applyChoiceOptions($metadata, $schema);
    }
    if (is_array($schema)) {
      $metadata += $this->textConstraints(self::stringKeyed($schema));
    }

    return $metadata;
  }

  /**
   * Maps a `schema_form` interrupt's schema to the legacy presentation type.
   *
   * @param array<string, mixed> $schema
   *   The schema payload from the persisted interrupt.
   *
   * @return string
   *   One of `confirmation`, `choice`, `text`, `form`, or `schema_form` when
   *   the shape doesn't match a known presentation.
   */
  public function derivePresentationType(array $schema): string {
    // ConfirmationNode marks itself explicitly.
    if (($schema['presentation'] ?? '') === 'confirmation') {
      return 'confirmation';
    }
    // FormInputNode emits a JSON-schema object.
    if (($schema['type'] ?? '') === 'object') {
      return 'form';
    }
    // ChoiceNode emits enum / items.enum depending on single vs multi.
    if (isset($schema['enum']) && is_array($schema['enum'])) {
      return 'choice';
    }
    if (($schema['type'] ?? '') === 'array'
      && isset($schema['items'])
      && is_array($schema['items'])
      && isset($schema['items']['enum'])) {
      return 'choice';
    }
    // TextInputNode emits a plain string schema.
    if (($schema['type'] ?? '') === 'string') {
      return 'text';
    }
    return 'schema_form';
  }

  /**
   * Resolves the confirm/decline button labels.
   *
   * @param mixed $schema
   *   The interrupt schema.
   * @param mixed $options
   *   The interrupt options.
   *
   * @return array<string, string>
   *   Any resolved `confirm_label` / `cancel_label` keys.
   */
  private function confirmationLabels(mixed $schema, mixed $options): array {
    $labels = [];
    // New format: labels live on the schema.
    if (is_array($schema)) {
      $confirm = $schema['confirmLabel'] ?? NULL;
      if (is_scalar($confirm) || $confirm instanceof \Stringable) {
        $labels['confirm_label'] = (string) $confirm;
      }
      $decline = $schema['declineLabel'] ?? NULL;
      if (is_scalar($decline) || $decline instanceof \Stringable) {
        $labels['cancel_label'] = (string) $decline;
      }
    }
    // Legacy format: from options[{value, label}]. Overrides schema-derived
    // values since the explicit options form is the older, more precise API.
    if (is_array($options)) {
      foreach ($options as $option) {
        if (!is_array($option) || !isset($option['value'], $option['label'])) {
          continue;
        }
        $label = $option['label'];
        if (!is_scalar($label) && !$label instanceof \Stringable) {
          continue;
        }
        if ($option['value'] === 'true' || $option['value'] === TRUE) {
          $labels['confirm_label'] = (string) $label;
        }
        elseif ($option['value'] === 'false' || $option['value'] === FALSE) {
          $labels['cancel_label'] = (string) $label;
        }
      }
    }
    return $labels;
  }

  /**
   * Derives `{value, label, description?}` option pairs from a choice schema.
   *
   * ChoiceNode persists parallel arrays `enum`/`enumLabels`/
   * `enumDescriptions` (single-select on the schema root, multi-select under
   * `items`). Falls back to `label = value` only when labels are missing —
   * e.g. an interrupt created by something other than ChoiceNode.
   *
   * @param array<string, mixed> $metadata
   *   The metadata being built.
   * @param mixed $schema
   *   The interrupt schema.
   *
   * @return array<string, mixed>
   *   The metadata with choice options and selection bounds applied.
   */
  private function applyChoiceOptions(array $metadata, mixed $schema): array {
    if (!is_array($schema)) {
      return $metadata;
    }

    $enum = NULL;
    $labels = NULL;
    $descriptions = NULL;
    $items = $schema['items'] ?? NULL;
    if (isset($schema['enum']) && is_array($schema['enum'])) {
      $source = $schema;
    }
    elseif (is_array($items) && isset($items['enum']) && is_array($items['enum'])) {
      $source = $items;
    }
    else {
      $source = NULL;
    }
    if ($source !== NULL) {
      $enum = $source['enum'];
      $labels = isset($source['enumLabels']) && is_array($source['enumLabels'])
        ? $source['enumLabels']
        : NULL;
      $descriptions = isset($source['enumDescriptions']) && is_array($source['enumDescriptions'])
        ? $source['enumDescriptions']
        : NULL;
    }

    if ($enum !== NULL) {
      $derived = [];
      foreach (array_values($enum) as $i => $value) {
        $valueString = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
        $labelRaw = $labels[$i] ?? $value;
        $entry = [
          'value' => $valueString,
          'label' => is_scalar($labelRaw) || $labelRaw instanceof \Stringable ? (string) $labelRaw : $valueString,
        ];
        $descriptionRaw = $descriptions[$i] ?? NULL;
        if ((is_scalar($descriptionRaw) || $descriptionRaw instanceof \Stringable) && (string) $descriptionRaw !== '') {
          $entry['description'] = (string) $descriptionRaw;
        }
        $derived[] = $entry;
      }
      $metadata['options'] = $derived;
    }

    if (isset($schema['multiple'])) {
      $metadata['multiple'] = (bool) $schema['multiple'];
    }
    if (isset($schema['minSelections']) && is_numeric($schema['minSelections'])) {
      $metadata['min_selections'] = (int) $schema['minSelections'];
    }
    if (isset($schema['maxSelections']) && is_numeric($schema['maxSelections'])) {
      $metadata['max_selections'] = (int) $schema['maxSelections'];
    }

    return $metadata;
  }

  /**
   * Extracts the text-input presentation hints from a schema.
   *
   * @param array<string, mixed> $schema
   *   The interrupt schema.
   *
   * @return array<string, mixed>
   *   Any resolved placeholder / multiline / length-bound keys.
   */
  private function textConstraints(array $schema): array {
    $constraints = [];
    if (isset($schema['placeholder'])) {
      $constraints['placeholder'] = $schema['placeholder'];
    }
    // `format: multiline` is how TextInputNode advertises multiline mode.
    // Surface both that and any explicit `multiline` boolean.
    if (isset($schema['multiline'])) {
      $constraints['multiline'] = (bool) $schema['multiline'];
    }
    elseif (($schema['format'] ?? '') === 'multiline') {
      $constraints['multiline'] = TRUE;
    }
    if (isset($schema['minLength']) && is_numeric($schema['minLength'])) {
      $constraints['min_length'] = (int) $schema['minLength'];
    }
    if (isset($schema['maxLength']) && is_numeric($schema['maxLength'])) {
      $constraints['max_length'] = (int) $schema['maxLength'];
    }
    return $constraints;
  }

  /**
   * Normalises an arbitrary value into a string-keyed array.
   *
   * @param mixed $value
   *   The value to normalise.
   *
   * @return array<string, mixed>
   *   The string-keyed array, empty when $value is not an array.
   */
  private static function stringKeyed(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $result = [];
    foreach ($value as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

}
