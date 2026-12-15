<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Drupal\flowdrop_workflow\Diagnostic\Finding;
use Drupal\flowdrop_workflow\Diagnostic\RemedySelection;
use Drupal\flowdrop_workflow\Event\WorkflowPayloadEvent;
use Drupal\flowdrop_workflow\Utility\EditorOperationDiffer;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The Doctor for the editor: diagnoses a draft and answers remedies as ops.
 *
 * Both entry points work on the editor's DRAFT (its unsaved state), never on
 * the stored workflow, and neither saves anything. {@see diagnose()} runs
 * every diagnostic of the {@see WorkflowDoctor} over the draft and describes
 * the findings for a canvas. {@see remedy()} rebuilds the chosen remedy's
 * mutations server-side (the client never sends mutations), applies them to
 * a throwaway copy of the draft and returns the difference as editor
 * operations ({@see EditorOperationDiffer}), which the editor runs through
 * its own undoable mutations; saving stays the editor's, as for any edit.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class WorkflowDraftDoctor {

  /**
   * Constructs a WorkflowDraftDoctor.
   */
  public function __construct(
    private readonly WorkflowDraftFactory $draftFactory,
    private readonly WorkflowDoctor $doctor,
    private readonly WorkflowMutatorInterface $mutator,
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Diagnoses a draft.
   *
   * @param string $id
   *   The workflow id.
   * @param array<string, mixed> $draft
   *   The draft, in the shape of the workflow update request body.
   *
   * @return list<array<string, mixed>>
   *   The problems, errors first: `id` (stable for the same finding), `code`,
   *   `severity` (error, warning, info), `message`, `diagnostic`, `locator`,
   *   optional `node`, `port`, `edge`, and the `remedies` the finding offers
   *   (`id`, `label`, `description`, `destructive`, optional `params`).
   */
  public function diagnose(string $id, array $draft): array {
    $report = $this->doctor->diagnose($this->draftFactory->create($id, $draft));
    $findings = $report->findings();
    usort($findings, static fn (Finding $a, Finding $b): int => $a->severity->weight() <=> $b->severity->weight());

    return array_map(fn (Finding $finding): array => $this->problem($finding), $findings);
  }

  /**
   * Answers a remedy as editor operations.
   *
   * @param string $id
   *   The workflow id.
   * @param array<string, mixed> $draft
   *   The draft.
   * @param string $code
   *   The problem's `code`.
   * @param string $remedyId
   *   The chosen remedy's id.
   * @param string $target
   *   The problem's `id`, as `diagnose()` returned it.
   * @param array<string, mixed> $params
   *   The remedy's params (for example `node_type_id` for `replace_node_type`).
   *
   * @return list<array<string, mixed>>|null
   *   The operations (empty when the remedy changes nothing), or NULL when the
   *   problem is no longer present in the draft (or its code differs).
   *
   * @throws \Drupal\flowdrop\Exception\ApiBadRequestException
   *   When the problem has no such remedy.
   */
  public function remedy(string $id, array $draft, string $code, string $remedyId, string $target, array $params = []): ?array {
    $before = $this->draftFactory->create($id, $draft);
    $finding = $this->doctor->diagnose($before)->findingById($target);
    if ($finding === NULL || $finding->code !== $code) {
      return NULL;
    }
    if ($finding->remedy($remedyId) === NULL) {
      throw new ApiBadRequestException(sprintf('The problem "%s" has no remedy "%s".', $code, $remedyId), ApiErrorCode::INVALID_REQUEST_BODY);
    }

    // A second copy takes the change; the first stays as the baseline.
    $after = $this->draftFactory->create($id, $draft);
    $mutations = $this->doctor->mutationsFor($after, new RemedySelection($target, $remedyId, $params));
    if ($mutations === NULL) {
      return NULL;
    }
    if ($mutations === []) {
      return [];
    }
    $this->mutator->apply($after, $mutations);

    return EditorOperationDiffer::diff($before, $after, $this->payload($before), $this->payload($after));
  }

  /**
   * The keys other modules publish alongside a workflow (`playground`).
   *
   * @return array<string, mixed>
   *   The extras.
   */
  private function payload(WorkflowDefinitionInterface $workflow): array {
    $event = new WorkflowPayloadEvent($workflow);
    $this->eventDispatcher->dispatch($event);
    return $event->applyTo([]);
  }

  /**
   * Describes one finding for the editor.
   *
   * @return array<string, mixed>
   *   The problem.
   */
  private function problem(Finding $finding): array {
    $problem = [
      'id' => $finding->id(),
      'code' => $finding->code,
      'severity' => $finding->severity->value,
      'message' => $finding->summary,
      'diagnostic' => $finding->diagnosticId,
      'locator' => $finding->locator,
    ];

    $node = self::text($finding->context['node_id'] ?? $finding->context['head'] ?? NULL);
    if ($node === '' && str_starts_with($finding->locator, 'node.')) {
      $node = substr($finding->locator, 5);
    }
    $port = self::text($finding->context['port'] ?? NULL);
    $edge = self::text($finding->context['edge_id'] ?? NULL);
    if ($node !== '' && $node !== '?') {
      $problem['node'] = $node;
    }
    if ($port !== '') {
      $problem['port'] = $port;
    }
    if ($edge !== '') {
      $problem['edge'] = $edge;
    }

    $problem['remedies'] = array_map(static function ($remedy): array {
      $entry = [
        'id' => $remedy->id,
        'label' => (string) $remedy->label,
        'description' => (string) $remedy->description,
        'destructive' => $remedy->destructive,
      ];
      if ($remedy->params !== []) {
        $entry['params'] = $remedy->params;
      }
      return $entry;
    }, $finding->remedies);

    return $problem;
  }

  /**
   * Reads a context value as a string, '' when it is not scalar.
   */
  private static function text(mixed $value): string {
    return is_scalar($value) ? (string) $value : '';
  }

}
