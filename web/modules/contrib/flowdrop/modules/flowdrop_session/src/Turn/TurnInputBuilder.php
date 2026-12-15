<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Builds a top-level turn's initial data from the workflow's chat binding.
 *
 * A turn is a call against the interface: the caller's named `inputs` are
 * resolved through the declared input ports, and every input the session's
 * TurnBinding binds (`message`, `history`, `session_id`, `message_id`) is
 * filled by its TurnPortFillerInterface. Nothing reads node ids or node
 * types: a workflow with no binding (`source: none`) gets the caller's named
 * inputs and nothing else, which is a form-only turn.
 *
 * Only top-level turns come here. A child running in its parent's session
 * (MessageProcessorInterface::runNested()) gets exactly what its caller
 * resolved.
 *
 * @internal
 */
final class TurnInputBuilder {

  /**
   * The fillers, keyed by the `turn` value they fill.
   *
   * @var array<string, \Drupal\flowdrop_session\Turn\TurnPortFillerInterface>
   */
  private array $fillers = [];

  /**
   * Constructs the builder.
   *
   * @param iterable<\Drupal\flowdrop_session\Turn\TurnPortFillerInterface> $fillers
   *   The tagged fillers; a later one replaces an earlier one for its value.
   * @param \Drupal\flowdrop_session\Turn\TurnBindingResolverInterface $bindingResolver
   *   Says which inputs the turn fills.
   * @param \Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface|null $schemaResolver
   *   Resolves the turn's named inputs (without one, they are dropped).
   */
  public function __construct(
    iterable $fillers,
    private readonly TurnBindingResolverInterface $bindingResolver,
    private readonly ?WorkflowSchemaResolverInterface $schemaResolver = NULL,
  ) {
    foreach ($fillers as $filler) {
      if ($filler instanceof TurnPortFillerInterface) {
        $this->fillers[$filler->turn()] = $filler;
      }
    }
  }

  /**
   * The initial data of one top-level turn.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The posted row that started the turn; its metadata `inputs` are the
   *   caller's named inputs.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow the turn runs.
   *
   * @return array<string, array<string, mixed>>
   *   Node-keyed initial data.
   *
   * @throws \InvalidArgumentException
   *   When a named input is not declared (the doors refuse those first).
   */
  public function build(
    FlowDropSessionMessageInterface $message,
    FlowDropSessionInterface $session,
    WorkflowDefinitionInterface $workflow,
  ): array {
    $inputs = self::stringKeyed($message->getMessageMetadata()['inputs'] ?? []);

    $initialData = $this->resolve($workflow, $inputs);
    $context = new TurnPortContext($session, $message, $workflow);
    foreach ($this->bindingResolver->resolve($session, $workflow)->inputs as $turn => $entry) {
      // A value the caller supplied by name is the caller's.
      if (array_key_exists($entry['name'], $inputs)) {
        continue;
      }
      $filler = $this->fillers[$turn] ?? NULL;
      if ($filler === NULL) {
        continue;
      }
      $value = $filler->fill($entry, $context);
      if ($value !== NULL) {
        $initialData[$entry['node_id']][$entry['port']] = $value;
      }
    }
    return $initialData;
  }

  /**
   * Resolves named inputs through the declared input ports.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param array<string, mixed> $inputs
   *   The named inputs.
   *
   * @return array<string, array<string, mixed>>
   *   Node-keyed initial data.
   */
  private function resolve(WorkflowDefinitionInterface $workflow, array $inputs): array {
    if ($this->schemaResolver === NULL || $inputs === []) {
      return [];
    }
    // Strict: the turn door already refused every undeclared name, so a
    // resolver throw here means the two contracts drifted — fail loudly
    // rather than merging unrecognised keys straight into initialData.
    return $this->schemaResolver->resolveInputs($workflow, $inputs, strict: TRUE);
  }

  /**
   * Narrows a decoded value to a string-keyed array.
   *
   * @param mixed $value
   *   The value.
   *
   * @return array<string, mixed>
   *   The string-keyed array, or [] when not an array.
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
