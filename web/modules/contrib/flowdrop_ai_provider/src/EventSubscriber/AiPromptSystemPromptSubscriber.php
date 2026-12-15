<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\EventSubscriber;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\ai_agents\Event\BuildSystemPromptEvent;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_ai_provider\Service\AiPromptResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Resolves ai_prompt entity references in AI agent system prompts.
 *
 * When an agent's system_prompt field contains an "ai_prompt:<entity_id>"
 * reference, this subscriber resolves it to the actual prompt text before
 * the agent sends it to the LLM.
 */
final class AiPromptSystemPromptSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected readonly AiPromptResolver $aiPromptResolver,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      BuildSystemPromptEvent::EVENT_NAME => ['onBuildSystemPrompt', 100],
    ];
  }

  /**
   * Resolves ai_prompt references in the system prompt.
   */
  public function onBuildSystemPrompt(BuildSystemPromptEvent $event): void {
    $agentId = $event->getAgentId();
    $agent = $this->entityTypeManager->getStorage("ai_agent")->load($agentId);
    if (!$agent) {
      return;
    }

    if (!$agent instanceof FieldableEntityInterface) {
      return;
    }

    $systemPrompt = $agent->get("system_prompt")->getString() ?? "";
    if (!$this->aiPromptResolver->isReference($systemPrompt)) {
      return;
    }

    try {
      $resolved = $this->aiPromptResolver->resolve($systemPrompt);
    }
    catch (\RuntimeException) {
      return;
    }

    $currentPrompt = $event->getSystemPrompt();
    $event->setSystemPrompt(str_replace($systemPrompt, $resolved, $currentPrompt));
  }

}
