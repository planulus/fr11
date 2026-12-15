<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests the ScopeResolutionTrait.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(\Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\ScopeResolutionTrait::class)]
class ScopeResolutionTraitTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * A minimal consumer that uses the trait and exposes its methods.
   *
   * @var \Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor\ScopeResolutionTraitConsumer
   */
  private ScopeResolutionTraitConsumer $consumer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->consumer = new ScopeResolutionTraitConsumer();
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
   *   Optional metadata.
   *
   * @return \Drupal\flowdrop\DTO\ExecutionContextDTO
   *   The context DTO.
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
   * Tests resolveScopeId().
   */
  public function testResolveScopeIdWithoutContextReturnsEmpty(): void {
    // No context set — every scope degrades to the empty string, except
    // the identity scopes `user` and `session`, which refuse (see the
    // *WithoutContextRefuses tests).
    $this->assertSame('', $this->consumer->resolve('workflow'));
    $this->assertSame('', $this->consumer->resolve('pipeline'));
    $this->assertSame('', $this->consumer->resolve('execution'));
    $this->assertSame('', $this->consumer->resolve('global'));
  }

  /**
   * Tests resolveScopeId().
   */
  public function testResolveScopeIdWorkflowReturnsWorkflowId(): void {
    $this->consumer->setExecutionContext($this->makeContext(workflowId: 'my-workflow'));
    $this->assertSame('my-workflow', $this->consumer->resolve('workflow'));
  }

  /**
   * Tests resolveScopeId().
   */
  public function testResolveScopeIdPipelineReturnsPipelineId(): void {
    $this->consumer->setExecutionContext($this->makeContext(pipelineId: 'my-pipeline'));
    $this->assertSame('my-pipeline', $this->consumer->resolve('pipeline'));
  }

  /**
   * Tests resolveScopeId().
   */
  public function testResolveScopeIdExecutionReturnsExecutionId(): void {
    $this->consumer->setExecutionContext($this->makeContext(executionId: 'my-execution'));
    $this->assertSame('my-execution', $this->consumer->resolve('execution'));
  }

  /**
   * Tests resolveScopeId().
   */
  public function testResolveScopeIdSessionReturnsSessionIdFromMetadata(): void {
    $this->consumer->setExecutionContext(
      $this->makeContext(metadata: ['session_id' => 'sess-abc-123'])
    );
    $this->assertSame('sess-abc-123', $this->consumer->resolve('session'));
  }

  /**
   * A `session` scope with no session_id metadata REFUSES to resolve.
   *
   * Returning '' here would send the operation to the backend's shared
   * `__global__` bucket — a session-scoped conversation buffer on an
   * identity-less path (launch endpoint, queue, cron, drush) splicing
   * every session's history into one shared conversation.
   *
   * Covers spec-registry: MEM-13 (session scope refuses without a session).
   */
  public function testResolveScopeIdSessionWithMissingMetadataRefuses(): void {
    $this->consumer->setExecutionContext($this->makeContext());
    $this->assertNull($this->consumer->resolve('session'));
  }

  /**
   * An empty-string session_id refuses too — '' is not an identity.
   *
   * Covers spec-registry: MEM-13 (session scope refuses without a session).
   */
  public function testResolveScopeIdSessionWithEmptySessionIdRefuses(): void {
    $this->consumer->setExecutionContext($this->makeContext(metadata: ['session_id' => '']));
    $this->assertNull($this->consumer->resolve('session'));
  }

  /**
   * Session id 0 refuses: session entity ids are positive integers.
   *
   * Both the int and the string spelling refuse, mirroring the `user`
   * scope's uid-0 treatment.
   *
   * Covers spec-registry: MEM-13 (session scope refuses without a session).
   */
  public function testResolveScopeIdSessionWithZeroSessionIdRefuses(): void {
    $this->consumer->setExecutionContext($this->makeContext(metadata: ['session_id' => 0]));
    $this->assertNull($this->consumer->resolve('session'));

    $this->consumer->setExecutionContext($this->makeContext(metadata: ['session_id' => '0']));
    $this->assertNull($this->consumer->resolve('session'));
  }

  /**
   * A `session` scope with no execution context at all refuses.
   *
   * Covers spec-registry: MEM-13 (session scope refuses without a session).
   */
  public function testResolveScopeIdSessionWithoutContextRefuses(): void {
    $this->assertNull($this->consumer->resolve('session'));
  }

  /**
   * A non-castable session_id (an array) refuses rather than becoming ''.
   *
   * Covers spec-registry: MEM-13 (session scope refuses without a session).
   */
  public function testResolveScopeIdSessionWithNonScalarSessionIdRefuses(): void {
    $this->consumer->setExecutionContext($this->makeContext(metadata: ['session_id' => ['nope']]));
    $this->assertNull($this->consumer->resolve('session'));
  }

  /**
   * Tests resolveScopeId().
   */
  public function testResolveScopeIdUserReturnsUserIdFromMetadata(): void {
    $this->consumer->setExecutionContext(
      $this->makeContext(metadata: ['user_id' => 'user-42'])
    );
    $this->assertSame('user-42', $this->consumer->resolve('user'));
  }

  /**
   * A `user` scope with no user_id metadata REFUSES instead of resolving.
   *
   * Returning '' here would send the operation to the backend's shared
   * `__global__` bucket — every identity-less execution path (launch
   * endpoint, queue, cron, drush) reading and writing one another's
   * per-user memory.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testResolveScopeIdUserWithMissingMetadataRefuses(): void {
    $this->consumer->setExecutionContext($this->makeContext());
    $this->assertNull($this->consumer->resolve('user'));
  }

  /**
   * An empty-string user_id refuses too — '' is not an identity.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testResolveScopeIdUserWithEmptyUserIdRefuses(): void {
    $this->consumer->setExecutionContext($this->makeContext(metadata: ['user_id' => '']));
    $this->assertNull($this->consumer->resolve('user'));
  }

  /**
   * Uid 0 (anonymous) refuses: it is the absence of an identity.
   *
   * EntityOwnerTrait reports 0, never NULL, for an anonymous owner, so
   * accepting it would put every anonymous visitor in one `user:0` bucket.
   * Both the int and the string spelling refuse.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testResolveScopeIdUserWithAnonymousUidRefuses(): void {
    $this->consumer->setExecutionContext($this->makeContext(metadata: ['user_id' => 0]));
    $this->assertNull($this->consumer->resolve('user'));

    $this->consumer->setExecutionContext($this->makeContext(metadata: ['user_id' => '0']));
    $this->assertNull($this->consumer->resolve('user'));
  }

  /**
   * A `user` scope with no execution context at all refuses.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testResolveScopeIdUserWithoutContextRefuses(): void {
    $this->assertNull($this->consumer->resolve('user'));
  }

  /**
   * A non-castable user_id (an array) refuses rather than becoming ''.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testResolveScopeIdUserWithNonScalarUserIdRefuses(): void {
    $this->consumer->setExecutionContext($this->makeContext(metadata: ['user_id' => ['nope']]));
    $this->assertNull($this->consumer->resolve('user'));
  }

  /**
   * The refusal warning names the node, pipeline and workflow.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testLogScopeRefusalWarnsWithNodeContext(): void {
    $this->consumer->setExecutionContext($this->makeContext(
      workflowId: 'wf-9',
      pipelineId: 'pl-9',
    ));

    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(
      Argument::containingString('@scope'),
      Argument::that(static fn (array $context): bool => $context['@scope'] === 'user'
        && $context['@operation'] === 'read'
        && $context['@node'] === 'node-id'
        && $context['@pipeline'] === 'pl-9'
        && $context['@workflow'] === 'wf-9'),
    )->shouldBeCalledOnce();

    $this->consumer->logRefusal($logger->reveal(), 'user', 'read');
  }

  /**
   * Tests resolveScopeId().
   */
  public function testResolveScopeIdGlobalReturnsEmpty(): void {
    $this->consumer->setExecutionContext($this->makeContext());
    $this->assertSame('', $this->consumer->resolve('global'));
  }

  /**
   * Tests resolveScopeId().
   */
  public function testResolveScopeIdUnknownScopeReturnsEmpty(): void {
    $this->consumer->setExecutionContext($this->makeContext());
    $this->assertSame('', $this->consumer->resolve('custom_unknown'));
    $this->assertSame('', $this->consumer->resolve(''));
  }

  /**
   * Tests setExecutionContext() and resolveScopeId().
   */
  public function testSetExecutionContextReplacesExistingContext(): void {
    $ctx1 = $this->makeContext(workflowId: 'wf-first');
    $ctx2 = $this->makeContext(workflowId: 'wf-second');

    $this->consumer->setExecutionContext($ctx1);
    $this->assertSame('wf-first', $this->consumer->resolve('workflow'));

    $this->consumer->setExecutionContext($ctx2);
    $this->assertSame('wf-second', $this->consumer->resolve('workflow'));
  }

  /**
   * Tests resolveScopeId().
   */
  public function testEachScopeResolvesDifferentContextValue(): void {
    $this->consumer->setExecutionContext($this->makeContext(
      workflowId: 'the-workflow',
      pipelineId: 'the-pipeline',
      executionId: 'the-execution',
      metadata: ['session_id' => 'the-session', 'user_id' => 'the-user'],
    ));

    $this->assertSame('the-workflow', $this->consumer->resolve('workflow'));
    $this->assertSame('the-pipeline', $this->consumer->resolve('pipeline'));
    $this->assertSame('the-execution', $this->consumer->resolve('execution'));
    $this->assertSame('the-session', $this->consumer->resolve('session'));
    $this->assertSame('the-user', $this->consumer->resolve('user'));
    $this->assertSame('', $this->consumer->resolve('global'));
  }

}
