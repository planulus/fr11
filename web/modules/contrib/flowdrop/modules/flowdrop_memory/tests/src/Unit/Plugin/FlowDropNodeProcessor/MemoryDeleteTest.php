<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryDelete;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;

/**
 * Tests the MemoryDelete node processor.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(MemoryDelete::class)]
class MemoryDeleteTest extends UnitTestCase {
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
   * @var \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryDelete
   */
  private MemoryDelete $processor;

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
    $this->processor = new MemoryDelete(
      [],
      'memory_delete',
      ['id' => 'memory_delete'],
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
  private function stubParams(string $scope, string $key): ObjectProphecy {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->getString('scope', 'global')->willReturn($scope);
    $params->getString('key')->willReturn($key);
    $params->getString('backend', 'static')->willReturn('static');
    return $params;
  }

  // ---------------------------------------------------------------------------
  // process — delete behaviour
  // ---------------------------------------------------------------------------

  /**
   * Tests process().
   */
  public function testProcessCallsDeleteOnManager(): void {
    $params = $this->stubParams('global', 'chat_history');
    $this->memoryManager->delete('global', '', 'chat_history', 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessDeletesWithContextualWorkflowScope(): void {
    $this->processor->setExecutionContext($this->makeContext(workflowId: 'wf-42'));

    $params = $this->stubParams('workflow', 'my_key');
    $this->memoryManager->delete('workflow', 'wf-42', 'my_key', 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessDeletesWithContextualPipelineScope(): void {
    $this->processor->setExecutionContext($this->makeContext(pipelineId: 'pl-99'));

    $params = $this->stubParams('pipeline', 'key');
    $this->memoryManager->delete('pipeline', 'pl-99', 'key', 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessDeletesWithSessionScopeFromContext(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['session_id' => 'sess-abc']));

    $params = $this->stubParams('session', 'chat_history');
    $this->memoryManager->delete('session', 'sess-abc', 'chat_history', 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessDefaultsToGlobalScopeWithEmptyScopeId(): void {
    $params = $this->stubParams('global', 'key');
    $this->memoryManager->delete('global', '', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('global', $output['scope']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessDeletesWithContextualExecutionScope(): void {
    $this->processor->setExecutionContext($this->makeContext(executionId: 'ex-7'));

    $params = $this->stubParams('execution', 'key');
    $this->memoryManager->delete('execution', 'ex-7', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('ex-7', $output['resolved_scope_id']);
  }

  /**
   * An unrecognised scope name degrades to the shared bucket, not a refusal.
   *
   * Only the two identity scopes refuse; everything else — including a scope
   * name no resolver knows — falls through the resolver's `default` arm to
   * '', which the backend maps to `__global__`. Worth pinning because the
   * refusal path and this fallback path both produce an empty
   * `resolved_scope_id`, and they mean opposite things.
   *
   * Covers spec-registry: MEM-13 (non-identity scopes keep degrading to '').
   */
  public function testProcessDegradesUnknownScopeToTheSharedBucket(): void {
    $this->processor->setExecutionContext($this->makeContext());

    $params = $this->stubParams('not_a_known_scope', 'key');
    $this->memoryManager->delete('not_a_known_scope', '', 'key', 'static')->shouldBeCalled();
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * A `user` scope refuses when no execution context was injected at all.
   *
   * The identity-less execution paths MEM-6 names — the launch endpoint,
   * the queue, cron, drush — reach process() with no context set, which is
   * a different arm of the resolver from a context that merely carries no
   * `user_id`. Both must refuse.
   *
   * Covers spec-registry: MEM-6 (no context refuses too).
   */
  public function testProcessRefusesUserScopeWithNoExecutionContext(): void {
    $params = $this->stubParams('user', 'pref');
    $this->memoryManager->delete(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertFalse($output['success']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  // ---------------------------------------------------------------------------
  // process — output shape
  // ---------------------------------------------------------------------------

  /**
   * Tests process().
   */
  public function testProcessReturnsTrueForSuccess(): void {
    $params = $this->stubParams('global', 'key');
    $this->memoryManager->delete('global', '', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsKeyInOutput(): void {
    $params = $this->stubParams('global', 'chat_history');
    $this->memoryManager->delete('global', '', 'chat_history', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('chat_history', $output['key']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsResolvedScopeIdInOutput(): void {
    $this->processor->setExecutionContext($this->makeContext(workflowId: 'wf-99'));

    $params = $this->stubParams('workflow', 'key');
    $this->memoryManager->delete('workflow', 'wf-99', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('wf-99', $output['resolved_scope_id']);
  }

  // ---------------------------------------------------------------------------
  // process — refused scope
  // ---------------------------------------------------------------------------

  /**
   * A `user` scope with no uid drops the delete instead of hitting global.
   *
   * Covers spec-registry: MEM-7 (refusal is honoured by every consumer).
   */
  public function testProcessRefusesUserScopeWithoutUserId(): void {
    $this->processor->setExecutionContext($this->makeContext());

    $params = $this->stubParams('user', 'pref');
    $this->memoryManager->delete(Argument::cetera())->shouldNotBeCalled();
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

    $params = $this->stubParams('session', 'pref');
    $this->memoryManager->delete(Argument::cetera())->shouldNotBeCalled();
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

    $params = $this->stubParams('user', 'pref');
    $this->memoryManager->delete(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertFalse($output['success']);
  }

  /**
   * A real uid deletes from that user's own bucket.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testProcessDeletesUserScopeWithRealUid(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['user_id' => '7']));

    $params = $this->stubParams('user', 'pref');
    $this->memoryManager->delete('user', '7', 'pref', 'static')->shouldBeCalled();
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
    $this->assertSame('7', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessExposesAllRequiredOutputKeys(): void {
    $params = $this->stubParams('global', 'key');
    $this->memoryManager->delete('global', '', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertArrayHasKey('success', $output);
    $this->assertArrayHasKey('key', $output);
    $this->assertArrayHasKey('scope', $output);
    $this->assertArrayHasKey('resolved_scope_id', $output);
  }

}
