<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryRead;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;

/**
 * Tests the MemoryRead node processor.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(MemoryRead::class)]
class MemoryReadTest extends UnitTestCase {
  use ProphecyTrait;

  /**
   * The memory manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_memory\Service\MemoryManager>
   */
  private $memoryManager;

  /**
   * The processor under test.
   *
   * @var \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryRead
   */
  private MemoryRead $processor;

  /**
   * The logger mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->memoryManager = $this->prophesize(MemoryManager::class);
    $this->logger = $this->prophesize(LoggerInterface::class);
    $this->processor = new MemoryRead(
      [],
      'memory_read',
      ['id' => 'memory_read'],
      $this->memoryManager->reveal(),
      $this->logger->reveal(),
    );
  }

  /**
   * Builds an ExecutionContextDTO for testing.
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param string $pipelineId
   *   The pipeline ID.
   * @param string $executionId
   *   The execution ID.
   * @param array<string, mixed> $metadata
   *   The execution context metadata.
   */
  private function makeContext(
    string $workflowId = 'wf-id',
    string $pipelineId = 'pl-id',
    string $executionId = 'ex-id',
    array $metadata = [],
  ): ExecutionContextDTO {
    return new ExecutionContextDTO([], $workflowId, $pipelineId, $executionId, 'node-id', $metadata);
  }

  /**
   * Stubs a ParameterBagInterface prophecy.
   *
   * @param string $scope
   *   The scope string.
   * @param string $key
   *   The key string.
   * @param mixed $default
   *   The default value.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface>
   *   The params prophecy.
   */
  private function stubParams(string $scope, string $key, mixed $default = NULL): ObjectProphecy {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->getString('scope', 'global')->willReturn($scope);
    $params->getString('key')->willReturn($key);
    $params->get('default_value')->willReturn($default);
    $params->getString('backend', 'static')->willReturn('static');
    return $params;
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsValueFromMemory(): void {
    $params = $this->stubParams('global', 'counter');
    $this->memoryManager->get('global', '', 'counter', NULL, 'static')->willReturn(42);
    $this->memoryManager->has('global', '', 'counter', 'static')->willReturn(TRUE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame(42, $output['value']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsDefaultWhenKeyNotFound(): void {
    $params = $this->stubParams('global', 'missing', 'default_val');
    $this->memoryManager->get('global', '', 'missing', 'default_val', 'static')->willReturn('default_val');
    $this->memoryManager->has('global', '', 'missing', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('default_val', $output['value']);
    $this->assertFalse($output['found']);
  }

  /**
   * Tests process().
   */
  public function testProcessSetFoundTrueWhenKeyExists(): void {
    $params = $this->stubParams('global', 'present');
    $this->memoryManager->get('global', '', 'present', NULL, 'static')->willReturn('yes');
    $this->memoryManager->has('global', '', 'present', 'static')->willReturn(TRUE);

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['found']);
  }

  /**
   * Tests process().
   */
  public function testProcessSetFoundFalseWhenKeyAbsent(): void {
    $params = $this->stubParams('global', 'absent');
    $this->memoryManager->get('global', '', 'absent', NULL, 'static')->willReturn(NULL);
    $this->memoryManager->has('global', '', 'absent', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertFalse($output['found']);
  }

  /**
   * Tests process().
   */
  public function testProcessDefaultsToGlobalScope(): void {
    $params = $this->stubParams('global', 'key');
    $this->memoryManager->get('global', '', 'key', NULL, 'static')->willReturn('val');
    $this->memoryManager->has('global', '', 'key', 'static')->willReturn(TRUE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('global', $output['scope']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessResolvesWorkflowScopeFromContext(): void {
    $this->processor->setExecutionContext($this->makeContext(workflowId: 'wf-42'));

    $params = $this->stubParams('workflow', 'key');
    $this->memoryManager->get('workflow', 'wf-42', 'key', NULL, 'static')->willReturn('wf-val');
    $this->memoryManager->has('workflow', 'wf-42', 'key', 'static')->willReturn(TRUE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('workflow', $output['scope']);
    $this->assertSame('wf-42', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessResolvesPipelineScopeFromContext(): void {
    $this->processor->setExecutionContext($this->makeContext(pipelineId: 'pl-99'));

    $params = $this->stubParams('pipeline', 'key');
    $this->memoryManager->get('pipeline', 'pl-99', 'key', NULL, 'static')->willReturn('pl-val');
    $this->memoryManager->has('pipeline', 'pl-99', 'key', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('pl-99', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsKeyInOutput(): void {
    $params = $this->stubParams('global', 'my_key');
    $this->memoryManager->get('global', '', 'my_key', NULL, 'static')->willReturn(NULL);
    $this->memoryManager->has('global', '', 'my_key', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('my_key', $output['key']);
  }

  /**
   * A `user` scope with no uid reads nothing and returns the default.
   *
   * The backend must not be touched at all: '' would have sent the read to
   * the shared `__global__` bucket.
   *
   * Covers spec-registry: MEM-7 (refusal is honoured by every consumer).
   */
  public function testProcessRefusesUserScopeWithoutUserId(): void {
    $this->processor->setExecutionContext($this->makeContext());

    $params = $this->stubParams('user', 'pref', 'fallback');
    $this->memoryManager->get(Argument::cetera())->shouldNotBeCalled();
    $this->memoryManager->has(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('fallback', $output['value']);
    $this->assertFalse($output['found']);
    $this->assertSame('user', $output['scope']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * A `session` scope with no session identity refuses the same way.
   *
   * Covers spec-registry: MEM-13 (session scope refuses without a session).
   */
  public function testProcessRefusesSessionScopeWithoutSessionId(): void {
    $this->processor->setExecutionContext($this->makeContext());

    $params = $this->stubParams('session', 'pref', 'fallback');
    $this->memoryManager->get(Argument::cetera())->shouldNotBeCalled();
    $this->memoryManager->has(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('fallback', $output['value']);
    $this->assertFalse($output['found']);
    $this->assertSame('session', $output['scope']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * The same refusal for an anonymous (uid 0) owner.
   *
   * Covers spec-registry: MEM-7 (refusal is honoured by every consumer).
   */
  public function testProcessRefusesUserScopeForAnonymousUid(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['user_id' => '0']));

    $params = $this->stubParams('user', 'pref');
    $this->memoryManager->get(Argument::cetera())->shouldNotBeCalled();
    $this->memoryManager->has(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertNull($output['value']);
    $this->assertFalse($output['found']);
  }

  /**
   * A real uid still resolves and reads that user's bucket.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testProcessResolvesUserScopeFromRealUid(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['user_id' => '7']));

    $params = $this->stubParams('user', 'pref');
    $this->memoryManager->get('user', '7', 'pref', NULL, 'static')->willReturn('mine');
    $this->memoryManager->has('user', '7', 'pref', 'static')->willReturn(TRUE);
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('mine', $output['value']);
    $this->assertSame('7', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessExposesAllRequiredOutputKeys(): void {
    $params = $this->stubParams('global', 'k');
    $this->memoryManager->get('global', '', 'k', NULL, 'static')->willReturn(NULL);
    $this->memoryManager->has('global', '', 'k', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertArrayHasKey('value', $output);
    $this->assertArrayHasKey('found', $output);
    $this->assertArrayHasKey('key', $output);
    $this->assertArrayHasKey('scope', $output);
    $this->assertArrayHasKey('resolved_scope_id', $output);
  }

}
