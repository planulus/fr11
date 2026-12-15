<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_chat\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_chat\Plugin\FlowDropNodeProcessor\BuildSystemPrompt;
use Drupal\flowdrop_chat\Service\SystemPromptBuilderInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests the BuildSystemPrompt node processor.
 *
 * BuildSystemPrompt never throws: it normalizes its inputs and delegates the
 * actual prompt assembly to the system prompt builder service.
 * There is no error-edge contract to pin here — the tests instead pin the
 * normalization rules process() applies before delegating.
 *
 * @group flowdrop_chat
 */
#[Group('flowdrop_chat')]
#[CoversClass(BuildSystemPrompt::class)]
class BuildSystemPromptTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a BuildSystemPrompt processor wired to the given builder mock.
   *
   * @param \Drupal\flowdrop_chat\Service\SystemPromptBuilderInterface $builder
   *   The system prompt builder mock.
   *
   * @return \Drupal\flowdrop_chat\Plugin\FlowDropNodeProcessor\BuildSystemPrompt
   *   The processor instance.
   */
  private function createProcessor(SystemPromptBuilderInterface $builder): BuildSystemPrompt {
    return new BuildSystemPrompt([], 'build_system_prompt', ['id' => 'build_system_prompt'], $builder);
  }

  /**
   * Tests the static factory constructs a processor from the container.
   */
  public function testCreateFactoryBuildsWorkingInstance(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->method('buildWithNodeTypesJson')->willReturn('a prompt');

    $container = $this->createMock(ContainerInterface::class);
    $container->method('get')->with('flowdrop_chat.system_prompt_builder')->willReturn($builder);

    $processor = BuildSystemPrompt::create($container, [], 'build_system_prompt', ['id' => 'build_system_prompt']);

    $this->assertInstanceOf(BuildSystemPrompt::class, $processor);
    $result = $processor->process(new ParameterBag([]));
    $this->assertSame('a prompt', $result['system_prompt']);
  }

  /**
   * Tests an array workflow_state is passed through untouched.
   */
  public function testArrayWorkflowStatePassedThrough(): void {
    $state = ['nodes' => [['id' => 'a.1']], 'edges' => []];

    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('buildWithNodeTypesJson')
      ->with($state, '[]', '')
      ->willReturn('built');

    $processor = $this->createProcessor($builder);
    $result = $processor->process(new ParameterBag(['workflow_state' => $state]));

    $this->assertSame('built', $result['system_prompt']);
  }

  /**
   * Tests a string workflow_state is passed through untouched.
   */
  public function testStringWorkflowStatePassedThrough(): void {
    $stateJson = '{"nodes":[],"edges":[]}';

    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('buildWithNodeTypesJson')
      ->with($stateJson, '[]', '');

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag(['workflow_state' => $stateJson]));
  }

  /**
   * Tests a non-array, non-string workflow_state coerces to NULL.
   *
   * The guard `!is_array($workflowState) && !is_string($workflowState)`
   * degrades anything else (int, bool, object) to NULL rather than passing
   * an invalid shape down to the builder.
   */
  public function testNonArrayNonStringWorkflowStateCoercesToNull(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('buildWithNodeTypesJson')
      ->with(NULL, '[]', '');

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag(['workflow_state' => 42]));
  }

  /**
   * Tests a missing workflow_state parameter is passed as NULL.
   */
  public function testMissingWorkflowStateIsNull(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('buildWithNodeTypesJson')
      ->with(NULL, '[]', '');

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag([]));
  }

  /**
   * Tests a provided node_types JSON string is forwarded as-is.
   */
  public function testNodeTypesJsonForwarded(): void {
    $nodeTypesJson = '[{"id":"llm_node"}]';

    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('buildWithNodeTypesJson')
      ->with(NULL, $nodeTypesJson, '');

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag(['node_types' => $nodeTypesJson]));
  }

  /**
   * Tests a missing node_types parameter defaults to the empty JSON array.
   */
  public function testMissingNodeTypesDefaultsToEmptyArrayJson(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('buildWithNodeTypesJson')
      ->with(NULL, '[]', '');

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag([]));
  }

  /**
   * Tests a provided template override is forwarded as-is.
   */
  public function testTemplateOverrideForwarded(): void {
    $template = 'Custom: {{WORKFLOW_STATE}}';

    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('buildWithNodeTypesJson')
      ->with(NULL, '[]', $template);

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag(['template' => $template]));
  }

  /**
   * Tests the result exposes exactly the system_prompt key.
   */
  public function testProcessReturnsSystemPromptKeyOnly(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->method('buildWithNodeTypesJson')->willReturn('the prompt');

    $processor = $this->createProcessor($builder);
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame(['system_prompt' => 'the prompt'], $result);
  }

  /**
   * Tests the parameter schema shape.
   *
   * Covers spec-registry: SCH-1 (input surface is exposed only via
   * getParameterSchema(), never via the plugin attribute).
   */
  public function testParameterSchemaShape(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $processor = $this->createProcessor($builder);
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('workflow_state', $properties);
    $this->assertArrayHasKey('node_types', $properties);
    $this->assertArrayHasKey('template', $properties);
    $this->assertSame('[]', $this->assertArrayPath($schema, 'properties.node_types.default'));
    $this->assertSame('', $this->assertArrayPath($schema, 'properties.template.default'));
  }

  /**
   * Tests the output schema shape.
   *
   * Covers spec-registry: SCH-1 (output surface is exposed only via
   * getOutputSchema()).
   */
  public function testOutputSchemaShape(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $processor = $this->createProcessor($builder);
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('system_prompt', $properties);
    $this->assertSame('string', $this->assertArrayPath($schema, 'properties.system_prompt.type'));
  }

}
