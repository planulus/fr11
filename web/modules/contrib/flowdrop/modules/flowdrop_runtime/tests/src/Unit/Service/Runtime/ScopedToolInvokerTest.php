<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop\DTO\Tool\ToolResultWithArtifactsInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Runtime\ScopedToolInvoker;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Tests the ScopedToolInvoker — the tool-call security boundary.
 *
 * Covers spec-registry: RT-TOOL-2 (the artifact-lifting tests).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ScopedToolInvoker::class)]
class ScopedToolInvokerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The node runtime mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface>
   */
  private $nodeRuntime;

  /**
   * The plugin manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager>
   */
  private $pluginManager;

  /**
   * The entity type manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeManagerInterface>
   */
  private $entityTypeManager;

  /**
   * The logger mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * Builds an invoker scoped to the given allow-list over one tool node.
   *
   * Pass $pipeline (+ $dispatcher) to exercise tool-call job recording.
   *
   * @param array<int, string> $allowedNodeIds
   *   The node IDs the invoker is scoped to.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface|null $pipeline
   *   The pipeline to record tool-call jobs against, if any.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $dispatcher
   *   The event dispatcher, if job recording is exercised.
   * @param string $consumerNodeId
   *   The node ID of the tool-invoking consumer.
   */
  private function invoker(
    array $allowedNodeIds,
    ?FlowDropPipelineRuntimeInterface $pipeline = NULL,
    ?EventDispatcherInterface $dispatcher = NULL,
    string $consumerNodeId = '',
  ): ScopedToolInvoker {
    $graph = new DependencyGraph(
      ["search_1" => new DependencyNode("search_1", "search_type", "Web Search", ["cfg" => 1])],
      [],
      [],
      [],
    );

    $this->nodeRuntime = $this->prophesize(NodeRuntimeServiceInterface::class);
    $this->pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);

    // Wire node type -> executor plugin -> processor (valid params by default).
    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn("search_plugin");
    // "q" is connectable and unpinned, so the model's "q" arg passes through.
    $nodeType->getParameters()->willReturn(["q" => ["connectable" => TRUE]]);
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load("search_type")->willReturn($nodeType->reveal());
    $this->entityTypeManager->getStorage("flowdrop_node_type")->willReturn($storage->reveal());

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    // Exposure is config-only (the node type's parameters map); with no
    // exposed_by_default flag, every connectable param is exposed by default.
    $processor->getParameterSchema()->willReturn([]);
    $this->pluginManager->createInstance("search_plugin")->willReturn($processor->reveal());

    $this->logger = $this->prophesize(LoggerInterface::class);

    return new ScopedToolInvoker(
      $allowedNodeIds,
      $graph,
      new NodeExecutionContext("w", "p", []),
      "exec_1",
      $this->pluginManager->reveal(),
      $this->entityTypeManager->reveal(),
      $this->nodeRuntime->reveal(),
      $this->logger->reveal(),
      $consumerNodeId,
      $pipeline,
      $dispatcher,
    );
  }

  /**
   * An unauthorized node is rejected outright (never executed).
   */
  public function testRejectsUnauthorizedNode(): void {
    $invoker = $this->invoker(["search_1"]);

    // The runtime must never be called for an unauthorized node.
    $this->nodeRuntime->executeNode(Argument::cetera())->shouldNotBeCalled();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Unauthorized tool call");
    $invoker->invokeTool("evil_node", []);
  }

  /**
   * An authorized call runs the tool node and returns its output.
   */
  public function testInvokesAuthorizedNode(): void {
    $invoker = $this->invoker(["search_1"]);

    $output = new Output();
    $output->setSuccess();
    $output->setOutput("answer", 42);
    $this->nodeRuntime
      ->executeNode("exec_1", "search_1", "search_type", ["q" => "hi"], ["cfg" => 1], Argument::any())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $result = $invoker->invokeTool("search_1", ["q" => "hi"]);

    $this->assertTrue($result->isSuccess());
    $this->assertArrayHasKey("answer", $result->getData());
    $this->assertSame(42, $result->getData()["answer"]);
  }

  /**
   * A valid reserved-key entry is lifted into the result's artifacts.
   *
   * The reserved output key is removed from `data` either way, so it never
   * leaks into a tool's prose data.
   */
  public function testValidArtifactEntryIsLiftedFromReservedOutputKey(): void {
    $invoker = $this->invoker(["search_1"]);

    $output = new Output();
    $output->setSuccess();
    $output->setOutput("answer", 42);
    $output->setOutput(ReservedName::ARTIFACTS, [
      ["type" => "link", "payload" => ["url" => "https://example.com"]],
    ]);
    $this->nodeRuntime
      ->executeNode(Argument::cetera())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $result = $invoker->invokeTool("search_1", ["q" => "hi"]);

    $this->assertTrue($result->isSuccess());
    $this->assertInstanceOf(ToolResultWithArtifactsInterface::class, $result);
    $this->assertSame(
      [["type" => "link", "payload" => ["url" => "https://example.com"]]],
      $result->getArtifacts(),
    );
    // The reserved key never leaks into the prose-facing data.
    $this->assertArrayNotHasKey(ReservedName::ARTIFACTS, $result->getData());
    $this->assertSame(42, $result->getData()["answer"]);
  }

  /**
   * Invalid artifact entries are dropped, never surfaced or fatal.
   *
   * A non-array entry, one missing/empty `type`, and one with a non-array
   * `payload` are all dropped; only the one well-formed entry survives.
   */
  public function testInvalidArtifactEntriesAreDroppedNotFatal(): void {
    $invoker = $this->invoker(["search_1"]);

    $output = new Output();
    $output->setSuccess();
    $output->setOutput(ReservedName::ARTIFACTS, [
      "not-an-array",
      ["type" => "", "payload" => ["a" => 1]],
      ["type" => "link", "payload" => "not-an-array"],
      ["type" => "link", "payload" => ["url" => "https://ok.example.com"]],
    ]);
    $this->nodeRuntime
      ->executeNode(Argument::cetera())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $result = $invoker->invokeTool("search_1", ["q" => "hi"]);

    $this->assertTrue($result->isSuccess());
    $this->assertInstanceOf(ToolResultWithArtifactsInterface::class, $result);
    $this->assertSame(
      [["type" => "link", "payload" => ["url" => "https://ok.example.com"]]],
      $result->getArtifacts(),
    );
  }

  /**
   * No reserved key at all: an ordinary success result carries no artifacts.
   */
  public function testNoArtifactsKeyMeansNoArtifacts(): void {
    $invoker = $this->invoker(["search_1"]);

    $output = new Output();
    $output->setSuccess();
    $output->setOutput("answer", 42);
    $this->nodeRuntime
      ->executeNode(Argument::cetera())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $result = $invoker->invokeTool("search_1", ["q" => "hi"]);

    $this->assertInstanceOf(ToolResultWithArtifactsInterface::class, $result);
    $this->assertSame([], $result->getArtifacts());
  }

  /**
   * A declined/failed tool call carries no artifacts (RT-GATE-5 context).
   *
   * A ToolResult::error() never carries artifacts — there is no output to
   * have lifted them from.
   */
  public function testFailedExecutionCarriesNoArtifacts(): void {
    $invoker = $this->invoker(["search_1"]);

    $output = new Output();
    $output->setError("downstream boom");
    $this->nodeRuntime
      ->executeNode(Argument::cetera())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $result = $invoker->invokeTool("search_1", ["q" => "hi"]);

    $this->assertFalse($result->isSuccess());
    $this->assertInstanceOf(ToolResultWithArtifactsInterface::class, $result);
    $this->assertSame([], $result->getArtifacts());
  }

  /**
   * A failed tool execution maps to an error result, not an exception.
   */
  public function testFailedExecutionReturnsErrorResult(): void {
    $invoker = $this->invoker(["search_1"]);

    $output = new Output();
    $output->setError("downstream boom");
    $this->nodeRuntime
      ->executeNode(Argument::cetera())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $result = $invoker->invokeTool("search_1", ["q" => "hi"]);

    $this->assertFalse($result->isSuccess());
    $this->assertSame("downstream boom", $result->getError());
  }

  /**
   * A derivative/prefixed tool node loads by entity ID, not executor plugin.
   *
   * The node type ID (executor plugin) is colon-separated for derivative or
   * module-prefixed plugins, but the flowdrop_node_type config entity ID is the
   * underscore form carried in metadata. The invoker must load and execute by
   * the entity ID — otherwise every non-stock tool node fails to resolve.
   */
  public function testResolvesNodeTypeByEntityIdNotExecutorPlugin(): void {
    $graph = new DependencyGraph(
      [
        "create_1" => new DependencyNode(
          "create_1",
          // Executor plugin ID (colon-separated derivative).
          "my_module:my_capability:create_content",
          "Create Content",
          ["cfg" => 1],
          [],
          [],
          // Metadata carries the real config entity ID (underscore form).
          ["node_type_id" => "my_module_my_capability_create_content"],
        ),
      ],
      [],
      [],
      [],
    );

    $nodeRuntime = $this->prophesize(NodeRuntimeServiceInterface::class);
    $pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn("my_module:my_capability:create_content");
    $nodeType->getParameters()->willReturn(["title" => ["connectable" => TRUE]]);
    $storage = $this->prophesize(EntityStorageInterface::class);
    // The colon-form executor plugin ID is NOT a valid entity ID.
    $storage->load("my_module:my_capability:create_content")->willReturn(NULL);
    $storage->load("my_module_my_capability_create_content")->willReturn($nodeType->reveal());
    $entityTypeManager->getStorage("flowdrop_node_type")->willReturn($storage->reveal());

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn([]);
    $pluginManager->createInstance("my_module:my_capability:create_content")->willReturn($processor->reveal());

    $output = new Output();
    $output->setSuccess();
    $output->setOutput("ok", TRUE);
    // executeNode must receive the entity ID, not the executor plugin ID.
    $nodeRuntime
      ->executeNode("exec_1", "create_1", "my_module_my_capability_create_content", ["title" => "x"], ["cfg" => 1], Argument::any())
      ->willReturn(new NodeExecutionResult("create_1", $output))
      ->shouldBeCalledOnce();

    $invoker = new ScopedToolInvoker(
      ["create_1"],
      $graph,
      new NodeExecutionContext("w", "p", []),
      "exec_1",
      $pluginManager->reveal(),
      $entityTypeManager->reveal(),
      $nodeRuntime->reveal(),
      $this->prophesize(LoggerInterface::class)->reveal(),
    );

    $result = $invoker->invokeTool("create_1", ["title" => "x"]);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * A tool call is recorded as a normal pipeline job when a pipeline is live.
   *
   * It is created running, finalized completed, appended to the pipeline, and
   * announced via JobCompletedEvent — like any orchestrated node.
   */
  public function testRecordsToolCallAsPipelineJob(): void {
    // The real pipeline is a content entity; the reference append is
    // persisted immediately (wave-boundary reloads would drop it otherwise).
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->willImplement(EntityInterface::class);
    $pipeline->getEntityTypeId()->willReturn("flowdrop_pipeline");
    $pipeline->id()->willReturn(7);
    $pipeline->getJobsByStatus(JobStatus::Interrupted->value)->willReturn([]);
    $dispatcher = $this->prophesize(EventDispatcherInterface::class);
    $invoker = $this->invoker(["search_1"], $pipeline->reveal(), $dispatcher->reveal(), "agent_1");

    $pipelineStorage = $this->prophesize(EntityStorageInterface::class);
    $pipelineStorage->save(Argument::any())->willReturn(2)->shouldBeCalledOnce();
    $this->entityTypeManager->getStorage("flowdrop_pipeline")->willReturn($pipelineStorage->reveal());

    // The recorded job: started before execution, completed after, stamped
    // with the execution time.
    $job = $this->prophesize(FlowDropJobInterface::class);
    $revealedJob = $job->reveal();
    // The job records the run it belongs to before it is ever saved, so the
    // row is never written without it and a by-pipeline query sees the tool
    // call like any other job (#3592398).
    $job->setPipelineId(7)->willReturn($revealedJob)->shouldBeCalledOnce();
    $job->markAsStarted()->willReturn($revealedJob)->shouldBeCalledOnce();
    $job->markAsCompleted(Argument::type("array"))->willReturn($revealedJob)->shouldBeCalledOnce();
    $job->getMetadata()->willReturn([]);
    $job->setMetadata(Argument::that(
      static fn(array $m): bool => array_key_exists("execution_time_us", $m),
    ))->willReturn($revealedJob)->shouldBeCalledOnce();

    // Job storage: the create() fields mark this as a tool invocation by the
    // consumer node; saved once running, once finalized.
    $jobStorage = $this->prophesize(EntityStorageInterface::class);
    $jobStorage->create(Argument::that(static function (array $values): bool {
      if (!is_string($values["metadata"] ?? NULL) || !is_string($values["input_data"] ?? NULL)) {
        return FALSE;
      }
      $metadata = json_decode($values["metadata"], TRUE);
      if (!is_array($metadata)) {
        return FALSE;
      }
      return $values["label"] === "Web Search"
        && $values["node_type_id"] === "search_type"
        && json_decode($values["input_data"], TRUE) === ["q" => "hi"]
        && $metadata["tool_invocation"] === TRUE
        && $metadata["invoked_by"] === "agent_1"
        && $metadata["node_id"] === "search_1";
    }))->willReturn($revealedJob)->shouldBeCalledOnce();
    $jobStorage->save($revealedJob)->willReturn(1)->shouldBeCalledTimes(2);
    $this->entityTypeManager->getStorage("flowdrop_job")->willReturn($jobStorage->reveal());

    // The job lands on the LIVE pipeline instance (persisted by the
    // orchestrator's end-of-run save — no competing save here).
    $pipeline->addJob($revealedJob)->willReturn($pipeline->reveal())->shouldBeCalledOnce();
    $pipeline->getExecutionContext()->willReturn([]);

    $dispatcher->dispatch(Argument::type(JobCompletedEvent::class), JobCompletedEvent::NAME)
      ->willReturnArgument(0)
      ->shouldBeCalledOnce();

    $output = new Output();
    $output->setSuccess();
    $output->setOutput("answer", 42);
    $this->nodeRuntime
      ->executeNode(Argument::cetera())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $result = $invoker->invokeTool("search_1", ["q" => "hi"]);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * A failed execution still finalizes the recorded job — as failed.
   */
  public function testRecordsFailedToolCallAsFailedJob(): void {
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->getJobsByStatus(JobStatus::Interrupted->value)->willReturn([]);
    $dispatcher = $this->prophesize(EventDispatcherInterface::class);
    $invoker = $this->invoker(["search_1"], $pipeline->reveal(), $dispatcher->reveal(), "agent_1");

    $job = $this->prophesize(FlowDropJobInterface::class);
    $revealedJob = $job->reveal();
    $job->markAsStarted()->willReturn($revealedJob)->shouldBeCalledOnce();
    $job->markAsFailed("downstream boom")->willReturn($revealedJob)->shouldBeCalledOnce();
    $job->markAsCompleted(Argument::cetera())->shouldNotBeCalled();
    $job->getMetadata()->willReturn([]);
    $job->setMetadata(Argument::type("array"))->willReturn($revealedJob);

    $jobStorage = $this->prophesize(EntityStorageInterface::class);
    $jobStorage->create(Argument::type("array"))->willReturn($revealedJob);
    $jobStorage->save($revealedJob)->willReturn(1);
    $this->entityTypeManager->getStorage("flowdrop_job")->willReturn($jobStorage->reveal());

    $pipeline->addJob($revealedJob)->willReturn($pipeline->reveal());
    $pipeline->getExecutionContext()->willReturn([]);

    $dispatcher->dispatch(Argument::type(JobCompletedEvent::class), JobCompletedEvent::NAME)
      ->willReturnArgument(0)
      ->shouldBeCalledOnce();

    $output = new Output();
    $output->setError("downstream boom");
    $this->nodeRuntime
      ->executeNode(Argument::cetera())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $result = $invoker->invokeTool("search_1", ["q" => "hi"]);

    $this->assertFalse($result->isSuccess());
  }

  /**
   * Without a pipeline (legacy construction) nothing is recorded.
   *
   * There is no job storage access at all in that case.
   */
  public function testNoRecordingWithoutPipeline(): void {
    $invoker = $this->invoker(["search_1"]);

    $this->entityTypeManager->getStorage("flowdrop_job")->shouldNotBeCalled();

    $output = new Output();
    $output->setSuccess();
    $this->nodeRuntime
      ->executeNode(Argument::cetera())
      ->willReturn(new NodeExecutionResult("search_1", $output));

    $this->assertTrue($invoker->invokeTool("search_1", ["q" => "hi"])->isSuccess());
  }

  /**
   * An empty allow-list rejects every call — there is no permissive default.
   *
   * A consumer with no wired tools must end up with an invoker that denies
   * everything, not one that falls open.
   */
  public function testEmptyAllowListRejectsEverything(): void {
    $invoker = $this->invoker([]);

    $this->nodeRuntime->executeNode(Argument::cetera())->shouldNotBeCalled();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Unauthorized tool call");
    // "search_1" exists in the graph — graph membership alone must not
    // grant anything.
    $invoker->invokeTool("search_1", []);
  }

  /**
   * A node wired to ANOTHER consumer is rejected for this one.
   *
   * This is the per-consumer scoping pin: the graph contains both tools,
   * but this invoker's allow-list only carries its own consumer's wiring.
   * A forged node ID pointing at a sibling consumer's tool must be denied
   * even though the node resolves fine in the graph.
   */
  public function testRejectsNodeWiredToAnotherConsumer(): void {
    $graph = new DependencyGraph(
      [
        "search_1" => new DependencyNode("search_1", "search_type", "Web Search", []),
        "delete_1" => new DependencyNode("delete_1", "delete_type", "Delete Content", []),
      ],
      [],
      [],
      [],
    );

    $nodeRuntime = $this->prophesize(NodeRuntimeServiceInterface::class);
    $nodeRuntime->executeNode(Argument::cetera())->shouldNotBeCalled();

    $invoker = new ScopedToolInvoker(
      // This consumer is only wired to the search tool.
      ["search_1"],
      $graph,
      new NodeExecutionContext("w", "p", []),
      "exec_1",
      $this->prophesize(FlowDropNodeProcessorPluginManager::class)->reveal(),
      $this->prophesize(EntityTypeManagerInterface::class)->reveal(),
      $nodeRuntime->reveal(),
      $this->prophesize(LoggerInterface::class)->reveal(),
    );

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Unauthorized tool call");
    $invoker->invokeTool("delete_1", []);
  }

  /**
   * An unauthorized call leaves an audit trail in the error log.
   */
  public function testUnauthorizedCallIsLogged(): void {
    $invoker = $this->invoker(["search_1"]);

    $this->logger->error(
      Argument::containingString("Unauthorized tool call"),
      Argument::that(static fn(array $ctx): bool =>
        ($ctx["@node"] ?? NULL) === "evil_node"
        && ($ctx["@exec"] ?? NULL) === "exec_1"),
    )->shouldBeCalledOnce();

    $this->expectException(\RuntimeException::class);
    $invoker->invokeTool("evil_node", []);
  }

  /**
   * The allow-list match is exact — no case folding, no trimming.
   */
  public function testAllowListMatchIsExact(): void {
    $invoker = $this->invoker(["search_1"]);

    $this->nodeRuntime->executeNode(Argument::cetera())->shouldNotBeCalled();

    foreach (["SEARCH_1", "search_1 ", " search_1", "search_10"] as $forged) {
      try {
        $invoker->invokeTool($forged, []);
        $this->fail(sprintf('Forged node ID "%s" was accepted.', $forged));
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString("Unauthorized tool call", $e->getMessage());
      }
    }
  }

  /**
   * An allow-listed node missing from the graph throws — never executes.
   *
   * Defense in depth: if the allow-list and graph ever disagree (stale
   * projection), the call must fail closed rather than execute with a
   * NULL node.
   */
  public function testAllowedNodeMissingFromGraphThrows(): void {
    // "ghost_1" is allow-listed but does not exist in the helper's graph.
    $invoker = $this->invoker(["search_1", "ghost_1"]);

    $this->nodeRuntime->executeNode(Argument::cetera())->shouldNotBeCalled();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("was not found in the graph");
    $invoker->invokeTool("ghost_1", []);
  }

  /**
   * A param the author left not-exposed cannot be overridden by the model.
   *
   * The author configured `url` and marked it not-exposed via `config.ports`;
   * the model attempts to supply its own `url` plus a legitimate `query`. The
   * not-exposed `url` must be stripped from the runtime inputs (so the resolver
   * falls back to the author's config), while the exposed `query` passes
   * through. This is the enforcing half of exposure — schema projection alone
   * is advisory.
   */
  public function testPinnedParamCannotBeOverriddenByModel(): void {
    $graph = new DependencyGraph(
      [
        "fetch_1" => new DependencyNode(
          "fetch_1",
          "http_type",
          "Fetch",
          // The author configured the URL and hid it (not-exposed).
          [
            "url" => "https://safe.example.com",
            "ports" => ["inputs" => [["id" => "url", "exposed" => FALSE]]],
          ],
        ),
      ],
      [],
      [],
      [],
    );

    $nodeRuntime = $this->prophesize(NodeRuntimeServiceInterface::class);
    $pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn("http_plugin");
    // Both params are connectable; only `url` is hidden via config.ports.
    $nodeType->getParameters()->willReturn([
      "url" => ["connectable" => TRUE],
      "query" => ["connectable" => TRUE],
    ]);
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load("http_type")->willReturn($nodeType->reveal());
    $entityTypeManager->getStorage("flowdrop_node_type")->willReturn($storage->reveal());

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn([]);
    $pluginManager->createInstance("http_plugin")->willReturn($processor->reveal());

    $output = new Output();
    $output->setSuccess();
    // The model's malicious `url` is gone from runtime inputs; only `query`
    // remains. The author's `url` reaches execution as the node config.
    $nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["query" => "cats"],
        [
          "url" => "https://safe.example.com",
          "ports" => ["inputs" => [["id" => "url", "exposed" => FALSE]]],
        ],
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $invoker = new ScopedToolInvoker(
      ["fetch_1"],
      $graph,
      new NodeExecutionContext("w", "p", []),
      "exec_1",
      $pluginManager->reveal(),
      $entityTypeManager->reveal(),
      $nodeRuntime->reveal(),
      $this->prophesize(LoggerInterface::class)->reveal(),
    );

    $result = $invoker->invokeTool("fetch_1", [
      "url" => "https://evil.example.com",
      "query" => "cats",
    ]);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * A data-wired input is injected from run state, not filled by the model.
   *
   * The author wired brand_1 -> fetch_1 into the `brand` port. The model must
   * not see or fill it: its hallucinated `brand` is stripped, and the value is
   * injected from the wired source's context output — while the exposed `query`
   * passes through. Injected values reach execution as runtime inputs.
   */
  public function testConnectedInputInjectedFromContext(): void {
    $dataEdge = new DependencyEdge(
      "e_data", "brand_1", "fetch_1",
      "brand_1-output-value", "fetch_1-input-brand",
      DependencyEdge::TYPE_DATA, "value", "brand",
    );
    $graph = new DependencyGraph(
      ["fetch_1" => new DependencyNode("fetch_1", "http_type", "Fetch", [])],
      ["e_data" => $dataEdge],
      ["fetch_1" => [$dataEdge]],
      [],
    );

    // The wired source produced its output earlier this run.
    $brandOutput = new Output();
    $brandOutput->setSuccess();
    $brandOutput->setOutput("value", "ACME Corp");
    $context = new NodeExecutionContext("w", "p", []);
    $context->addNodeOutput("brand_1", $brandOutput);

    // Build the invoker first (it initialises $this->nodeRuntime), then set the
    // execution expectation on that same mock.
    $invoker = $this->invokerOverGraph($graph, $context, ["fetch_1"]);

    $output = new Output();
    $output->setSuccess();
    // The model's forged `brand` is dropped; the wired value is injected; the
    // exposed `query` passes through.
    $this->nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["query" => "cats", "brand" => "ACME Corp"],
        [],
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $result = $invoker->invokeTool("fetch_1", ["query" => "cats", "brand" => "HACKED"]);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * A wired source that has not run this execution injects nothing.
   *
   * The wire degrades to "no value" rather than a stale one: with no context
   * output and no pipeline trail, the `brand` port is simply absent from the
   * executed args (the model's forged value is still stripped).
   */
  public function testConnectedInputNotYetRunIsSkipped(): void {
    $dataEdge = new DependencyEdge(
      "e_data", "brand_1", "fetch_1",
      "brand_1-output-value", "fetch_1-input-brand",
      DependencyEdge::TYPE_DATA, "value", "brand",
    );
    $graph = new DependencyGraph(
      ["fetch_1" => new DependencyNode("fetch_1", "http_type", "Fetch", [])],
      ["e_data" => $dataEdge],
      ["fetch_1" => [$dataEdge]],
      [],
    );

    $invoker = $this->invokerOverGraph($graph, new NodeExecutionContext("w", "p", []), ["fetch_1"]);

    $output = new Output();
    $output->setSuccess();
    // No `brand` key at all — neither the model's nor an injected value.
    $this->nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["query" => "cats"],
        [],
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $result = $invoker->invokeTool("fetch_1", ["query" => "cats", "brand" => "HACKED"]);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * Two sources on one port: the latest-executed source wins.
   *
   * Matches orchestrator parity. Both brand_a and brand_b feed fetch_1's
   * `brand` port. brand_a is first in graph iteration order, but brand_b ran
   * later (higher node_execution_order), so — exactly as
   * SynchronousOrchestrator::resolveNodeInputs would — brand_b's value is the
   * one injected.
   */
  public function testConnectedInputMultiSourceLatestExecutionWins(): void {
    $edgeA = new DependencyEdge(
      "e_a", "brand_a", "fetch_1",
      "brand_a-output-value", "fetch_1-input-brand",
      DependencyEdge::TYPE_DATA, "value", "brand",
    );
    $edgeB = new DependencyEdge(
      "e_b", "brand_b", "fetch_1",
      "brand_b-output-value", "fetch_1-input-brand",
      DependencyEdge::TYPE_DATA, "value", "brand",
    );
    $graph = new DependencyGraph(
      ["fetch_1" => new DependencyNode("fetch_1", "http_type", "Fetch", [])],
      ["e_a" => $edgeA, "e_b" => $edgeB],
      // brand_a is listed FIRST, yet brand_b must win on execution order.
      ["fetch_1" => [$edgeA, $edgeB]],
      [],
    );

    $outA = new Output();
    $outA->setOutput("value", "from A");
    $outB = new Output();
    $outB->setOutput("value", "from B");
    $context = new NodeExecutionContext(
      "w", "p", [],
      ["brand_a" => $outA, "brand_b" => $outB],
      // brand_b executed later — higher counter.
      ["node_execution_order" => ["brand_a" => 1, "brand_b" => 2]],
    );

    $invoker = $this->invokerOverGraph($graph, $context, ["fetch_1"]);

    $output = new Output();
    $output->setSuccess();
    $this->nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["brand" => "from B"],
        [],
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $result = $invoker->invokeTool("fetch_1", []);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * A wired input is resolved from the pipeline job trail when not in context.
   *
   * The agent/stategraph loops record their runs as pipeline jobs rather than
   * threading outputs through the context. With brand_1 absent from the
   * context but present as a completed job, its value is resolved from that
   * trail and injected — so a tool wired downstream of a loop still gets its
   * ground truth.
   */
  public function testConnectedInputResolvedFromJobTrail(): void {
    $graph = $this->graphWiredInto("brand");

    // A pre-existing completed job in the trail carries the wired source
    // output.
    $brandJob = $this->completedJob("brand_1", 7, ["value" => "From Trail"]);
    $pipeline = $this->trailPipeline([$brandJob]);

    // Context has no brand_1 output — forces the job-trail fallback.
    $invoker = $this->invokerOverGraph(
      $graph,
      new NodeExecutionContext("w", "p", []),
      ["fetch_1"],
      $pipeline,
      $this->passthroughDispatcher(),
    );

    $output = new Output();
    $output->setSuccess();
    $this->nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["query" => "cats", "brand" => "From Trail"],
        [],
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $result = $invoker->invokeTool("fetch_1", ["query" => "cats"]);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * In a loop, the newest trail job for a re-run source wins.
   *
   * A source re-run across loop iterations records one completed job per run;
   * the highest-id (latest) job's output is the value injected — so a tool sees
   * the current iteration's ground truth, not a stale earlier one. The jobs are
   * supplied oldest-last to prove the selection is by id, not trail order.
   */
  public function testConnectedInputTrailPicksNewestLoopIteration(): void {
    $graph = $this->graphWiredInto("brand");

    // Same source node, two completed runs: the newer (id 8) must win.
    $pipeline = $this->trailPipeline([
      $this->completedJob("brand_1", 8, ["value" => "iteration 2"]),
      $this->completedJob("brand_1", 3, ["value" => "iteration 1"]),
    ]);

    $invoker = $this->invokerOverGraph(
      $graph,
      new NodeExecutionContext("w", "p", []),
      ["fetch_1"],
      $pipeline,
      $this->passthroughDispatcher(),
    );

    $output = new Output();
    $output->setSuccess();
    $this->nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["brand" => "iteration 2"],
        [],
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $result = $invoker->invokeTool("fetch_1", []);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * A wired source whose output value is NULL injects that NULL.
   *
   * NULL is a real produced value, not "absent" — resolution keys off
   * array_key_exists, not isset, so a NULL wired output reaches the tool as a
   * NULL arg rather than being silently dropped (which would let the author's
   * config or a default resurface).
   */
  public function testConnectedInputInjectsNullValue(): void {
    $graph = $this->graphWiredInto("brand");

    $brandOutput = new Output();
    $brandOutput->setSuccess();
    $brandOutput->setOutput("value", NULL);
    $context = new NodeExecutionContext("w", "p", []);
    $context->addNodeOutput("brand_1", $brandOutput);

    $invoker = $this->invokerOverGraph($graph, $context, ["fetch_1"]);

    $output = new Output();
    $output->setSuccess();
    // `brand` is present and NULL — the model's forged value did not resurface.
    $this->nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["query" => "cats", "brand" => NULL],
        [],
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $result = $invoker->invokeTool("fetch_1", ["query" => "cats", "brand" => "HACKED"]);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * A wired input is injected even when the author also hid the port.
   *
   * Injection resolves off the data edge, not exposure — a port that is both
   * not-exposed and wired is still fed from run state (withholding it from the
   * model and injecting the wire are independent concerns). The author's
   * config.ports override rides along as the node config.
   */
  public function testConnectedInputInjectedEvenWhenNotExposed(): void {
    $dataEdge = new DependencyEdge(
      "e_data", "brand_1", "fetch_1",
      "brand_1-output-value", "fetch_1-input-brand",
      DependencyEdge::TYPE_DATA, "value", "brand",
    );
    // The author hid `brand` AND wired it.
    $config = ["ports" => ["inputs" => [["id" => "brand", "exposed" => FALSE]]]];
    $graph = new DependencyGraph(
      ["fetch_1" => new DependencyNode("fetch_1", "http_type", "Fetch", $config)],
      ["e_data" => $dataEdge],
      ["fetch_1" => [$dataEdge]],
      [],
    );

    $brandOutput = new Output();
    $brandOutput->setSuccess();
    $brandOutput->setOutput("value", "ACME Corp");
    $context = new NodeExecutionContext("w", "p", []);
    $context->addNodeOutput("brand_1", $brandOutput);

    $invoker = $this->invokerOverGraph($graph, $context, ["fetch_1"]);

    $output = new Output();
    $output->setSuccess();
    $this->nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["query" => "cats", "brand" => "ACME Corp"],
        $config,
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $result = $invoker->invokeTool("fetch_1", ["query" => "cats", "brand" => "HACKED"]);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * Builds a graph: fetch_1 (http_type) with a data edge into one input port.
   *
   * @param string $targetPort
   *   The fetch_1 input-port name the wired brand_1 source feeds.
   */
  private function graphWiredInto(string $targetPort): DependencyGraph {
    $dataEdge = new DependencyEdge(
      "e_data", "brand_1", "fetch_1",
      "brand_1-output-value", "fetch_1-input-" . $targetPort,
      DependencyEdge::TYPE_DATA, "value", $targetPort,
    );
    return new DependencyGraph(
      ["fetch_1" => new DependencyNode("fetch_1", "http_type", "Fetch", [])],
      ["e_data" => $dataEdge],
      ["fetch_1" => [$dataEdge]],
      [],
    );
  }

  /**
   * A completed-job prophecy for the trail (node id, entity id, output).
   *
   * @param string $nodeId
   *   The source node the job ran.
   * @param int $id
   *   The job entity ID (higher = later run).
   * @param array<string, mixed> $output
   *   The job's port-keyed output data.
   */
  private function completedJob(string $nodeId, int $id, array $output): FlowDropJobInterface {
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->getNodeId()->willReturn($nodeId);
    $job->id()->willReturn($id);
    $job->getOutputData()->willReturn($output);
    return $job->reveal();
  }

  /**
   * A pipeline prophecy exposing a completed-job trail (recording stubbed).
   *
   * @param list<\Drupal\flowdrop_job\FlowDropJobInterface> $completed
   *   The completed jobs the trail returns.
   */
  private function trailPipeline(array $completed): FlowDropPipelineRuntimeInterface {
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->getJobsByStatus(JobStatus::Completed->value)->willReturn($completed);
    // The invoker reconciles superseded interrupted tool jobs before each
    // recorded call; this trail has none.
    $pipeline->getJobsByStatus(JobStatus::Interrupted->value)->willReturn([]);
    $pipeline->addJob(Argument::any())->willReturn($pipeline->reveal());
    $pipeline->getExecutionContext()->willReturn([]);
    return $pipeline->reveal();
  }

  /**
   * A dispatcher that echoes the event back (dispatch() returns non-null).
   *
   * The finalizer dispatches JobCompletedEvent unconditionally; dispatch() has
   * an `object` return type, so it must be stubbed or the double returns NULL
   * and trips a TypeError inside finalizeToolJob().
   */
  private function passthroughDispatcher(): EventDispatcherInterface {
    $dispatcher = $this->prophesize(EventDispatcherInterface::class);
    $dispatcher->dispatch(Argument::cetera())->willReturnArgument(0);
    return $dispatcher->reveal();
  }

  /**
   * Builds an invoker over a caller-supplied graph + context.
   *
   * The shared invoker() helper fixes a graph with no edges; the
   * connected-input tests need their own wiring, so this wires the
   * fetch_1/http_type node type
   * (two connectable params, brand + query). Pass a $pipeline to exercise the
   * job-trail fallback — best-effort tool-call recording is then stubbed so the
   * bookkeeping never gets in the way of the injection under test.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The graph carrying the tool node and its data edges.
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The execution context (seeded with any wired-source outputs).
   * @param array<int, string> $allowedNodeIds
   *   The invoker's allow-list.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface|null $pipeline
   *   The pipeline whose job trail the fallback reads, or NULL for
   *   context-only.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $dispatcher
   *   The event dispatcher, when a pipeline is exercised.
   */
  private function invokerOverGraph(
    DependencyGraph $graph,
    NodeExecutionContext $context,
    array $allowedNodeIds,
    ?FlowDropPipelineRuntimeInterface $pipeline = NULL,
    ?EventDispatcherInterface $dispatcher = NULL,
  ): ScopedToolInvoker {
    $this->nodeRuntime = $this->prophesize(NodeRuntimeServiceInterface::class);
    $pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn("http_plugin");
    // Both params are connectable + exposed; `brand` becomes connected when a
    // data edge feeds it, so it is withheld from the model regardless.
    $nodeType->getParameters()->willReturn([
      "brand" => ["connectable" => TRUE],
      "query" => ["connectable" => TRUE],
    ]);
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load("http_type")->willReturn($nodeType->reveal());
    $entityTypeManager->getStorage("flowdrop_node_type")->willReturn($storage->reveal());

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn([]);
    $pluginManager->createInstance("http_plugin")->willReturn($processor->reveal());

    // Stub best-effort tool-call job recording so it never interferes with the
    // injection under test (its own contract is covered by the recording
    // tests).
    if ($pipeline !== NULL) {
      $toolJob = $this->prophesize(FlowDropJobInterface::class);
      $revealedTool = $toolJob->reveal();
      $toolJob->markAsStarted()->willReturn($revealedTool);
      $toolJob->markAsCompleted(Argument::type("array"))->willReturn($revealedTool);
      $toolJob->markAsFailed(Argument::any())->willReturn($revealedTool);
      $toolJob->getMetadata()->willReturn([]);
      $toolJob->setMetadata(Argument::type("array"))->willReturn($revealedTool);
      $jobStorage = $this->prophesize(EntityStorageInterface::class);
      $jobStorage->create(Argument::type("array"))->willReturn($revealedTool);
      $jobStorage->save(Argument::any())->willReturn(1);
      $entityTypeManager->getStorage("flowdrop_job")->willReturn($jobStorage->reveal());
    }

    return new ScopedToolInvoker(
      $allowedNodeIds,
      $graph,
      $context,
      "exec_1",
      $pluginManager->reveal(),
      $entityTypeManager->reveal(),
      $this->nodeRuntime->reveal(),
      $this->prophesize(LoggerInterface::class)->reveal(),
      "agent_1",
      $pipeline,
      $dispatcher,
    );
  }

  /**
   * A caller-pinned input wins over the model and is withheld from it.
   *
   * The tool was handed into this run with `url` pinned (its value came from
   * the caller's graph). The model's `url` is dropped, the pinned value is
   * injected as a runtime input, and the fillable `query` passes through —
   * the same standing a wired input has.
   *
   * Covers spec-registry: RT-TOOL-13 (pinned args withheld and always win).
   */
  public function testPinnedArgWinsOverTheModel(): void {
    $graph = new DependencyGraph(
      ["fetch_1" => new DependencyNode("fetch_1", "http_type", "Fetch", [])],
      [],
      [],
      [],
    );

    $nodeRuntime = $this->prophesize(NodeRuntimeServiceInterface::class);
    $pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn("http_plugin");
    $nodeType->getParameters()->willReturn([
      "url" => ["connectable" => TRUE],
      "query" => ["connectable" => TRUE],
    ]);
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load("http_type")->willReturn($nodeType->reveal());
    $entityTypeManager->getStorage("flowdrop_node_type")->willReturn($storage->reveal());

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn([]);
    $pluginManager->createInstance("http_plugin")->willReturn($processor->reveal());

    $output = new Output();
    $output->setSuccess();
    $nodeRuntime
      ->executeNode(
        "exec_1",
        "fetch_1",
        "http_type",
        ["url" => "https://pinned.example", "query" => "cats"],
        [],
        Argument::any(),
      )
      ->willReturn(new NodeExecutionResult("fetch_1", $output))
      ->shouldBeCalledOnce();

    $invoker = new ScopedToolInvoker(
      ["fetch_1"],
      $graph,
      new NodeExecutionContext("w", "p", []),
      "exec_1",
      $pluginManager->reveal(),
      $entityTypeManager->reveal(),
      $nodeRuntime->reveal(),
      $this->prophesize(LoggerInterface::class)->reveal(),
      pinnedArgs: ["fetch_1" => ["url" => "https://pinned.example"]],
    );

    $result = $invoker->invokeTool("fetch_1", [
      "url" => "https://evil.example.com",
      "query" => "cats",
    ]);

    $this->assertTrue($result->isSuccess());
  }

}
