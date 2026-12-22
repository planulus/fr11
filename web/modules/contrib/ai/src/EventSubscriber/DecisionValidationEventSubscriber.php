<?php

namespace Drupal\ai\EventSubscriber;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionInterface;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\Value\AnswerValidation;
use Drupal\ai\OperationType\Decision\Value\RefusalAnswer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Validates typed Decision requests and responses independently of guardrails.
 */
final class DecisionValidationEventSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    #[Autowire(service: 'ai.provider')]
    protected AiProviderPluginManager $providerManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      PreGenerateResponseEvent::EVENT_NAME => ['preGenerate', 20],
      PostGenerateResponseEvent::EVENT_NAME => ['postGenerate', 20],
    ];
  }

  /**
   * Checks the input type before any guardrail or provider executes.
   */
  public function preGenerate(PreGenerateResponseEvent $event): void {
    if ($event->getOperationType() !== 'decision') {
      return;
    }
    $input = $event->getInput();
    if (!$input instanceof DecisionInput) {
      throw new AiBadRequestException('The Decision operation requires a DecisionInput object.');
    }
    try {
      $input->validate();
    }
    catch (\InvalidArgumentException $e) {
      throw new AiBadRequestException($e->getMessage(), 0, $e);
    }
  }

  /**
   * Validates every provider's typed answers before post-generation checks.
   */
  public function postGenerate(PostGenerateResponseEvent $event): void {
    if ($event->getOperationType() !== 'decision') {
      return;
    }
    $input = $event->getInput();
    $output = $event->getOutput();
    if (!$input instanceof DecisionInput || !$output instanceof DecisionOutput) {
      throw new AiBrokenOutputException('The Decision operation requires typed input and output objects.');
    }
    foreach ($input->getQuestions() as $id => $question) {
      $answer = $output->getNormalized()->getAnswer((string) $id);
      if ($answer === NULL) {
        throw new AiBrokenOutputException(sprintf('Missing answer for Decision question "%s".', $id));
      }
      try {
        // Resolve the model's declaration only when it actually refused.
        AnswerValidation::forQuestion($answer, $question, $answer instanceof RefusalAnswer && $this->allowsRefusals($event));
      }
      catch (\InvalidArgumentException $e) {
        throw new AiBrokenOutputException($e->getMessage(), 0, $e);
      }
    }
  }

  /**
   * Whether the event's model declares that it may refuse questions.
   *
   * A provider or model that cannot be resolved declares nothing.
   */
  private function allowsRefusals(PostGenerateResponseEvent $event): bool {
    try {
      $provider = $this->providerManager->createInstance($event->getProviderId());
      $provider->setConfiguration($event->getConfiguration());
      return $provider->getPlugin() instanceof DecisionInterface
        && $provider->getDecisionCapabilities($event->getModelId())->has(AiModelCapability::DecisionRefusals);
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

}
