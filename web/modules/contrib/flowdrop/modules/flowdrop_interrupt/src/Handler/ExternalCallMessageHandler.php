<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Handler;

use Drupal\flowdrop_interrupt\DTO\ExecutionStamp;
use Drupal\flowdrop_interrupt\DTO\InterruptCreationData;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Message\ExternalCallMessage;
use Drupal\flowdrop_interrupt\Message\InterruptMessageInterface;
use Drupal\flowdrop_interrupt\Service\InterruptFactoryInterface;
use Drupal\flowdrop_interrupt\Service\InterruptMessageHandlerInterface;

/**
 * Persists an {@see ExternalCallMessage} as a FlowDropInterrupt entity.
 *
 * Always stamps the message's TTL onto `expires`. That is the difference
 * from the HITL shapes, which default to no expiry: a remote system that
 * never calls back must not hold the run paused forever, and an expired
 * outward interrupt now ends its pipeline.
 *
 * @internal
 */
final class ExternalCallMessageHandler implements InterruptMessageHandlerInterface {

  public function __construct(
    private readonly InterruptFactoryInterface $factory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function supports(): string {
    return ExternalCallMessage::class;
  }

  /**
   * {@inheritdoc}
   */
  public function handle(InterruptMessageInterface $message, ExecutionStamp $stamp): FlowDropInterruptInterface {
    assert($message instanceof ExternalCallMessage);
    return $this->factory->create(new InterruptCreationData(
      type: $message->getType(),
      workflowId: $stamp->workflowId,
      nodeId: $stamp->nodeId,
      message: $message->getMessage(),
      context: $message->getContext(),
      pipelineId: $stamp->pipelineId,
      sessionId: $stamp->sessionId,
      expiresIn: $message->expiresIn,
      direction: InterruptDirection::Outward,
      jobId: $stamp->jobId,
    ));
  }

}
