<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn;

/**
 * Fills one kind of chat turn port: the extension seam of a turn's inputs.
 *
 * A workflow's interface says what each input port is for in a chat turn
 * (the entry's `turn`: `message`, `history`, `session_id`, `message_id`).
 * Before a top-level turn runs, the session hands each declared turn port to
 * the filler for its value and puts what the filler returns on the port.
 * Fillers do not merge: each owns its value, and a port the caller already
 * supplied by name in the turn's `inputs` is left to the caller.
 *
 * Register an implementation as a service tagged
 * `flowdrop_session.turn_port_filler`. One filler per value; a second one for
 * the same value replaces the first (the later service in tag priority
 * order wins), so a site can swap a shipped filler. A value nobody fills is
 * left empty. The shipped fillers are in
 * \Drupal\flowdrop_session\Turn\Filler; `flowdrop_node_session` adds
 * `entity_context` through this seam once the vocabulary carries it.
 *
 * Nested sub-workflow runs (a child in its parent's session) are never
 * filled: a child receives exactly what the calling Run Workflow node maps.
 *
 * @api
 */
interface TurnPortFillerInterface {

  /**
   * The service tag fillers are collected by.
   */
  public const string TAG = 'flowdrop_session.turn_port_filler';

  /**
   * The `turn` value this filler fills.
   *
   * @return string
   *   An input-side value of \Drupal\flowdrop_workflow\Enum\InterfaceTurn,
   *   e.g. 'history'.
   */
  public function turn(): string;

  /**
   * The value for one declared turn port.
   *
   * @param array<string, mixed> $entry
   *   The interface entry being filled, as stored (`meta` holds the
   *   author's per-port settings, e.g. `meta.limit` on `history`).
   * @param \Drupal\flowdrop_session\Turn\TurnPortContext $context
   *   The turn: its room, its message and the workflow.
   *
   * @return mixed
   *   The port value, or NULL to leave the port unfilled.
   */
  public function fill(array $entry, TurnPortContext $context): mixed;

}
