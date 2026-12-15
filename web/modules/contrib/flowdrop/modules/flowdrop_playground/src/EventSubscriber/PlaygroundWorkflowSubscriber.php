<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_playground\Settings\PlaygroundChatChecker;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow\Event\WorkflowPayloadEvent;
use Drupal\flowdrop_workflow\Event\WorkflowSaveRequestEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Reads and saves a workflow's Playground settings with the workflow.
 *
 * Read: adds the `playground` key to the editor and API payloads, `{chat,
 * resolved, source}`. Write: the workflow save request's `playground.chat`
 * (an object, or null to clear) is stored as the workflow's third-party
 * settings before the one save, so the settings are versioned with the
 * workflow and the same access applies. A request without the key leaves the
 * stored settings alone. flowdrop_workflow dispatches the events and does not
 * know this module.
 *
 * Every save, with the key or without it, is then checked for references the
 * settings make to something the saved workflow no longer has (an input, a
 * reply node, a reply port): deleting a reply node without changing the
 * settings is refused. Only problems the save introduces refuse it; a
 * workflow whose settings already dangled before it can still be saved (the
 * doctor reports those), so no workflow is locked against editing.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PlaygroundWorkflowSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly PlaygroundChatSettings $chatSettings,
    private readonly PlaygroundChatChecker $checker,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      WorkflowPayloadEvent::class => 'onPayload',
      WorkflowSaveRequestEvent::class => 'onSaveRequest',
    ];
  }

  /**
   * Adds the `playground` key to a workflow payload.
   */
  public function onPayload(WorkflowPayloadEvent $event): void {
    $event->add('playground', $this->chatSettings->payload($event->workflow));
  }

  /**
   * Applies the request's `playground.chat`, then checks what the save leaves.
   */
  public function onSaveRequest(WorkflowSaveRequestEvent $event): void {
    if ($this->applyRequest($event)) {
      $this->refuseNewDanglingReferences($event);
    }
  }

  /**
   * Applies the request's `playground.chat` to the workflow, or refuses it.
   *
   * @return bool
   *   FALSE when the request's `playground` key was refused.
   */
  private function applyRequest(WorkflowSaveRequestEvent $event): bool {
    if (!array_key_exists('playground', $event->request)) {
      return TRUE;
    }
    $playground = $event->request['playground'];
    if (!is_array($playground) || array_is_list($playground) && $playground !== []) {
      $event->addProblem('invalid_playground', '"playground" must be an object.', 'playground');
      return FALSE;
    }
    if (!array_key_exists(PlaygroundChatSettings::KEY, $playground)) {
      return TRUE;
    }

    $chat = $playground[PlaygroundChatSettings::KEY];
    if ($chat === NULL) {
      $this->chatSettings->clear($event->workflow);
      return TRUE;
    }
    if (!is_array($chat) || array_is_list($chat) && $chat !== []) {
      $event->addProblem('invalid_playground_chat', '"playground.chat" must be an object or null.', 'playground.chat');
      return FALSE;
    }

    // A JSON object decodes to string keys; the rest of a list is refused
    // above.
    $chat = array_filter($chat, 'is_string', ARRAY_FILTER_USE_KEY);
    $problems = $this->chatSettings->validate($event->workflow, $chat);
    foreach ($problems as $problem) {
      $event->addProblem('invalid_playground_chat', $problem, 'playground.chat');
    }
    if ($problems !== []) {
      return FALSE;
    }
    $this->chatSettings->set($event->workflow, $chat);
    return TRUE;
  }

  /**
   * Refuses references to a gone input, node or port that this save makes.
   *
   * A reference that already dangled in the stored workflow is left to the
   * doctor, so a workflow broken before this check existed stays editable.
   */
  private function refuseNewDanglingReferences(WorkflowSaveRequestEvent $event): void {
    $problems = $this->checker->problems($event->workflow);
    if ($problems === []) {
      return;
    }
    $before = [];
    $stored = $this->stored($event->workflow);
    foreach ($stored === NULL ? [] : $this->checker->problems($stored) as $problem) {
      $before[$problem['code'] . ' ' . $problem['locator']] = TRUE;
    }
    foreach ($problems as $problem) {
      if (!isset($before[$problem['code'] . ' ' . $problem['locator']])) {
        $event->addProblem($problem['code'], $problem['message'], $problem['locator']);
      }
    }
  }

  /**
   * The workflow as stored before this save, or NULL for a new one.
   */
  private function stored(WorkflowDefinitionInterface $workflow): ?WorkflowDefinitionInterface {
    $id = $workflow->id();
    if ($workflow->isNew() || $id === NULL) {
      return NULL;
    }
    $stored = $this->entityTypeManager->getStorage('flowdrop_workflow')->loadUnchanged($id);
    return $stored instanceof WorkflowDefinitionInterface ? $stored : NULL;
  }

}
