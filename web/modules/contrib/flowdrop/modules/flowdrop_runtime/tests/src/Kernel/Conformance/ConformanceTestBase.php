<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel\Conformance;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\flowdrop_conformance_test\ConformanceStateKeys;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchValidationException;

/**
 * Runs YAML conformance fixtures end-to-end and asserts their expectations.
 *
 * The fixtures — not the prose docs — are the executable truth table for
 * orchestrator/runtime behavior; see tests/fixtures/conformance/README.md
 * for the file schema. This base is deliberately extensible by CONTRIB
 * modules: point fixtureDirectories() at your own fixture directory to pin
 * the topologies your business depends on against the same engine:
 *
 * @code
 * class MyBusinessConformanceTest extends ConformanceTestBase {
 *
 *   protected static $modules = ['my_module'];
 *
 *   protected static function fixtureDirectories(): array {
 *     return [__DIR__ . '/../../fixtures/conformance'];
 *   }
 *
 * }
 * @endcode
 *
 * Fixture `node_types` are materialized as flowdrop_node_type entities
 * backed by the flowdrop_conformance_test stub processors. A type id that
 * already exists as an installed node type is left untouched, so contrib
 * fixtures may mix stub types with their module's REAL node types — the
 * stub-driven `runtime.node_outputs` then only applies to the stub nodes.
 *
 * Assertion semantics:
 * - `expect.launch.refused` short-circuits: the harness asserts the launch
 *   is rejected and goes no further. The rest of the expect block is the
 *   below-the-launcher contract, covered by orchestrator-level tests.
 * - `expect.resolution` asserts VALUES only. The `source` key is
 *   documentation; fixtures encode the source in distinct sentinel values.
 *   `{ absent: true }` inverts a parameter's assertion: the key must NOT
 *   exist in the resolved bag (unknown config keys never reach it).
 * - `expect.skipped_with` pins a node's job as skipped and the CFG-21 cause
 *   it records (`{cause, parameter}`, or `{}` for an ordinary BR-7 skip).
 * - `expect.executed_order` compares completed jobs sorted by their
 *   execution_order metadata when present, falling back to job list order.
 *
 * @api
 */
