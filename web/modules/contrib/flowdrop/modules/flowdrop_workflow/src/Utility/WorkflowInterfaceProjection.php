<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Utility;

use Drupal\flowdrop\Enum\PortDataType;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Projects a workflow's stored port lists as the client `interface` object.
 *
 * The client (fdnpm) contract per entry is
 * `{id, name?, description?, dataType, schema?, required?, examples?,
 * bindings, turn?, meta?}`, where `dataType` is the port's LANE and `schema`
 * its JSON Schema fragment;
 * this maps the stored `{name, node_id, port, title?, description?,
 * examples?, required?, turn?, meta?}` port-exposure entries onto it. One
 * projection, shared by every surface that publishes a workflow to the
 * editor — the REST API responses and the editor page's server-side
 * embed — so the derivation cannot fork per surface (spec-registry: MAN-20).
 *
 * @internal
 */
final class WorkflowInterfaceProjection {

  /**
   * Fragment keys the interface entry states itself, stripped from `schema`.
   *
   * Each has a first-class slot on the entry — `x-data-type` is `dataType`,
   * `title` is `name`, and `description`/`examples`/`required` keep their
   * names one level up. See the note in entries().
   */
  private const ENTRY_OWNED_KEYS = [
    'x-data-type',
    'title',
    'description',
    'examples',
    'required',
  ];

  /**
   * Derives the client-facing `interface` object from the stored port lists.
   *
   * Returns NULL when both port lists are empty — the fdnpm contract reads
   * an absent key as "this workflow declares no interface", so callers omit
   * the key rather than emit it empty.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to describe.
   *
   * @return array<string, mixed>|null
   *   The `interface` object, or NULL when the workflow declares no ports.
   */
  public static function fromWorkflow(WorkflowDefinitionInterface $workflow): ?array {
    $inputPorts = $workflow->getInputPorts();
    $outputPorts = $workflow->getOutputPorts();
    if ($inputPorts === [] && $outputPorts === []) {
      return NULL;
    }

    $interface = [];

    $inputs = self::entries($inputPorts, $workflow->getParameterSchema(), TRUE);
    if ($inputs !== []) {
      $interface['inputs'] = $inputs;
    }

    $outputs = self::entries($outputPorts, $workflow->getOutputSchema(), FALSE);
    if ($outputs !== []) {
      $interface['outputs'] = $outputs;
    }

    return $interface === [] ? NULL : $interface;
  }

  /**
   * Maps one side's stored port-exposure entries onto client interface entries.
   *
   * @param array<int, array<string, mixed>> $ports
   *   The stored port-exposure entries (input or output).
   * @param array<string, mixed>|null $schema
   *   The matching schema snapshot (`getParameterSchema()`/
   *   `getOutputSchema()`), read for each entry's lane and JSON Schema
   *   fragment and, on the input side, the top-level `required` list.
   * @param bool $isInput
   *   TRUE for the input side (title/description/examples/required carried),
   *   FALSE for the output side. `turn` and `meta` are carried on both.
   *
   * @return list<array<string, mixed>>
   *   The client-facing interface entries for this side.
   */
  private static function entries(array $ports, ?array $schema, bool $isInput): array {
    $properties = is_array($schema['properties'] ?? NULL) ? $schema['properties'] : [];
    $requiredNames = $isInput && is_array($schema['required'] ?? NULL) ? $schema['required'] : [];

    $entries = [];
    foreach ($ports as $port) {
      $name = $port['name'] ?? NULL;
      if (!is_string($name) || $name === '') {
        continue;
      }

      $entry = ['id' => $name];

      $title = $port['title'] ?? NULL;
      if (is_string($title) && $title !== '') {
        $entry['name'] = $title;
      }

      $description = $port['description'] ?? NULL;
      if (is_string($description) && $description !== '') {
        $entry['description'] = $description;
      }

      if ($isInput) {
        $examples = $port['examples'] ?? NULL;
        if (is_array($examples) && $examples !== []) {
          $entry['examples'] = array_values($examples);
        }

        if (!empty($port['required']) || in_array($name, $requiredNames, TRUE)) {
          $entry['required'] = TRUE;
        }
      }

      // `dataType` carries the LANE, and the JSON Schema fragment goes in
      // `schema` — the two slots the client has always declared (fdnpm's
      // WorkflowInterfaceEntry types `dataType` as NodeDataType and renders
      // it through the lane-vocabulary picker). This key used to hold the
      // fragment's JSON Schema `type`, which is the conflation the port-type
      // work exists to unpick: an `error` port answered `object` and a
      // `messages` port answered `array`, so the editor's own lane chip
      // disagreed with the node the entry was bound to. Nothing is renamed
      // and nothing is dropped — two keys start telling the truth, and a
      // caller who wants the JSON Schema type now reads `schema.type`.
      //
      // Per SCH-40, what this moves at the boundary: NOTHING. The launch
      // doors check values through WorkflowInputChecker against the stored
      // snapshot via SchemaFragmentChecker, which reads `type` and `enum`
      // only and never consults this projection. The change is visible to
      // readers of the contract, not to the check a caller must pass.
      //
      // The lane is read from the snapshot rather than re-derived, because
      // WorkflowSchemaBuilder resolved it against the served vocabulary at
      // publish time (SCH-41) and this utility has no vocabulary to consult.
      // A snapshot built before the lane was stamped falls back to the
      // derived half alone — narrower than the truth for a port that
      // declared `x-data-type`, never wider, and it self-corrects on the
      // workflow's next rebuild.
      $fragment = is_array($properties[$name] ?? NULL) ? $properties[$name] : [];
      $lane = $fragment['x-data-type'] ?? NULL;
      $entry['dataType'] = is_string($lane) && $lane !== ''
        ? $lane
        : PortDataType::fromSchemaType(
          is_string($fragment['type'] ?? NULL) ? $fragment['type'] : NULL,
        );

      // `schema` carries the STRUCTURAL contract and nothing the entry has
      // already said. The lane is `dataType`; the author's title, description
      // and examples are `name`, `description` and `examples`; `required` is
      // the entry's own flag — restating any of them inside the fragment
      // would put one fact in two places on a single object, which is the
      // failure this whole area keeps re-learning. (The stored snapshot
      // legitimately holds all of them: overlayAuthorMetadata() writes the
      // annotations, and property-level `required` is the draft-03 boolean a
      // node processor wrote. They are stripped on the way OUT, not on the
      // way in.)
      $contract = array_diff_key($fragment, array_flip(self::ENTRY_OWNED_KEYS));
      if ($contract !== []) {
        $entry['schema'] = $contract;
      }

      $entry['bindings'] = [
        [
          'nodeId' => is_string($port['node_id'] ?? NULL) ? $port['node_id'] : '',
          'portId' => is_string($port['port'] ?? NULL) ? $port['port'] : '',
        ],
      ];

      // The chat-turn annotation and the free-form metadata go out exactly
      // as stored, on both sides, and only when stored: an absent key stays
      // absent, so an entry the author never annotated reads as one that
      // plays no part in a turn. The value is not judged here — the
      // validator holds it to the vocabulary at save (R15).
      $turn = $port['turn'] ?? NULL;
      if (is_string($turn) && $turn !== '') {
        $entry['turn'] = $turn;
      }

      $meta = $port['meta'] ?? NULL;
      if (is_array($meta) && $meta !== []) {
        $entry['meta'] = $meta;
      }

      $entries[] = $entry;
    }

    return $entries;
  }

}
