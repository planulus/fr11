<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Settings;

use Drupal\flowdrop_session\Turn\TurnBinding;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\AddExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\ClearExposureTurn;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetThirdPartySetting;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;
use Drupal\flowdrop_workflow\Service\TurnPortDeriver;
use Drupal\flowdrop_workflow\Service\WorkflowMutatorInterface;
use Drupal\flowdrop_workflow\Utility\WorkflowTurnPorts;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Moves a workflow's chat binding into its Playground settings.
 *
 * Two sources, in this order:
 * - the deprecated interface `turn` annotations, when the workflow declares
 *   any: the binding they make is stored as Playground settings and `turn`
 *   (with the `meta.limit` a `history` entry owned) is stripped;
 * - otherwise its `chat_input` / `chat_output` nodes, the way the 2.x chat
 *   found them by type (TurnPortDeriver): the chat input's ports are exposed
 *   as interface inputs where they are not yet, and the chat outputs'
 *   `message` ports become replies by node port (a reply need not be on the
 *   interface, so the output contract does not grow).
 *
 * A workflow with stored settings, or with neither source (a workflow made
 * of text nodes only), is left alone. The caller saves the workflow.
 *
 * @internal
 */
final class PlaygroundChatMover {

  /**
   * Constructs the mover.
   *
   * @param \Drupal\flowdrop_playground\Settings\PlaygroundChatSettings $settings
   *   Stores the settings.
   * @param \Drupal\flowdrop_workflow\Service\TurnPortDeriver $deriver
   *   Derives the binding from the chat nodes.
   * @param \Drupal\flowdrop_workflow\Service\WorkflowMutatorInterface $mutator
   *   Applies the derived exposure entries.
   */
  public function __construct(
    private readonly PlaygroundChatSettings $settings,
    private readonly TurnPortDeriver $deriver,
    private readonly WorkflowMutatorInterface $mutator,
  ) {}

  /**
   * Moves one workflow's binding, without saving it.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow; changed in place.
   *
   * @return array{source: 'interface_turn'|'chat_nodes', summary: string, notes: list<string>}|null
   *   What was moved: where from, one line naming the binding, and notes on
   *   where it differs from the 2.x guess; NULL when nothing was moved.
   *
   * @throws \InvalidArgumentException
   *   When the binding to store does not fit the workflow (it names a node
   *   that is gone); nothing is changed then.
   */
  public function move(WorkflowDefinitionInterface $workflow): ?array {
    $plan = $this->plan($workflow);
    if ($plan === NULL) {
      return NULL;
    }
    $this->mutator->apply($workflow, $plan['mutations']);
    unset($plan['mutations']);
    return $plan;
  }

  /**
   * Plans moving one workflow's binding, changing nothing.
   *
   * The edits are the mutation primitives the workflow doctor applies (and
   * saves with the workflow): inputs the chat nodes need are added to the
   * interface, every `turn` is cleared, and the settings are stored.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow; not changed.
   *
   * @return array{source: 'interface_turn'|'chat_nodes', summary: string, notes: list<string>, mutations: list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface>}|null
   *   The plan, as move() reports it plus the edits; NULL when there is
   *   nothing to move.
   *
   * @throws \InvalidArgumentException
   *   When the binding to store does not fit the workflow.
   */
  public function plan(WorkflowDefinitionInterface $workflow): ?array {
    if ($this->settings->get($workflow) !== NULL) {
      return NULL;
    }

    $mutations = [];
    if (WorkflowTurnPorts::declaresAny($workflow)) {
      $binding = TurnBinding::fromInterfaceTurn($workflow);
      $source = 'interface_turn';
      $notes = [];
    }
    else {
      $derivation = $this->deriver->derive($workflow);
      if ($derivation->isEmpty()) {
        return NULL;
      }
      // Derive on a copy: every edit applied there gives the binding. Only
      // the input entries are kept for the workflow itself, as the settings
      // name inputs by interface entry; replies are bound by node port.
      $derived = clone $workflow;
      $this->mutator->apply($derived, $derivation->mutations());
      $binding = TurnBinding::fromInterfaceTurn($derived);
      foreach ($derivation->mutations() as $mutation) {
        if ($mutation instanceof AddExposureEntry && $mutation->side === 'input') {
          $mutations[] = new AddExposureEntry('input', self::withoutTurn($mutation->entry));
        }
      }
      $source = 'chat_nodes';
      $notes = $derivation->problems;
    }

    if ($binding->isNone()) {
      return NULL;
    }
    $mutations = [...$mutations, ...self::clearTurns($workflow)];

    $chat = $binding->toArray();
    unset($chat['source']);
    $chat = PlaygroundChatSettings::normalize($chat);
    // Judge the settings against the interface the edits leave.
    $after = clone $workflow;
    $this->mutator->apply($after, $mutations);
    $problems = $this->settings->validate($after, $chat);
    if ($problems !== []) {
      throw new \InvalidArgumentException(implode(' ', $problems));
    }
    $mutations[] = new SetThirdPartySetting(PlaygroundChatSettings::MODULE, PlaygroundChatSettings::KEY, $chat);

    return [
      'source' => $source,
      'summary' => self::summary($chat),
      'notes' => $notes,
      'mutations' => $mutations,
    ];
  }

