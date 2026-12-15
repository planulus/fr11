<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Utility;

use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Maps a request body's `interface` key onto a workflow's stored port lists.
 *
 * The one place the editor's interface shape (`inputs` / `outputs` entries
 * with `id`, `bindings`, `turn`, ...) becomes the stored port-exposure
 * entries. The workflow API's create and update routes use it, and so does
 * the Doctor API when it builds an unsaved workflow from the editor's draft,
 * so the two read an interface identically.
 *
 * @phpstan-import-type WorkflowInputPortArray from \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
 * @phpstan-import-type WorkflowOutputPortArray from \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class InterfaceRequestMapper {

  /**
   * Deprecation notices the mapped request raised.
   *
   * @var list<array{code: string, locator: string, message: string}>
   */
  private array $deprecations = [];

  /**
   * The deprecation notices the last mapped request raised.
   *
   * @return list<array{code: string, locator: string, message: string}>
   *   The notices.
   */
  public function deprecations(): array {
    return $this->deprecations;
  }

  /**
   * Rewrites the workflow's port lists from a request body's `interface` key.
   *
   * Absent `interface` leaves both port lists untouched (partial-PUT,
   * symmetric with `nodes`/`edges` per STORE-4). A present `interface`
   * rewrites BOTH sides from it, even when only one side is supplied — an
   * empty or missing `inputs`/`outputs` array clears that side to NULL,
   * matching the admin form's `=== [] ? NULL :` convention. Structural
   * problems (wrong shapes, more than one binding, a missing id or binding
   * pair) are refused with a 400 here; whether the mapped ports actually
   * reference a real node/port is left to the structural validator that runs
   * immediately after (R4.a-e, R10), which reports 422 with locators.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow being created or updated.
   * @param array<string, mixed> $data
   *   The decoded request body.
   */
  public function apply(WorkflowDefinitionInterface $workflow, array $data): void {
    if (!array_key_exists('interface', $data)) {
      return;
    }

    $interface = $data['interface'];
    if (!is_array($interface)) {
      throw new ApiBadRequestException('interface must be an object', ApiErrorCode::INVALID_REQUEST_BODY);
    }

    $rawInputs = $interface['inputs'] ?? [];
    if (!is_array($rawInputs)) {
      throw new ApiBadRequestException('interface.inputs must be an array', ApiErrorCode::INVALID_REQUEST_BODY);
    }

    $rawOutputs = $interface['outputs'] ?? [];
    if (!is_array($rawOutputs)) {
      throw new ApiBadRequestException('interface.outputs must be an array', ApiErrorCode::INVALID_REQUEST_BODY);
    }

    $inputs = $this->mapInputInterfaceEntries(array_values($rawInputs));
    $outputs = $this->mapOutputInterfaceEntries(array_values($rawOutputs));

    $workflow->setInputPorts($inputs === [] ? NULL : $inputs);
    $workflow->setOutputPorts($outputs === [] ? NULL : $outputs);
  }

  /**
   * Maps `interface.inputs` entries onto stored input port-exposure entries.
   *
   * @param list<mixed> $entries
   *   The raw `interface.inputs` entries.
   *
   * @return list<WorkflowInputPortArray>
   *   The mapped input port entries. A zero-binding entry (a client-side
   *   draft with no server representation) is skipped, not stored.
   */
  private function mapInputInterfaceEntries(array $entries): array {
    $ports = [];
    foreach ($entries as $index => $entry) {
      if (!is_array($entry)) {
        throw new ApiBadRequestException(sprintf('interface.inputs[%d] must be an object', $index), ApiErrorCode::INVALID_REQUEST_BODY);
      }

      $id = $this->resolveInterfaceEntryId($entry, 'inputs', $index);
      $binding = $this->resolveInterfaceEntryBinding($entry, 'inputs', $index);
      if ($binding === NULL) {
        continue;
      }

      $port = [
        'name' => $id,
        'node_id' => $binding['node_id'],
        'port' => $binding['port'],
      ];

      $title = $entry['name'] ?? NULL;
      if (is_string($title) && $title !== '') {
        $port['title'] = $title;
      }

      $description = $entry['description'] ?? NULL;
      if (is_string($description) && $description !== '') {
        $port['description'] = $description;
      }

      $examples = $entry['examples'] ?? NULL;
      if (is_array($examples) && $examples !== []) {
        $port['examples'] = array_values($examples);
      }

      if (!empty($entry['required'])) {
        $port['required'] = TRUE;
      }

      $ports[] = $port + $this->turnAndMeta($entry, 'inputs', $index);
    }

    return $ports;
  }

  /**
   * Maps `interface.outputs` entries onto stored output port-exposure entries.
   *
   * @param list<mixed> $entries
   *   The raw `interface.outputs` entries.
   *
   * @return list<WorkflowOutputPortArray>
   *   The mapped output port entries. A zero-binding entry is skipped.
   */
  private function mapOutputInterfaceEntries(array $entries): array {
    $ports = [];
    foreach ($entries as $index => $entry) {
      if (!is_array($entry)) {
        throw new ApiBadRequestException(sprintf('interface.outputs[%d] must be an object', $index), ApiErrorCode::INVALID_REQUEST_BODY);
      }

      $id = $this->resolveInterfaceEntryId($entry, 'outputs', $index);
      $binding = $this->resolveInterfaceEntryBinding($entry, 'outputs', $index);
      if ($binding === NULL) {
        continue;
      }

      $ports[] = [
        'name' => $id,
        'node_id' => $binding['node_id'],
        'port' => $binding['port'],
      ] + $this->turnAndMeta($entry, 'outputs', $index);
    }

    return $ports;
  }

  /**
   * Reads an interface entry's `turn` and `meta` for the stored port entry.
   *
   * Both are optional and both round-trip verbatim: an absent, NULL or empty
   * value writes no key, so an entry that never had one stays without one.
   * Only the SHAPE is refused here (a 400): `turn` must be a string and `meta`
   * an object. Whether the `turn` value is in the vocabulary, on the right
   * side, unique and on a port that can carry it — and whether a `history`
   * entry's `meta.limit` is a positive integer — is the structural
   * validator's call (R15), which reports a 422 with a locator right after.
   *
   * A non-empty `turn` is deprecated (flowdrop:2.7.0, removed from 3.0.0):
   * it is still stored, and the success response carries a `deprecations`
   * notice for it (see successResponse()).
   *
   * @param array<mixed, mixed> $entry
   *   The raw interface entry.
   * @param string $side
   *   Either "inputs" or "outputs", for the error message.
   * @param int $index
   *   The entry's position, for the error message.
   *
   * @return array{turn?: string, meta?: array<string, mixed>}
   *   The keys to add to the stored port entry (none when the interface
   *   entry had neither).
   */
  private function turnAndMeta(array $entry, string $side, int $index): array {
    $extra = [];
    $turn = $entry['turn'] ?? NULL;
    if ($turn !== NULL && !is_string($turn)) {
      throw new ApiBadRequestException(sprintf('interface.%s[%d].turn must be a string', $side, $index), ApiErrorCode::INVALID_REQUEST_BODY);
    }
    if (is_string($turn) && $turn !== '') {
      $extra['turn'] = $turn;
      // Still stored, but the chat binding is the workflow's Playground
      // settings now: tell the client, in the success response.
      $this->deprecations[] = [
        'code' => WorkflowValidatorInterface::CODE_TURN_DEPRECATED,
        'locator' => sprintf('interface.%s[%d].turn', $side, $index),
        'message' => 'The interface `turn` is deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. Set the chat up in the workflow\'s Playground settings instead.',
      ];
    }

    $meta = $entry['meta'] ?? NULL;
    if ($meta === NULL || $meta === []) {
      return $extra;
    }
    if (!is_array($meta) || array_is_list($meta)) {
      throw new ApiBadRequestException(sprintf('interface.%s[%d].meta must be an object', $side, $index), ApiErrorCode::INVALID_REQUEST_BODY);
    }
    $stored = [];
    foreach ($meta as $key => $value) {
      $stored[(string) $key] = $value;
    }
    $extra['meta'] = $stored;

    return $extra;
  }

  /**
   * Resolves an interface entry's stable public `id`, or refuses with a 400.
   *
   * @param array<mixed, mixed> $entry
   *   The raw interface entry.
   * @param string $side
   *   Either "inputs" or "outputs", for the error message.
   * @param int $index
   *   The entry's position, for the error message.
   *
   * @return string
   *   The entry's `id`.
   */
  private function resolveInterfaceEntryId(array $entry, string $side, int $index): string {
    $id = $entry['id'] ?? NULL;
    if (!is_string($id) || $id === '') {
      throw new ApiBadRequestException(sprintf('interface.%s[%d].id is required', $side, $index), ApiErrorCode::INVALID_REQUEST_BODY);
    }

    return $id;
  }

  /**
   * Resolves an interface entry's single binding, or refuses with a 400.
   *
   * V1 accepts exactly one binding per entry: more than one is refused, and
   * zero is a client-side draft with no server representation, so it is
   * reported back to the caller as NULL for the caller to skip rather than
   * store.
   *
   * @param array<mixed, mixed> $entry
   *   The raw interface entry.
   * @param string $side
   *   Either "inputs" or "outputs", for the error message.
   * @param int $index
   *   The entry's position, for the error message.
   *
   * @return array{node_id: string, port: string}|null
   *   The resolved node/port pair, or NULL for a zero-binding draft entry.
   */
  private function resolveInterfaceEntryBinding(array $entry, string $side, int $index): ?array {
    $bindings = $entry['bindings'] ?? [];
    if (!is_array($bindings)) {
      throw new ApiBadRequestException(sprintf('interface.%s[%d].bindings must be an array', $side, $index), ApiErrorCode::INVALID_REQUEST_BODY);
    }
    $bindings = array_values($bindings);

    if (count($bindings) > 1) {
      throw new ApiBadRequestException(sprintf(
        'interface.%s[%d] declares more than one binding; v1 accepts exactly one binding per entry',
        $side,
        $index,
      ), ApiErrorCode::INVALID_REQUEST_BODY);
    }

    if ($bindings === []) {
      return NULL;
    }

    $binding = $bindings[0];
    $nodeId = is_array($binding) ? ($binding['nodeId'] ?? NULL) : NULL;
    $portId = is_array($binding) ? ($binding['portId'] ?? NULL) : NULL;
    if (!is_string($nodeId) || $nodeId === '' || !is_string($portId) || $portId === '') {
      throw new ApiBadRequestException(sprintf('interface.%s[%d].bindings[0] must include nodeId and portId', $side, $index), ApiErrorCode::INVALID_REQUEST_BODY);
    }

    return ['node_id' => $nodeId, 'port' => $portId];
  }

}
