<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Turn;

use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * A chat tool that runs on the server, inside a turn's advance().
 *
 * The chat's browser tools edit the canvas; a server tool reads the site —
 * recent runs of this workflow, a run's detail, the workflow list — data the
 * panel never fetched and a browser agent could not ask for. The reasoner sees
 * browser and server tools as one catalogue; the service dispatches by origin,
 * so a server call is answered in PHP and the reasoner is asked again with no
 * HTTP crossing.
 *
 * Register an implementation as a service tagged `flowdrop_chat.server_tool`.
 * Names must start with `site_` so the model can tell "reads the site" from
 * "edits the canvas"; the registry enforces the prefix. Access is the current
 * user's own: a user who may not see something gets "not permitted", never a
 * list they could not see in the UI.
 *
 * The run tools (`get_run`, `get_node_run`) are the first to ship; a tool a
 * site can switch off also implements ConditionalServerToolInterface.
 *
 * @api
 */
interface ServerToolInterface {

  /**
   * The tool name, `site_`-prefixed, `^[a-z][a-z0-9_]*$`.
   */
  public function getName(): string;

  /**
   * What the tool does, for the model.
   */
  public function getDescription(): string;

  /**
   * The JSON Schema of the arguments (an object schema).
   *
   * @return array<string, mixed>
   *   The schema.
   */
  public function getInputSchema(): array;

  /**
   * Whether the tool changes nothing.
   */
  public function isReadOnly(): bool;

  /**
   * Runs the tool for this user on this workflow.
   *
   * Return the result the model reads: any JSON-encodable value. Throw a
   * \RuntimeException with a message for the model when the call cannot be
   * served (not permitted, not found); the service relays the message as an
   * error result and the turn continues.
   *
   * @param array<string, mixed> $args
   *   The arguments, as the model sent them (validate what you use).
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow the chat is about.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user at the keyboard.
   *
   * @return mixed
   *   The result, JSON-encodable.
   */
  public function execute(array $args, WorkflowDefinitionInterface $workflow, AccountInterface $account): mixed;

}
