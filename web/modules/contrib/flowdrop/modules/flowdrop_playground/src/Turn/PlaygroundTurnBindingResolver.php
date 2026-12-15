<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Turn;

use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Turn\TurnBinding;
use Drupal\flowdrop_session\Turn\TurnBindingResolverInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Binds a chat turn through the workflow's Playground settings.
 *
 * Decorates the session's resolver: stored Playground settings win, and a
 * workflow without them falls through to the inner resolver (the deprecated
 * interface `turn`, else no chat). It applies to every session of the
 * workflow, including a child's run in the room its executor created, so
 * whether the Playground created a session decides its links, never its
 * binding.
 *
 * @internal
 */
final class PlaygroundTurnBindingResolver implements TurnBindingResolverInterface {

  /**
   * Constructs the resolver.
   *
   * @param \Drupal\flowdrop_session\Turn\TurnBindingResolverInterface $inner
   *   The decorated resolver.
   * @param \Drupal\flowdrop_playground\Settings\PlaygroundChatSettings $settings
   *   Reads the workflow's Playground settings.
   */
  public function __construct(
    private readonly TurnBindingResolverInterface $inner,
    private readonly PlaygroundChatSettings $settings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolve(FlowDropSessionInterface $session, WorkflowDefinitionInterface $workflow): TurnBinding {
    return $this->settings->binding($workflow) ?? $this->inner->resolve($session, $workflow);
  }

}