  /**
   * The edits that clear `turn` from every annotated interface entry.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\ClearExposureTurn>
   *   One per annotated entry, naming the `meta` key the turn owned.
   */
  public static function clearTurns(WorkflowDefinitionInterface $workflow): array {
    $clears = [];
    foreach (['input' => $workflow->getInputPorts(), 'output' => $workflow->getOutputPorts()] as $side => $entries) {
      foreach ($entries as $entry) {
        if (isset($entry['turn'])) {
          $clears[] = new ClearExposureTurn(
            $side,
            $entry['name'],
            $entry['turn'] === InterfaceTurn::History->value ? [InterfaceTurn::META_LIMIT] : [],
          );
        }
      }
    }
    return $clears;
  }

  /**
   * An entry without its `turn`, and the `meta.limit` a history entry owned.
   *
   * @param array{name: string, node_id: string, port: string, turn?: string, meta?: array<string, mixed>} $entry
   *   The entry.
   *
   * @return array{name: string, node_id: string, port: string, meta?: array<string, mixed>}
   *   The entry as the interface keeps it from now on.
   */
  private static function withoutTurn(array $entry): array {
    $meta = self::metaWithoutTurn($entry);
    unset($entry['turn'], $entry['meta']);
    if ($meta !== []) {
      $entry['meta'] = $meta;
    }
    return $entry;
  }

  /**
   * An annotated entry's `meta` once its `turn` is gone.
   *
   * @param array<string, mixed> $entry
   *   The entry.
   *
   * @return array<string, mixed>
   *   The entry's `meta`, without the `limit` a `history` entry owned.
   */
  private static function metaWithoutTurn(array $entry): array {
    $raw = $entry['meta'] ?? [];
    $meta = [];
    foreach (is_array($raw) ? $raw : [] as $key => $value) {
      $meta[(string) $key] = $value;
    }
    if (($entry['turn'] ?? NULL) === InterfaceTurn::History->value) {
      unset($meta[InterfaceTurn::META_LIMIT]);
    }
    return $meta;
  }

  /**
   * One line naming a binding, e.g. "message → message; 1 reply".
   *
   * @param array<string, mixed> $chat
   *   The settings.
   *
   * @return string
   *   The line.
   */
  private static function summary(array $chat): string {
    $chat = PlaygroundChatSettings::normalize($chat);
    $parts = [];
    foreach (['message', 'session_id', 'message_id'] as $key) {
      if ($chat[$key] !== NULL) {
        $parts[] = sprintf('%s: %s', $key, $chat[$key]);
      }
    }
    if ($chat['history'] !== NULL) {
      $parts[] = sprintf('history: %s (%d)', $chat['history']['input'], $chat['history']['limit']);
    }
    $parts[] = sprintf('%d repl%s', count($chat['replies']), count($chat['replies']) === 1 ? 'y' : 'ies');
    return implode(', ', $parts);
  }

}
