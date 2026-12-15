<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_session\Room\RoomReader;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepository;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomWriter;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Serializer\SessionApiNormalizer;
use Drupal\flowdrop_session\Service\DeferredMessageProcessor;
use Drupal\flowdrop_session\Service\SessionExecutionService;
use Drupal\flowdrop_session\Service\SessionRunControl;
use Drupal\flowdrop_session\Service\SessionRunControlInterface;
use Drupal\flowdrop_session\Service\SessionTurnServiceInterface;
use Drupal\flowdrop_session\Service\ToolArtifactParking;
use Drupal\flowdrop_session\Service\ToolArtifactParkingInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The session contracts resolve, and nothing in core depends on the facade.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(DeferredMessageProcessor::class)]
class SessionContractsWiringTest extends WorkflowExecutionTestBase {

  /**
   * Each contract alias resolves to its own implementation.
   */
  public function testContractsResolve(): void {
    $this->assertInstanceOf(RoomRepository::class, $this->container->get(RoomRepositoryInterface::class));
    $this->assertInstanceOf(RoomWriter::class, $this->container->get(RoomWriterInterface::class));
    $this->assertInstanceOf(RoomReader::class, $this->container->get(RoomReaderInterface::class));
    $this->assertInstanceOf(SessionRunControl::class, $this->container->get(SessionRunControlInterface::class));
    $this->assertInstanceOf(ToolArtifactParking::class, $this->container->get(ToolArtifactParkingInterface::class));
    $this->assertInstanceOf(SessionApiNormalizer::class, $this->container->get(SessionApiNormalizer::class));
  }

  /**
   * The deferred processor is built with the execution service, no lookup.
   *
   * It used to fetch the execution service from the container to break a
   * construction cycle through the session service; the cycle is gone, so
   * building the turn verb (which needs the processor, which needs the
   * execution service) must work in one go.
   */
  public function testDeferredProcessorHoldsTheExecutionServiceDirectly(): void {
    $this->assertInstanceOf(SessionTurnServiceInterface::class, $this->container->get(SessionTurnServiceInterface::class));
    $processor = $this->container->get('flowdrop_session.deferred_message_processor');
    $this->assertInstanceOf(DeferredMessageProcessor::class, $processor);
    $held = (new \ReflectionProperty(DeferredMessageProcessor::class, 'messageProcessor'))->getValue($processor);
    $this->assertInstanceOf(SessionExecutionService::class, $held);
    $this->assertSame($this->container->get('flowdrop_session.execution_service'), $held);
  }

  /**
   * The facade service is deprecated, and no other service references it.
   */
  public function testNoServiceDependsOnTheDeprecatedFacade(): void {
    $container = $this->container;
    $this->assertInstanceOf(ContainerBuilder::class, $container);
    $definitions = $container->getDefinitions();
    $facade = $definitions['flowdrop_session.service'] ?? NULL;
    $this->assertNotNull($facade);
    $this->assertTrue($facade->isDeprecated());

    $dependents = [];
    foreach ($definitions as $id => $definition) {
      $encoded = serialize($definition->getArguments());
      if ($id !== 'flowdrop_session.service' && str_contains($encoded, 'flowdrop_session.service')) {
        $dependents[] = $id;
      }
    }
    $this->assertSame([], $dependents);
  }

}
