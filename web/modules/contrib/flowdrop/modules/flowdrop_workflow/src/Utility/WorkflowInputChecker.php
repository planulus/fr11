<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Utility;

use Drupal\flowdrop\DTO\NodeMetadata\NodePort;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Checks caller-supplied inputs against a workflow's declared manifest.
 *
 * A workflow's launchable surface is the manifest its author declared
 * (`input_ports`), never the exposure cascade — so "what may a caller
 * supply?" has exactly one answer, and every door that runs a workflow must
 * reach it the same way. This checker is that shared answer: the launch
 * endpoint and the session-turn endpoint both route through it, so the same
 * body earns the same verdict regardless of which door it arrives at.
 *
 * The order is deliberate and matches the message the caller needs:
 * undeclared keys first, then missing required inputs, then per-value
 * schema checks — and every message names the accepted set, because the
 * manifest is the only place that set is written down.
 *
 * Checking is deliberately shallow (type and enum via
 * {@see SchemaFragmentChecker}, no coercion): a wrong-shaped value at a
 * public boundary should be refused loudly, not massaged into something the
 * author never described.
 *
 * @internal
 */
final class WorkflowInputChecker {

  private function __construct() {}

  /**
   * Checks named inputs against the workflow's declared manifest.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow being launched.
   * @param array<string, mixed> $inputs
   *   The caller-supplied named inputs.
   *
   * @return string|null
   *   A human-readable refusal describing the first failing check, or NULL
   *   when every input is acceptable.
   */
  public static function check(WorkflowDefinitionInterface $workflow, array $inputs): ?string {
    $declared = [];
    $required = [];
    foreach ($workflow->getInputPorts() as $port) {
      if (!is_array($port) || !isset($port['name'])) {
        continue;
      }
      $portDto = NodePort::fromArray($port);
      $declared[] = $portDto->name;
      if ($portDto->required) {
        $required[] = $portDto->name;
      }
    }

    // OPEN-16: the published snapshot's `required` is also the contract, so
    // a name the snapshot fragment marks required is enforced even when the
    // manifest entry itself omits the flag. Union, not replace: entries
    // written before a snapshot rebuild (or built without one, e.g. in
    // tests) must keep working from the entry alone.
    $snapshot = $workflow->getParameterSchema();
    $snapshotRequired = is_array($snapshot) ? ($snapshot['required'] ?? []) : [];
    if (is_array($snapshotRequired)) {
      foreach ($snapshotRequired as $name) {
        if (is_string($name) && in_array($name, $declared, TRUE) && !in_array($name, $required, TRUE)) {
          $required[] = $name;
        }
      }
    }

    $workflowId = (string) ($workflow->id() ?? '(new)');

    // The launchable surface is declared, not discoverable, so this error is
    // the only place a caller learns what would have been accepted — always
    // name the accepted set alongside the offender.
    $known = $declared === []
      ? 'This workflow accepts no inputs.'
      : 'Known inputs: ' . implode(', ', $declared) . '.';

    $unknown = array_values(array_diff(array_keys($inputs), $declared));
    if ($unknown !== []) {
      return 'Unknown input(s) for workflow ' . $workflowId . ': '
        . implode(', ', $unknown) . '. ' . $known;
    }

    $missing = array_values(array_diff($required, array_keys($inputs)));
    if ($missing !== []) {
      return 'Missing required input(s) for workflow ' . $workflowId . ': '
        . implode(', ', $missing) . '. ' . $known;
    }

    $fragments = $workflow->getParameterSchema()['properties'] ?? [];
    if (!is_array($fragments)) {
      return NULL;
    }
    $violations = [];
    foreach ($inputs as $name => $value) {
      $fragment = $fragments[$name] ?? NULL;
      if (!is_array($fragment)) {
        continue;
      }
      $violation = SchemaFragmentChecker::checkValue($value, $fragment);
      if ($violation !== NULL) {
        $violations[] = $name . ': ' . $violation;
      }
    }
    if ($violations !== []) {
      return 'Invalid input value(s) for workflow ' . $workflowId . ': '
        . implode('; ', $violations) . '.';
    }

    return NULL;
  }

}