abstract class ConformanceTestBase extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_conformance_test'];

  /**
   * Directories to glob for `*.yml` conformance fixtures.
   *
   * @return array<int, string>
   *   Absolute directory paths.
   */
  abstract protected static function fixtureDirectories(): array;

  /**
   * Orchestrator settings every fixture in this class runs under.
   *
   * Override in a subclass to replay the same fixtures against another
   * orchestrator — that parity is the point of the suite.
   *
   * @return array<string, mixed>
   *   Settings for createWorkflow(). The base runs the synchronous
   *   pipeline orchestrator (the site default queues for cron, which a
   *   kernel test cannot wait on).
   */
  protected static function orchestratorSettings(): array {
    return ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE];
  }

  /**
   * Data provider: one case per fixture file.
   *
   * @return \Generator<string, array{string}>
   *   Fixture paths keyed by file name.
   */
  public static function conformanceFixtureProvider(): \Generator {
    $found = FALSE;
    foreach (static::fixtureDirectories() as $directory) {
      $files = glob(rtrim($directory, '/') . '/*.yml') ?: [];
      sort($files);
      foreach ($files as $file) {
        $found = TRUE;
        yield basename($file) => [$file];
      }
    }
    if (!$found) {
      throw new \LogicException(static::class . '::fixtureDirectories() matched no fixture files.');
    }
  }

  /**
   * Asserts a refusal by the rule, and on the ports, the fixture names.
   *
   * `expectException` alone would pin only "some validation failed", which is
   * how a fixture declaring `rule: R7` and a specific port came to assert
   * neither: any refusal for any reason passed it. The rule code and the
   * locators are the whole point of a refusal fixture — a graph refused by the
   * wrong rule is a different bug wearing the right exception — so both are
   * asserted here, against the real validator running over the real node types
   * the harness materialized.
   *
   * @param \Drupal\Tests\flowdrop_runtime\Kernel\Conformance\ConformanceFixture $fixture
   *   The fixture under test, for failure messages.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The materialized workflow to launch.
   * @param array<string, mixed> $refusal
   *   The fixture's `expect.launch` block: `rule` names the R-code that must
   *   fire, `rules_absent` the rules that must not, `ports` the locators some
   *   error must point at, and `ports_absent` the locators nothing may.
   */
  protected function assertLaunchRefused(
    ConformanceFixture $fixture,
    WorkflowDefinitionInterface $workflow,
    array $refusal,
  ): void {
    $trail = $fixture->path();
    try {
      $this->launchAndWait($workflow, $fixture->initialData());
    }
    catch (WorkflowLaunchValidationException $e) {
      $errors = $e->getResult()->getErrors();
      $this->assertNotEmpty($errors, "A refusal must carry at least one error. {$trail}");

      $codes = [];
      $messages = [];
      foreach ($errors as $error) {
        $codes[] = (string) $error->getCode();
        // The locator and the message are searched together because rules
        // split the same information between them differently: R8 names the
        // missing node in its message, while R6 names the node in its locator
        // (`node.{id}.config.{key}`) and only the key in its message. A
        // fixture should say which endpoint it means, not which half of the
        // error the rule happened to put it in.
        $messages[] = $error->getParameter() . ' ' . $error->getMessage();
      }

      // `rule` is one rule or a list of them: a graph can be refused by two
      // rules at once (R7's per-endpoint skip, for one, is shown by an edge
      // that R8 and R7 both report), and a list says so instead of leaving
      // one of them unasserted. An entry may also be a full reason code
      // (`R4_NAME_FORMAT`) when the rule has several and the fixture means
      // exactly one: `R4` matches all five of R4's codes, so it cannot tell
      // R4.a from R4.b.
      foreach ((array) ($refusal['rule'] ?? []) as $rule) {
        if (!is_string($rule) || $rule === '') {
          continue;
        }
        // Codes are `R<n>_<REASON>`; the fixture names the rule, not the
        // reason, so a rule matches any of its reasons — but only its own.
        $matched = array_filter(
          $codes,
          static fn (string $code): bool => $code === $rule || str_starts_with($code, $rule . '_'),
        );
        $this->assertNotEmpty(
          $matched,
          sprintf('Expected refusal by %s, got [%s]. %s', $rule, implode(', ', $codes), $trail),
        );
      }

      // `rules_absent` is how a fixture pins a rule that says another rule's
      // checks are *skipped*: asserting the refusal names R9 says nothing
      // about whether R6 also fired, and "R6 stayed quiet" is the whole claim.
      foreach ((array) ($refusal['rules_absent'] ?? []) as $absent) {
        $absent = is_scalar($absent) ? (string) $absent : '';
        $fired = array_filter(
          $codes,
          static fn (string $code): bool => $absent !== ''
            && ($code === $absent || str_starts_with($code, $absent . '_')),
        );
        $this->assertEmpty(
          $fired,
          sprintf('Expected no %s refusal, got [%s]. %s', $absent, implode(', ', $codes), $trail),
        );
      }

      foreach ((array) ($refusal['ports'] ?? []) as $port) {
        $port = is_scalar($port) ? (string) $port : '';
        // Fixtures name a port as `<node>.<port>`; both halves must appear in
        // one error's locator-plus-message.
        [$nodeId, $portName] = array_pad(explode('.', $port, 2), 2, '');
        $named = array_filter(
          $messages,
          static fn (string $message): bool => $nodeId !== ''
            && str_contains($message, $nodeId)
            && ($portName === '' || str_contains($message, $portName)),
        );
        $this->assertNotEmpty(
          $named,
          sprintf('Expected a refusal pointing at "%s", got [%s]. %s', $port, implode(' | ', $messages), $trail),
        );
      }

      // The counterpart to `ports`, and the one that makes a fixture's
      // near-miss cases real: several rules are as much about what they do NOT
      // refuse (bounds skip non-numeric values, an invalid schema pattern is
      // not the author's fault), and asserting only the refusal that fired
      // leaves those halves as prose.
      foreach ((array) ($refusal['ports_absent'] ?? []) as $port) {
        $port = is_scalar($port) ? (string) $port : '';
        [$nodeId, $portName] = array_pad(explode('.', $port, 2), 2, '');
        $named = array_filter(
          $messages,
          static fn (string $message): bool => $nodeId !== ''
            && str_contains($message, $nodeId)
            && ($portName === '' || str_contains($message, $portName)),
        );
        $this->assertEmpty(
          $named,
          sprintf('Expected nothing pointing at "%s", got [%s]. %s', $port, implode(' | ', $messages), $trail),
        );
      }
      return;
    }
    $this->fail("Expected the launch to be refused. {$trail}");
  }

  /**
   * Runs one fixture end-to-end and asserts its expect block.
   */
  #[DataProvider('conformanceFixtureProvider')]
  public function testConformance(string $path): void {
    $fixture = ConformanceFixture::fromFile($path);

    $this->registerFixtureNodeTypes($fixture);
    $workflow = $this->createWorkflow(
      $fixture->workflowId(),
      $this->buildNodes($fixture),
      $this->buildEdges($fixture),
      static::orchestratorSettings(),
    );
    $this->applyExposureEntries($fixture, $workflow);

    $refusal = $fixture->expectedLaunchRefusal();
    if ($refusal !== NULL) {
      $this->assertLaunchRefused($fixture, $workflow, $refusal);
      return;
    }

    $expect = $fixture->expect();
    if (($expect['error'] ?? NULL) !== NULL) {
      $this->assertFailure($fixture, $workflow);
      return;
    }

    $result = $this->launchAndWait($workflow, $fixture->initialData());
    $pipeline = $this->loadPipeline($result->pipelineId);
    $trail = $fixture->path() . ' — ' . $this->jobTrail($pipeline);

    if (isset($expect['status'])) {
      $this->assertSame($expect['status'], $result->status, $trail);
    }
    foreach ((array) ($expect['executed'] ?? []) as $nodeId) {
      $nodeId = is_scalar($nodeId) ? (string) $nodeId : '';
      $this->assertTrue($this->nodeExecuted($pipeline, $nodeId), "Expected '{$nodeId}' to execute. {$trail}");
    }
    foreach ((array) ($expect['skipped'] ?? []) as $nodeId) {
      $nodeId = is_scalar($nodeId) ? (string) $nodeId : '';
      $this->assertFalse($this->nodeExecuted($pipeline, $nodeId), "Expected '{$nodeId}' to be skipped. {$trail}");
    }
    foreach ((array) ($expect['skipped_with'] ?? []) as $nodeId => $skip) {
      $this->assertSkippedWith($pipeline, (string) $nodeId, (array) $skip, $trail);
    }
    if (($expect['executed_order'] ?? []) !== []) {
      $this->assertSame(
        array_values(array_map(
          static fn ($nodeId): string => is_scalar($nodeId) ? (string) $nodeId : '',
          (array) ($expect['executed_order'] ?? []),
        )),
        $this->completedNodeOrder($pipeline),
        "Execution order mismatch. {$trail}",
      );
    }
    foreach ((array) ($expect['resolution'] ?? []) as $nodeId => $parameters) {
      $resolved = $this->resolvedParameters($pipeline, (string) $nodeId);
      foreach ((array) $parameters as $name => $expectation) {
        if (is_array($expectation) && ($expectation['absent'] ?? FALSE)) {
          $this->assertArrayNotHasKey($name, $resolved, "'{$nodeId}.{$name}' must be ABSENT from the resolved bag. {$trail}");
          continue;
        }
        $this->assertArrayHasKey($name, $resolved, "No resolved value for '{$nodeId}.{$name}'. {$trail}");
        $this->assertSame(
          is_array($expectation) ? ($expectation['value'] ?? NULL) : $expectation,
          $resolved[$name],
          "Resolved value mismatch for '{$nodeId}.{$name}'. {$trail}",
        );
      }
    }
    foreach ((array) ($expect['outputs_after_filter'] ?? []) as $nodeId => $filter) {
      $filter = is_array($filter) ? $filter : [];
      $output = $this->jobOutputForNode($pipeline, (string) $nodeId);
      foreach ((array) ($filter['kept'] ?? []) as $port) {
        $port = is_scalar($port) ? (string) $port : '';
        $this->assertArrayHasKey($port, $output, "Output '{$nodeId}.{$port}' should be KEPT. {$trail}");
      }
      foreach ((array) ($filter['stripped'] ?? []) as $port) {
        $port = is_scalar($port) ? (string) $port : '';
        $this->assertArrayNotHasKey($port, $output, "Output '{$nodeId}.{$port}' should be STRIPPED. {$trail}");
      }
    }
  }

  /**
   * Stores the fixture's workflow-level exposure entries, when it declares any.
   *
   * The launcher validates the stored definition including its input and
   * output exposure entries (R4, R10), so a fixture that declares
   * `workflow.input_ports` / `workflow.output_ports` has them written to the
   * entity before launch. A fixture that declares neither is left untouched.
   */
  protected function applyExposureEntries(ConformanceFixture $fixture, WorkflowDefinitionInterface $workflow): void {
    $inputs = $fixture->inputPorts();
    $outputs = $fixture->outputPorts();
    if ($inputs === [] && $outputs === []) {
      return;
    }
    // The entries are handed over exactly as the fixture wrote them, shape
    // violations included: a missing `name` is what R4.a's fixture is about,
    // so the entry shape the setters declare is the thing under test.
    // @phpstan-ignore argument.type, argument.type
    $workflow->setInputPorts($inputs)->setOutputPorts($outputs)->save();
  }

  /**
   * Writes the fixture types to state and materializes node type entities.
   */
  protected function registerFixtureNodeTypes(ConformanceFixture $fixture): void {
    $injected = [
      ConformanceStateKeys::OUTPUTS_PARAM => [
        'type' => 'object',
        'description' => 'Harness-injected stub outputs',
      ],
      ConformanceStateKeys::ACTIVE_OUTPUTS_PARAM => [
        'type' => 'array',
        'description' => 'Harness-injected active branches',
      ],
    ];
    $injectedFlags = [
      ConformanceStateKeys::OUTPUTS_PARAM => ['configurable' => TRUE, 'connectable' => FALSE],
      ConformanceStateKeys::ACTIVE_OUTPUTS_PARAM => ['configurable' => TRUE, 'connectable' => FALSE],
    ];

    $stateTypes = [];
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type');
    foreach ($fixture->nodeTypes() as $typeId => $declaration) {
      if ($storage->load($typeId) !== NULL) {
        // A real installed node type wins; contrib fixtures mix them in.
        continue;
      }
      $stateTypes[$typeId] = [
        'parameter_schema' => $declaration['parameter_schema'] + $injected,
        'outputs' => $declaration['outputs'],
        'branching' => $declaration['branching'],
      ];
      $basePlugin = $declaration['branching'] ? 'conformance_branching_stub' : 'conformance_stub';
      $storage->create([
        'id' => $typeId,
        'label' => 'Conformance: ' . $typeId,
        'description' => 'Materialized from ' . basename($fixture->path()),
        'category' => 'helpers',
        'plugin_version' => '1.0.0',
        'enabled' => TRUE,
        'parameters' => $declaration['parameters'] + $injectedFlags,
        'outputs' => $declaration['outputs'],
        'executor_plugin' => "flowdrop_conformance_test:{$basePlugin}:{$typeId}",
        'visual_type' => 'default',
        'supported_visual_types' => ['default'],
      ])->save();
    }

    $this->container->get('state')->set(ConformanceStateKeys::TYPES, $stateTypes);
    $this->container->get('flowdrop.node_processor_plugin_manager')->clearCachedDefinitions();
  }

  /**
   * Builds workflow node definitions with the stub behavior injected.
   *
   * @return array<int, array<string, mixed>>
   *   The workflow node definitions.
   */
  protected function buildNodes(ConformanceFixture $fixture): array {
    $types = $fixture->nodeTypes();
    $nodes = [];
    foreach ($fixture->nodes() as $node) {
      $nodeId = is_scalar($node['id'] ?? NULL) ? (string) $node['id'] : '';
      $typeId = is_scalar($node['type'] ?? NULL) ? (string) $node['type'] : '';
      $nodeData = is_array($node['data'] ?? NULL) ? $node['data'] : [];
      $config = [];
      foreach ((array) ($nodeData['config'] ?? []) as $key => $value) {
        $config[(string) $key] = $value;
      }
      // Stub types get their behavior through ordinary config; real node
      // types (not declared by the fixture) are passed through untouched.
      if (isset($types[$typeId])) {
        $config[ConformanceStateKeys::OUTPUTS_PARAM] = $fixture->nodeOutputs($nodeId);
        if ($types[$typeId]['branching']) {
          $config[ConformanceStateKeys::ACTIVE_OUTPUTS_PARAM] = $fixture->activeOutputs($nodeId);
        }
      }
      $nodes[] = $this->node($nodeId, $typeId, $config, ['name' => $typeId . ': ' . $nodeId]);
    }
    return $nodes;
  }

  /**
   * Builds workflow edge definitions from the fixture.
   *
   * @return array<int, array<string, mixed>>
   *   The workflow edge definitions.
   */
  protected function buildEdges(ConformanceFixture $fixture): array {
    $edges = [];
    foreach ($fixture->edges() as $index => $edge) {
      $edges[] = $edge + ['id' => 'edge_' . $index];
    }
    return $edges;
  }

  /**
   * Asserts the failing-fixture contract (expect.error).
   */
  protected function assertFailure(ConformanceFixture $fixture, WorkflowDefinitionInterface $workflow): void {
    $expect = $fixture->expect();
    $error = (array) $expect['error'];
    $result = $this->launchAndWait($workflow, $fixture->initialData());
    $pipeline = $this->loadPipeline($result->pipelineId);
    $trail = $fixture->path() . ' — ' . $this->jobTrail($pipeline);

    if (isset($expect['status'])) {
      $this->assertSame($expect['status'], $result->status, $trail);
    }
    if (isset($error['parameter'])) {
      $parameter = is_scalar($error['parameter']) ? (string) $error['parameter'] : '';
      $messages = [];
      foreach ($pipeline->getJobs() as $job) {
        $messages[] = (string) $job->getErrorMessage();
      }
      $this->assertTrue(
        str_contains(implode(' ', $messages), $parameter),
        "No job error names parameter '{$parameter}'. {$trail}",
      );
    }
  }

  /**
   * Asserts a node's job was skipped, with the cause the fixture names.
   *
   * `expect.skipped` only says a node did not complete; a failed job passes
   * it too. This pins the job's status as skipped and the CFG-21 cause the
   * job records: `{cause, parameter}` for a node skipped for want of an
   * input, `{}` for an ordinary BR-7 skip, which records none.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param string $nodeId
   *   The node ID.
   * @param array<mixed> $skip
   *   The fixture's expectation: optional `cause` and `parameter`.
   * @param string $trail
   *   Failure message context.
   */
  protected function assertSkippedWith(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId, array $skip, string $trail): void {
    $found = NULL;
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getNodeId() === $nodeId) {
        $found = $job;
      }
    }
    $this->assertNotNull($found, "No job for '{$nodeId}'. {$trail}");
    $this->assertSame('skipped', $found->getStatus(), "Expected '{$nodeId}' to be SKIPPED. {$trail}");
    $this->assertSame($skip['cause'] ?? NULL, $found->getMetadataValue('skip_reason'), "Skip cause of '{$nodeId}'. {$trail}");
    $this->assertSame($skip['parameter'] ?? NULL, $found->getMetadataValue('skip_parameter'), "Skip parameter of '{$nodeId}'. {$trail}");
  }

  /**
   * Whether the node's job exists and completed.
   */
  protected function nodeExecuted(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId): bool {
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getNodeId() === $nodeId) {
        return $job->getStatus() === 'completed';
      }
    }
    return FALSE;
  }

  /**
   * Completed node ids in execution order.
   *
   * @return array<int, string>
   *   The completed node ids, ordered.
   */
  protected function completedNodeOrder(FlowDropPipelineRuntimeInterface $pipeline): array {
    $completed = [];
    foreach ($pipeline->getJobs() as $index => $job) {
      if ($job->getStatus() !== 'completed') {
        continue;
      }
      $metadata = $job->getMetadata();
      $order = is_numeric($metadata['execution_order'] ?? NULL)
        ? (int) $metadata['execution_order']
        : (int) $index;
      $completed[] = ['node' => $job->getNodeId(), 'order' => $order];
    }
    usort($completed, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
    return array_column($completed, 'node');
  }

  /**
   * The resolved parameter record the stub reported for a node.
   *
   * @return array<string, mixed>
   *   The resolved parameter values keyed by name.
   */
  protected function resolvedParameters(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId): array {
    $output = $this->jobOutputForNode($pipeline, $nodeId);
    $record = $output[ConformanceStateKeys::RESOLVED_OUTPUT] ?? [];
    $resolved = [];
    if (is_array($record)) {
      foreach ($record as $name => $value) {
        $resolved[(string) $name] = $value;
      }
    }
    return $resolved;
  }

}
