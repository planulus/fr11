<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Resolves where a workflow's chat turn on a session reads and writes.
 *
 * Every path that runs a workflow on a session asks this one service: the
 * turn itself, a deferred or queued turn, an interrupt resume, and a child
 * running in its parent's session. They all hold the session, so the
 * binding is resolved from it rather than passed along by the caller.
 *
 * The shipped resolver reads the deprecated interface `turn` annotations;
 * flowdrop_playground decorates it with the workflow's Playground settings.
 * Decorate the service (`flowdrop_session.turn_binding_resolver`) to vary
 * the binding per session.
 *
 * @api
 */
interface TurnBindingResolverInterface {

  /**
   * The binding of one workflow on one session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session the workflow runs in.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow (on a shared session, a child's own workflow).
   *
   * @return \Drupal\flowdrop_session\Turn\TurnBinding
   *   The binding; TurnBinding::none() when the workflow has no chat.
   */
  public function resolve(FlowDropSessionInterface $session, WorkflowDefinitionInterface $workflow): TurnBinding;

}
