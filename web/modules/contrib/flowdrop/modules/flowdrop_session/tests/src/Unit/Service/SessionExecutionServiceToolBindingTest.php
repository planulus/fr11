<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Service\PayloadSealerInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Service\SessionExecutionService;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Only a SEALED tool binding on the trigger message reaches the orchestrator.
 *
 * The permission is checked where the binding is made; the seal is what lets
 * this path trust the record it reads back. A `tool_binding` planted in
 * message metadata by anyone else fails the seal and is ignored.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(SessionExecutionService::class)]
class SessionExecutionServiceToolBindingTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Builds the options for a message carrying the given metadata.
   *
   * @param array<string, mixed> $metadata
   *   The message metadata.
   * @param array<string, mixed>|null $unsealed
   *   What the sealer answers for the metadata's `tool_binding` value.
   *
   * @return array<string, mixed>
   *   The built options.
   */
  private function buildOptions(array $metadata, ?array $unsealed): array {
    $logger = $this->prophesize(LoggerChannelInterface::class);
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get('flowdrop_session')->willReturn($logger->reveal());
    $helper = $this->prophesize(OrchestratorHelperInterface::class);
    $helper->isStateGraph(Argument::any())->willReturn(TRUE);
    $sealer = $this->prophesize(PayloadSealerInterface::class);
    $sealer->unseal(Argument::any())->willReturn($unsealed);

    $service = new SessionExecutionService(
      $this->prophesize(EntityTypeManagerInterface::class)->reveal(),
      $loggerFactory->reveal(),
      $helper->reveal(),
      $this->prophesize(RoomWriterInterface::class)->reveal(),
      $this->prophesize(PipelineStorageRegistryInterface::class)->reveal(),
      $this->prophesize(TimeInterface::class)->reveal(),
      $this->prophesize(EventDispatcherInterface::class)->reveal(),
      NULL,
      NULL,
      NULL,
      NULL,
      $sealer->reveal(),
    );

    $session = $this->prophesize(FlowDropSessionInterface::class);
    $session->id()->willReturn('42');
    $session->getOwnerId()->willReturn(7);
    $message = $this->prophesize(FlowDropSessionMessageInterface::class);
    $message->id()->willReturn('99');
    $message->getSequenceNumber()->willReturn(3);
    $message->getMessageMetadata()->willReturn($metadata);

    $ref = new \ReflectionMethod(SessionExecutionService::class, 'buildOrchestrationOptions');
    $options = $ref->invoke($service, [], $session->reveal(), $message->reveal(), []);
    $this->assertIsArray($options);
    $result = [];
    foreach ($options as $key => $value) {
      $result[(string) $key] = $value;
    }
    return $result;
  }

  /**
   * A binding whose seal verifies is lifted into the options.
   *
   * Covers spec-registry: RT-TOOL-13 (the binding travels sealed).
   */
  public function testSealedBindingIsLifted(): void {
    $binding = ['port' => 'tools', 'refs' => [], 'provenance' => ['bound_by' => 'api']];
    $options = $this->buildOptions(['tool_binding' => ['payload' => $binding, 'seal' => 'ok']], $binding);

    $this->assertSame($binding, $options['tool_binding'] ?? NULL);
  }

  /**
   * A binding the sealer does not verify is ignored, never lifted.
   */
  public function testForgedBindingIsIgnored(): void {
    $planted = [
      'port' => 'tools',
      'refs' => [['source' => 'external_node', 'workflow_id' => 'x', 'node_id' => 'rm']],
      'provenance' => ['bound_by' => 'api'],
    ];
    $options = $this->buildOptions(['tool_binding' => $planted], NULL);

    $this->assertArrayNotHasKey('tool_binding', $options);
  }

  /**
   * No binding on the message, nothing in the options.
   */
  public function testNoBindingMeansNoOption(): void {
    $this->assertArrayNotHasKey('tool_binding', $this->buildOptions([], NULL));
  }

}
