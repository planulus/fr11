<?php

declare(strict_types=1);

namespace Drupal\ai\Guardrail;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\Result\RewriteInputResult;
use Drupal\ai\Guardrail\Result\RewriteOutputResult;
use Drupal\ai\Guardrail\Result\StopResult;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\StreamedChatMessageIteratorInterface;
use Drupal\ai\OperationType\InputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Applies guardrail sets to chat, including refusal, rewrites and streaming.
 */
final class ChatGuardrailHandler implements OperationGuardrailHandlerInterface {

  /**
   * Constructor.
   */
  public function __construct(
    #[Autowire(service: 'ai.provider')]
    private readonly AiProviderPluginManager $aiProviderPluginManager,
    private readonly GuardrailExecutionContext $guardrailContext,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getOperationType(): string {
    return 'chat';
  }

  /**
   * {@inheritdoc}
   */
  public function preGenerate(PreGenerateResponseEvent $event): void {
    $input = $event->getInput();

    if (!$input instanceof InputInterface) {
      return;
    }

    $guardrail_sets = $input->getGuardrailSets();
    if ($guardrail_sets === []) {
      return;
    }

    foreach ($guardrail_sets as $guardrail_set) {
      // Score is aggregated per-set so each set's stop threshold is
      // evaluated independently.
      $aggregated_score = 0;
      $aggregated_messages = [];

      foreach ($guardrail_set->getPreGenerateGuardrails() as $guardrail) {
        if ($guardrail instanceof NonDeterministicGuardrailInterface) {
          if ($this->guardrailContext->isActive()) {
            continue;
          }
          $guardrail->setAiPluginManager($this->aiProviderPluginManager);
          $result = $this->guardrailContext->run(fn () => $guardrail->processInput($input));
        }
        else {
          $result = $guardrail->processInput($input);
        }
        $input->addGuardrailResult($result, AiGuardrailModeEnum::PreGenerate);

        if ($result instanceof PassResult) {
          continue;
        }

        if ($result instanceof StopResult) {
          $aggregated_score += $result->getScore();
          $aggregated_messages[] = $result->getMessage();

          if ($aggregated_score >= $guardrail_set->getStopThreshold()) {
            $event->setForcedOutputObject(
              new ChatOutput(
                new ChatMessage('assistant', \implode(' ', $aggregated_messages)),
                $result->getMessage(),
                []
              )
            );

            return;
          }
        }

        if (
          $result instanceof RewriteInputResult &&
          \method_exists($input, 'getMessages') &&
          \method_exists($input, 'setMessages')
        ) {
          $messages = $input->getMessages();
          // Replace the last message with the rewritten one.
          if (!empty($messages)) {
            $last_message = end($messages);
            if ($last_message instanceof ChatMessage) {
              $last_message->setText($result->getMessage());
              $messages[key($messages)] = $last_message;
              $input->setMessages($messages);
              $event->setInput($input);
            }
          }
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function postGenerate(PostGenerateResponseEvent $event): void {
    $output = $event->getOutput();

    $input = $event->getInput();
    if (!$input instanceof InputInterface) {
      return;
    }

    $guardrail_sets = $input->getGuardrailSets();
    if ($guardrail_sets === []) {
      return;
    }

    foreach ($guardrail_sets as $guardrail_set) {
      $aggregated_score = 0;
      $aggregated_messages = [];

      $streaming_iterator = ($output->getNormalized() instanceof StreamedChatMessageIteratorInterface)
        ? $output->getNormalized()
        : NULL;

      foreach ($guardrail_set->getPostGenerateGuardrails() as $guardrail) {
        if ($guardrail instanceof NonDeterministicGuardrailInterface) {
          if ($this->guardrailContext->isActive()) {
            continue;
          }
          $guardrail->setAiPluginManager($this->aiProviderPluginManager);
        }

        // Register streaming guardrails directly with the iterator. They
        // operate in real-time during stream iteration, so they must not be
        // run as regular post-generate guardrails.
        if ($streaming_iterator !== NULL && $guardrail instanceof StreamableGuardrailInterface) {
          $streaming_iterator->addStreamingGuardrail($guardrail);
          continue;
        }

        if (
          $output->getNormalized() instanceof StreamedChatMessageIteratorInterface &&
          $guardrail instanceof NonStreamableGuardrailInterface
        ) {
          // Reconstruct the chat output for non-streamable guardrails.
          $output = $output->getNormalized()->reconstructChatOutput();
        }

        if ($guardrail instanceof NonDeterministicGuardrailInterface) {
          $result = $this->guardrailContext->run(fn () => $guardrail->processOutput($output));
        }
        else {
          $result = $guardrail->processOutput($output);
        }
        $input->addGuardrailResult($result, AiGuardrailModeEnum::PostGenerate);

        if ($result instanceof PassResult) {
          continue;
        }

        if ($result instanceof StopResult) {
          $aggregated_score += $result->getScore();
          $aggregated_messages[] = $result->getMessage();

          if ($aggregated_score >= $guardrail_set->getStopThreshold()) {
            $event->setOutput(
              new ChatOutput(
                new ChatMessage('assistant', \implode(' ', $aggregated_messages)),
                $result->getMessage(),
                []
              )
            );

            return;
          }
        }

        if ($result instanceof RewriteOutputResult) {
          $message = $output->getNormalized();
          // Replace the message with the rewritten one.
          if ($message instanceof ChatMessage) {
            $message->setText($result->getMessage());
            $event->setOutput($output);
          }
        }
      }
    }
  }

}
