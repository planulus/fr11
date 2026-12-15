<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryWrite;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;

/**
 * Tests the MemoryWrite node processor.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(MemoryWrite::class)]
class MemoryWriteTest extends UnitTestCase {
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
   * @var \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryWrite
   */
  private MemoryWrite $processor;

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
    $this->processor = new MemoryWrite(
      [],
      'memory_write',
      ['id' => 'memory_write'],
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
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface>
   *   The stubbed prophecy.
   */
  private function stubParams(string $scope, string $key, mixed $value, int $ttl = 0): ObjectProphecy {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->getString('scope', 'global')->willReturn($scope);
    $params->getString('key')->willReturn($key);
    $params->get('value')->willReturn($value);
    $params->getInt('ttl', 0)->willReturn($ttl);
    $params->getString('backend', 'static')->willReturn('static');
    return $params;
  }

  /**
   * Tests process().
   */
  public function testProcessWritesToGlobalScope(): void {
    $params = $this->stubParams('global', 'counter', 99);
    $this->memoryManager->set('global', '', 'counter', 99, NULL, 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessWritesWithContextualWorkflowScope(): void {
    $this->processor->setExecutionContext($this->makeContext(workflowId: 'wf-42'));

    $params = $this->stubParams('workflow', 'my_key', 'my_value');
    $this->memoryManager->set('workflow', 'wf-42', 'my_key', 'my_value', NULL, 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessPassesTtlToBackendWhenPositive(): void {
    $params = $this->stubParams('global', 'key', 'val', 300);
    $this->memoryManager->set('global', '', 'key', 'val', 300, 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessPassesNullTtlToBackendWhenZero(): void {
    $params = $this->stubParams('global', 'key', 'val', 0);
    $this->memoryManager->set('global', '', 'key', 'val', NULL, 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * A negative TTL is treated as "no expiry", not passed through.
   *
   * The guard is `$ttl > 0`, so every non-positive value collapses to NULL.
   * Only 0 and a positive value were exercised before; a negative TTL
   * reaching a backend that stores it verbatim would expire the row
   * immediately.
   */
  public function testProcessTreatsNegativeTtlAsNoExpiry(): void {
    $params = $this->stubParams('global', 'key', 'val', -30);
    $this->memoryManager->set('global', '', 'key', 'val', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
  }

  /**
   * A `session` scope refuses when no execution context was injected at all.
   *
   * The identity-less execution paths MEM-13 names — the launch endpoint,
   * the queue, cron, drush — reach process() with no context set, which is
   * a different arm of the resolver from a context that merely carries no
   * `session_id`. Both must refuse.
   *
   * Covers spec-registry: MEM-13 (no context refuses too).
   */
  public function testProcessRefusesSessionScopeWithNoExecutionContext(): void {
    $params = $this->stubParams('session', 'chat_history', 'turn');
    $this->memoryManager->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertFalse($output['success']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * A non-scalar `user_id` in metadata refuses rather than stringifying.
   *
   * Metadata is untyped, so a wired-in array or object can reach the
   * resolver; it narrows to '' and the identity scope then refuses. Without
   * that narrowing a plain cast would have raised, or worse produced a
   * bucket name from an array.
   *
   * Covers spec-registry: MEM-6 (a non-castable user_id refuses).
   */
  public function testProcessRefusesUserScopeForNonScalarUserId(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['user_id' => ['nested' => 7]]));

    $params = $this->stubParams('user', 'pref', 'dark-mode');
    $this->memoryManager->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertFalse($output['success']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsTrueForSuccess(): void {
    $params = $this->stubParams('global', 'key', 'value');
    $this->memoryManager->set('global', '', 'key', 'value', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsKeyInOutput(): void {
    $params = $this->stubParams('global', 'my_key', 'val');
    $this->memoryManager->set('global', '', 'my_key', 'val', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('my_key', $output['key']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsScopeInOutput(): void {
    $params = $this->stubParams('global', 'key', 'val');
    $this->memoryManager->set('global', '', 'key', 'val', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('global', $output['scope']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsResolvedScopeIdInOutput(): void {
    $this->processor->setExecutionContext($this->makeContext(workflowId: 'wf-99'));

    $params = $this->stubParams('workflow', 'key', 'val');
    $this->memoryManager->set('workflow', 'wf-99', 'key', 'val', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('wf-99', $output['resolved_scope_id']);
  }

  /**
   * A `user` scope with no uid drops the write instead of sharing a bucket.
   *
   * Covers spec-registry: MEM-7 (refusal is honoured by every consumer).
   */
  public function testProcessRefusesUserScopeWithoutUserId(): void {
    $this->processor->setExecutionContext($this->makeContext());

    $params = $this->stubParams('user', 'pref', 'dark-mode');
    $this->memoryManager->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertFalse($output['success']);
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

    $params = $this->stubParams('session', 'pref', 'dark-mode');
    $this->memoryManager->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertFalse($output['success']);
    $this->assertSame('session', $output['scope']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * The same refusal for an anonymous (uid 0) owner.
   *
   * Covers spec-registry: MEM-7 (refusal is honoured by every consumer).
   */
  public function testProcessRefusesUserScopeForAnonymousUid(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['user_id' => 0]));

    $params = $this->stubParams('user', 'pref', 'dark-mode');
    $this->memoryManager->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertFalse($output['success']);
  }

  /**
   * A real uid writes into that user's own bucket.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testProcessWritesUserScopeWithRealUid(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['user_id' => '7']));

    $params = $this->stubParams('user', 'pref', 'dark-mode');
    $this->memoryManager->set('user', '7', 'pref', 'dark-mode', NULL, 'static')->shouldBeCalled();
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
    $this->assertSame('7', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessExposesAllRequiredOutputKeys(): void {
    $params = $this->stubParams('global', 'k', 'v');
    $this->memoryManager->set('global', '', 'k', 'v', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertArrayHasKey('success', $output);
    $this->assertArrayHasKey('key', $output);
    $this->assertArrayHasKey('scope', $output);
    $this->assertArrayHasKey('resolved_scope_id', $output);
  }

}
