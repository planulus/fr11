<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Core\Http\ClientFactory;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor\CallAndWaitNode;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Exception\ConnectException;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;

/**
 * Tests the outbound call-and-wait node.
 *
 * The node's whole job is an ordering: create the interrupt, tell the remote
 * where to answer, then pause. Getting that order wrong produces either a
 * callback URL pointing at nothing or a run waiting on a message nobody was
 * asked to send, so the order — not just the outcome — is what is pinned.
 *
 * spec-registry: INT-20
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
class CallAndWaitNodeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_session',
    'flowdrop_interrupt',
  ];

  /**
   * Requests the mocked HTTP client received.
   *
   * @var \Psr\Http\Message\RequestInterface[]
   */
  private array $sent = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_interrupt');
  }

  /**
   * A successful call creates the interrupt, calls out, then pauses.
   */
  public function testCallCreatesInterruptThenPauses(): void {
    $node = $this->nodeWithResponses([new GuzzleResponse(202)]);

    try {
      $node->process($this->params(['payload' => ['order' => 42]]));
      $this->fail('The node must pause by throwing InterruptRequiredException.');
    }
    catch (InterruptRequiredException $e) {
      // Expected — the pause is the success path.
    }

    $interrupt = $this->onlyInterrupt();
    $this->assertSame(InterruptType::ExternalCall, $interrupt->getType());
    $this->assertSame(InterruptDirection::Outward, $interrupt->getDirection());
    $this->assertSame(InterruptStatus::Pending, $interrupt->getStatus());

    // Bounded by construction: an external wait always expires, so a remote
    // that goes silent cannot strand the run.
    $expires = $interrupt->getExpires();
    $this->assertNotNull($expires);
    $this->assertGreaterThan(time(), $expires);

    $this->assertCount(1, $this->sent);
    $body = json_decode((string) $this->sent[0]->getBody(), TRUE);
    $this->assertIsArray($body);
    $this->assertSame(['order' => 42], $body['payload']);
    $this->assertSame($interrupt->uuid(), $body['interrupt_id']);
    $callbackUrl = $body['callback_url'] ?? NULL;
    $this->assertIsString($callbackUrl);
    $this->assertStringContainsString(
      '/api/flowdrop/interrupts/' . $interrupt->uuid() . '/callback',
      $callbackUrl,
      'The remote is told to answer the interrupt that already exists.',
    );
  }

  /**
   * A failed outbound call cancels the interrupt instead of pausing.
   *
   * The run would otherwise sit paused for the full TTL waiting on a
   * message nobody was ever asked to send.
   */
  public function testFailedCallCancelsTheInterrupt(): void {
    $node = $this->nodeWithResponses([
      new ConnectException('refused', new Request('POST', 'https://example.com/hook')),
    ]);

    try {
      $node->process($this->params());
      $this->fail('A failed call must not pause the workflow.');
    }
    catch (\RuntimeException $e) {
      // \RuntimeException is what routes to the node's error edge.
      $this->assertStringContainsString('outbound call', $e->getMessage());
      $this->assertNotInstanceOf(InterruptRequiredException::class, $e);
    }

    $this->assertSame(
      InterruptStatus::Cancelled,
      $this->onlyInterrupt()->getStatus(),
      'The pause is released when the call it was waiting on never went out.',
    );
  }

  /**
   * An unbounded wait is refused, and nothing is created or sent.
   */
  public function testUnboundedWaitIsRefused(): void {
    $node = $this->nodeWithResponses([new GuzzleResponse(202)]);

    $this->expectException(InvalidNodeConfigurationException::class);
    try {
      $node->process($this->params(['expires_in' => 0]));
    }
    finally {
      $this->assertSame([], $this->interrupts(), 'Nothing may be left pending.');
      $this->assertSame([], $this->sent, 'Nothing may be sent.');
    }
  }

  /**
   * A rejected URL leaves no pending interrupt behind.
   */
  public function testRejectedUrlCreatesNothing(): void {
    $node = $this->nodeWithResponses([new GuzzleResponse(202)]);

    try {
      $node->process($this->params(['url' => 'ftp://example.com/hook']));
      $this->fail('A non-http scheme must be refused.');
    }
    catch (InvalidNodeConfigurationException $e) {
      $this->assertStringContainsString('scheme', $e->getMessage());
    }

    $this->assertSame([], $this->interrupts());
    $this->assertSame([], $this->sent);
  }

  /**
   * A redirect into a private range is refused and cancels the interrupt.
   *
   * The pre-flight check and the CURLOPT_RESOLVE pinning both bind the host
   * the author typed, so without a per-hop check a public endpoint could
   * bounce this node's POST — callback URL and payload included — onto the
   * metadata service. The refusal must behave like any other failed outbound
   * call: no pause, and nothing left pending.
   *
   * Covers spec-registry: NET-2 (every hop is re-validated), INT-20.
   */
  public function testRedirectIntoPrivateRangeIsRefusedAndCancelsTheInterrupt(): void {
    $node = $this->nodeWithResponses(
      [
        new GuzzleResponse(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        new GuzzleResponse(202),
      ],
      [
        'public.example.com' => '93.184.216.34',
        '169.254.169.254' => '169.254.169.254',
      ],
    );

    try {
      $node->process($this->params([
        'url' => 'https://public.example.com/hook',
        'allow_internal_requests' => FALSE,
      ]));
      $this->fail('A redirect onto a link-local address must not be followed.');
    }
    catch (\RuntimeException $e) {
      $this->assertNotInstanceOf(InterruptRequiredException::class, $e);
      $this->assertStringContainsString('refused to follow a redirect', $e->getMessage());
    }

    $this->assertSame(
      InterruptStatus::Cancelled,
      $this->onlyInterrupt()->getStatus(),
      'A call that was turned away mid-flight leaves no pause behind.',
    );
    $this->assertCount(
      1,
      $this->sent,
      'Only the first hop is ever issued; the redirect is never followed.',
    );
  }

  /**
   * Resume hands the callback body downstream unmodified.
   */
  public function testResumeReturnsTheCallbackBodyVerbatim(): void {
    $node = $this->nodeWithResponses([new GuzzleResponse(202)]);
    $payload = ['decision' => 'approved', 'nested' => ['score' => 7]];

    $resolved = $this->createMock('Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface');
    $resolved->method('getResponseData')->willReturn($payload);
    $resolved->method('getInterruptId')->willReturn('uuid-1');
    $resolved->method('getResolvedAt')->willReturn(1234567890);

    $output = $node->resume($resolved, $this->params());

    $this->assertSame($payload, $output['response'],
      'Only the workflow author knows the remote contract; reshaping it here would corrupt it.');
    $this->assertSame('uuid-1', $output['interrupt_id']);
    $this->assertSame(1234567890, $output['response_time']);
  }

  /**
   * Builds the node with a mocked HTTP client.
   *
   * @param array<int, mixed> $responses
   *   Queued Guzzle responses or exceptions.
   * @param array<string, string> $hosts
   *   Hostname => IP, standing in for DNS a kernel test must not perform.
   */
  private function nodeWithResponses(array $responses, array $hosts = []): CallAndWaitNode {
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(function (callable $handler) {
      return function (RequestInterface $request, array $options) use ($handler) {
        $this->sent[] = $request;
        return $handler($request, $options);
      };
    });
    $this->container->set('http_client_factory', new ClientFactory($stack));

    $node = TestableCallAndWaitNode::create($this->container, [], 'call_and_wait', []);
    $this->assertInstanceOf(TestableCallAndWaitNode::class, $node);
    $node->hosts = $hosts;
    return $node;
  }

  /**
   * Builds a parameter bag with workable defaults.
   *
   * @param array<string, mixed> $overrides
   *   Parameters to override.
   */
  private function params(array $overrides = []): ParameterBag {
    return new ParameterBag($overrides + [
      'url' => 'https://example.com/hook',
      // Skips DNS resolution, which a kernel test must not depend on.
      'allow_internal_requests' => TRUE,
      'expires_in' => 600,
      'payload' => [],
    ]);
  }

  /**
   * Returns every persisted interrupt.
   *
   * @return \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface[]
   *   The interrupts.
   */
  private function interrupts(): array {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt');
    $storage->resetCache();
    return array_filter(
      $storage->loadMultiple(),
      static fn($entity) => $entity instanceof FlowDropInterruptInterface,
    );
  }

  /**
   * Returns the single persisted interrupt.
   */
  private function onlyInterrupt(): FlowDropInterruptInterface {
    $interrupts = $this->interrupts();
    $this->assertCount(1, $interrupts);
    $interrupt = reset($interrupts);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    return $interrupt;
  }

}

/**
 * Test double that stubs DNS resolution to avoid real network lookups.
 */
class TestableCallAndWaitNode extends CallAndWaitNode {

  /**
   * Hostname => IP resolution table.
   *
   * @var array<string, string>
   */
  public array $hosts = [];

  /**
   * {@inheritdoc}
   */
  protected function resolveHostname(string $host): ?string {
    return $this->hosts[$host] ?? NULL;
  }

}
