<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\GetWorkflowData;
use PHPUnit\Framework\TestCase;

/**
 * Tests the GetWorkflowData node processor.
 *
 * GetWorkflowData has NO throw statements in process(): when the execution
 * context is missing it returns an in-band "not in workflow context" record,
 * and extractDataByPath() wraps PropertyAccess in catch(\Exception),
 * returning NULL on any extraction failure. The error contract is silent
 * in-band degrade, never \RuntimeException.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(GetWorkflowData::class)]
class GetWorkflowDataTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a GetWorkflowData processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\GetWorkflowData
   *   The processor instance.
   */
  private function createProcessor(): GetWorkflowData {
    return new GetWorkflowData([], 'get_workflow_data', ['id' => 'get_workflow_data']);
  }

  /**
   * Builds an ExecutionContextDTO with the given initial data.
   *
   * @param array<string, mixed> $initialData
   *   The initial workflow data.
   *
   * @return \Drupal\flowdrop\DTO\ExecutionContextDTO
   *   The context DTO.
   */
  private function createContext(array $initialData): ExecutionContextDTO {
    return new ExecutionContextDTO(
      initialData: $initialData,
      workflowId: 'wf-1',
      pipelineId: 'pl-1',
      executionId: 'ex-1',
      nodeId: 'node-1',
    );
  }

  // -----------------------------------------------------------------------
  // Missing execution context.
  // -----------------------------------------------------------------------

  /**
   * Tests process() without setExecutionContext() returns an empty record.
   *
   * This is the missing-context path: no exception, an in-band record with
   * exists=FALSE and empty identifiers.
   */
  public function testMissingExecutionContextReturnsEmptyRecord(): void {
    $processor = $this->createProcessor();
    $params = new ParameterBag(['path' => 'user.name']);

    $result = $processor->process($params);

    $this->assertNull($result['data']);
    $this->assertSame('', $result['path']);
    $this->assertFalse($result['exists']);
    $this->assertSame('', $result['workflow_id']);
    $this->assertSame('', $result['pipeline_id']);
    $this->assertSame('', $result['execution_id']);
  }

  // -----------------------------------------------------------------------
  // No path specified: whole initial_data returned.
  // -----------------------------------------------------------------------

  /**
   * Tests an omitted path returns the whole initial_data payload.
   */
  public function testNoPathReturnsAllInitialData(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext(['user' => ['name' => 'Alice']]));

    $result = $processor->process(new ParameterBag([]));

    $this->assertSame(['user' => ['name' => 'Alice']], $result['data']);
    $this->assertSame('', $result['path']);
    $this->assertTrue($result['exists']);
    $this->assertSame(['user' => ['name' => 'Alice']], $result['initial_data']);
    $this->assertSame('wf-1', $result['workflow_id']);
    $this->assertSame('pl-1', $result['pipeline_id']);
    $this->assertSame('ex-1', $result['execution_id']);
  }

  /**
   * Tests exists is TRUE with no path even when initial_data is empty.
   */
  public function testNoPathExistsTrueEvenWhenInitialDataEmpty(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext([]));

    $result = $processor->process(new ParameterBag([]));

    $this->assertSame([], $result['data']);
    $this->assertTrue($result['exists']);
  }

  // -----------------------------------------------------------------------
  // Path extraction: dot notation and bracket notation.
  // -----------------------------------------------------------------------

  /**
   * Tests dot notation extracts a nested value.
   *
   * Covers spec-registry: LANG-17 (the dot->bracket normalization duplicated
   * in GetWorkflowData, currently in agreement with the two service-side
   * copies — this pins the GetWorkflowData side of that agreement).
   */
  public function testDotNotationExtractsNestedValue(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext([
      'user' => ['name' => 'Alice', 'age' => 30],
    ]));

    $result = $processor->process(new ParameterBag(['path' => 'user.name']));

    $this->assertSame('Alice', $result['data']);
    $this->assertSame('user.name', $result['path']);
    $this->assertTrue($result['exists']);
  }

  /**
   * Tests bracket notation extracts a nested value directly.
   *
   * Covers spec-registry: LANG-17 (bracket-notation path passed through
   * as-is by normalizePropertyPath(), same as the service-side copies).
   */
  public function testBracketNotationExtractsNestedValue(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext([
      'items' => [['name' => 'first'], ['name' => 'second']],
    ]));

    $result = $processor->process(new ParameterBag(['path' => '[items][1][name]']));

    $this->assertSame('second', $result['data']);
  }

  /**
   * Tests dot notation into an array index resolves the same as brackets.
   */
  public function testDotNotationArrayIndex(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext([
      'items' => ['a', 'b', 'c'],
    ]));

    $result = $processor->process(new ParameterBag(['path' => 'items.1']));

    $this->assertSame('b', $result['data']);
  }

  // -----------------------------------------------------------------------
  // Missing key / non-existent path.
  // -----------------------------------------------------------------------

  /**
   * Tests a path that does not exist resolves to NULL with exists FALSE.
   */
  public function testMissingPathResolvesToNullNotExists(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext(['user' => ['name' => 'Alice']]));

    $result = $processor->process(new ParameterBag(['path' => 'user.email']));

    $this->assertNull($result['data']);
    $this->assertFalse($result['exists']);
  }

  /**
   * Tests a missing path with a configured default_value substitutes it.
   *
   * Exists becomes TRUE because a default was provided, even though the
   * path itself did not resolve.
   */
  public function testMissingPathWithDefaultValueSubstitutes(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext(['user' => ['name' => 'Alice']]));

    $result = $processor->process(new ParameterBag([
      'path' => 'user.email',
      'default_value' => 'unknown@example.com',
    ]));

    $this->assertSame('unknown@example.com', $result['data']);
    $this->assertTrue($result['exists']);
  }

  /**
   * Tests a malformed path (unresolvable by PropertyAccess) returns NULL.
   *
   * PropertyAccess::isReadable() returning FALSE (or throwing) both collapse
   * to the same NULL/exists=FALSE outcome via the catch(\Exception) guard.
   */
  public function testMalformedPathReturnsNullNotExists(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext(['user' => ['name' => 'Alice']]));

    $result = $processor->process(new ParameterBag(['path' => '[unclosed']));

    $this->assertNull($result['data']);
    $this->assertFalse($result['exists']);
  }

  /**
   * Tests an empty-string path is treated the same as an omitted path.
   *
   * Process() only branches on `!empty($path)`, so an explicit "" behaves
   * identically to not providing "path" at all.
   */
  public function testEmptyStringPathTreatedAsNoPath(): void {
    $processor = $this->createProcessor();
    $processor->setExecutionContext($this->createContext(['a' => 1]));

    $result = $processor->process(new ParameterBag(['path' => '']));

    $this->assertSame(['a' => 1], $result['data']);
    $this->assertTrue($result['exists']);
  }

  // -----------------------------------------------------------------------
  // create() / schema shape.
  // -----------------------------------------------------------------------

  /**
   * Tests the static create() factory builds a working instance.
   */
  public function testCreateFactory(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = GetWorkflowData::create($container, [], 'get_workflow_data', ['id' => 'get_workflow_data']);

    $this->assertInstanceOf(GetWorkflowData::class, $processor);
    $processor->setExecutionContext($this->createContext(['a' => 1]));
    $result = $processor->process(new ParameterBag([]));
    $this->assertSame(['a' => 1], $result['data']);
  }

  /**
   * Tests the parameter schema declares path and default_value.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('path', $properties);
    $this->assertArrayHasKey('default_value', $properties);
    $this->assertSame('', $this->assertArrayPath($schema, 'properties.path.default'));
  }

  /**
   * Tests the output schema declares all seven output keys.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    foreach (['data', 'path', 'exists', 'initial_data', 'workflow_id', 'pipeline_id', 'execution_id'] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
  }

}
