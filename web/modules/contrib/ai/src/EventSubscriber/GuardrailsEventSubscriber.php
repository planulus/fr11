<?php

namespace Drupal\ai\EventSubscriber;

use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Guardrail\OperationGuardrailHandlerRegistry;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Listens to AI events and applies guardrails.
 *
 * This subscriber dispatches pre- and post-generate response events to the
 * guardrail handler registered for the event's operation type. Operations
 * without a handler are not guarded.
 *
 * @package Drupal\ai\EventSubscriber
 */
class GuardrailsEventSubscriber implements EventSubscriberInterface {

  /**
   * Constructor.
   */
  public function __construct(
    protected readonly OperationGuardrailHandlerRegistry $operationHandlers,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @return array
   *   The pre generate response event.
   */
  public static function getSubscribedEvents(): array {
    return [
      PreGenerateResponseEvent::EVENT_NAME => ['applyOperationPreGenerateGuardrails', 10],
      PostGenerateResponseEvent::EVENT_NAME => ['applyOperationPostGenerateGuardrails', 10],
    ];
  }

  /**
   * Dispatches a pre-generation phase to the operation's handler.
   */
  public function applyOperationPreGenerateGuardrails(PreGenerateResponseEvent $event): void {
    $this->operationHandlers->get($event->getOperationType())?->preGenerate($event);
  }

  /**
   * Dispatches a post-generation phase to the operation's handler.
   */
  public function applyOperationPostGenerateGuardrails(PostGenerateResponseEvent $event): void {
    $this->operationHandlers->get($event->getOperationType())?->postGenerate($event);
  }

}
