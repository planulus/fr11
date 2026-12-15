<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider_metering\EventSubscriber;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\flowdrop_ai_provider_metering\Uuid\UuidV5;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Groups the AI calls of one FlowDrop run in AI Metering.
 *
 * The AI nodes tag every provider call with "flowdrop_execution:<id>". AI
 * Metering groups calls by an "aim_context:<UUID>" tag and shows the caller
 * from an "aim_feature:<name>" tag, so this subscriber derives both from the
 * run tag before the call is made. ProviderProxy re-applies the tags changed
 * in this event, and AI Metering reads them after the call.
 *
 * @internal
 */
final class AimContextSubscriber implements EventSubscriberInterface {

  /**
   * The namespace UUID of the run contexts.
   *
   * It must never change: the UUID of a run is derived from it, so changing
   * it would split the calls of runs that are already logged.
   */
  public const NAMESPACE_UUID = '6cb32750-2855-48e1-89b8-b5a228ef68e4';

  private const EXECUTION_PREFIX = 'flowdrop_execution:';

  private const CONTEXT_PREFIX = 'aim_context:';

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Runs before AI Metering's own pre-generate listener (priority 0), which
    // can reroute the call to a fallback provider: the rerouted call must
    // carry the run context too.
    return [PreGenerateResponseEvent::EVENT_NAME => ['onPreGenerate', 100]];
  }

  /**
   * Adds the AI Metering context and feature tags to a FlowDrop run's call.
   */
  public function onPreGenerate(PreGenerateResponseEvent $event): void {
    $tags = $event->getTags();
    $execution_id = NULL;
    foreach ($tags as $tag) {
      if (!is_string($tag)) {
        continue;
      }
      if (str_starts_with($tag, self::CONTEXT_PREFIX)) {
        // The caller chose a context already; keep it.
        return;
      }
      if ($execution_id === NULL && str_starts_with($tag, self::EXECUTION_PREFIX)) {
        $execution_id = substr($tag, strlen(self::EXECUTION_PREFIX));
      }
    }
    if ($execution_id === NULL || $execution_id === '') {
      return;
    }
    $tags[] = self::CONTEXT_PREFIX . UuidV5::generate(self::NAMESPACE_UUID, $execution_id);
    $tags[] = 'aim_feature:flowdrop';
    $event->setTags($tags);
  }

}
