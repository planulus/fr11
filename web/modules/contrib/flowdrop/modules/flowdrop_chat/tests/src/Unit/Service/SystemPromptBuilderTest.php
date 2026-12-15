<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_chat\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\flowdrop_chat\Service\SystemPromptBuilder;
use Drupal\flowdrop_node_type\Service\FlowDropNodeTypeManagerInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the SystemPromptBuilder service.
 *
 * @group flowdrop_chat
 */
#[Group('flowdrop_chat')]
#[CoversClass(SystemPromptBuilder::class)]
class SystemPromptBuilderTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The node type manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_node_type\Service\FlowDropNodeTypeManagerInterface>
   */
  private $nodeTypeManager;

  /**
   * The config factory mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Config\ConfigFactoryInterface>
   */
  private $configFactory;

  /**
   * The config mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Config\ImmutableConfig>
   */
  private $config;

  /**
   * The node metadata resolver mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_node_type\Service\NodeMetadataResolver>
   */
  private $metadataResolver;

  /**
   * The service under test.
   *
   * @var \Drupal\flowdrop_chat\Service\SystemPromptBuilder
   */
  private SystemPromptBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->nodeTypeManager = $this->prophesize(FlowDropNodeTypeManagerInterface::class);
    $this->configFactory = $this->prophesize(ConfigFactoryInterface::class);
    $this->config = $this->prophesize(ImmutableConfig::class);

    $this->configFactory->get('flowdrop_chat.settings')
      ->willReturn($this->config->reveal());
    $this->config->get('node_type_index_threshold')
      ->willReturn(SystemPromptBuilder::DEFAULT_INDEX_THRESHOLD);

    $this->nodeTypeManager->getAllNodeTypes()
      ->willReturn([]);

    // By default the resolver finds no live node type, so the builder falls
    // back to each node's stored metadata. Tests that exercise re-resolution
    // override this per node type.
    $this->metadataResolver = $this->prophesize(NodeMetadataResolver::class);
    $this->metadataResolver->buildForNodeTypeId(Argument::any())
      ->willReturn(NULL);

    $this->builder = new SystemPromptBuilder(
      $this->nodeTypeManager->reveal(),
      $this->configFactory->reveal(),
      $this->metadataResolver->reveal(),
    );
  }

  /**
   * Tests placeholder substitution for {{AVAILABLE_NODE_TYPES}}.
   */
  public function testNodeTypesPlaceholderSubstitution(): void {
    $template = 'Node types: {{AVAILABLE_NODE_TYPES}}';
    $this->config->get('system_prompt_template')->willReturn($template);

    $nodeTypes = [
      'llm_node' => ['node_type_id' => 'llm_node', 'name' => 'LLM'],
      'api_node' => ['node_type_id' => 'api_node', 'name' => 'API'],
    ];
    $this->nodeTypeManager->getAllNodeTypes()->willReturn($nodeTypes);

    $result = $this->builder->build([], []);

    // slimNodeType() expands minimal node type data with defaults.
    $slimmedTypes = [
      [
        'id' => 'llm_node',
        'name' => 'LLM',
        'type' => 'default',
        'supportedTypes' => ['default'],
        'category' => '',
        'inputs' => [],
        'outputs' => [],
        'configSchema' => [],
      ],
      [
        'id' => 'api_node',
        'name' => 'API',
        'type' => 'default',
        'supportedTypes' => ['default'],
        'category' => '',
        'inputs' => [],
        'outputs' => [],
        'configSchema' => [],
      ],
    ];
    $expected = json_encode($slimmedTypes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $this->assertNotFalse($expected);
    $this->assertStringContainsString($expected, $result);
  }

  /**
   * Tests placeholder substitution for {{WORKFLOW_STATE}}.
   */
  public function testWorkflowStatePlaceholderSubstitution(): void {
    $template = 'State: {{WORKFLOW_STATE}}';
    $this->config->get('system_prompt_template')->willReturn($template);

    $state = ['nodes' => [['id' => 'llm_node.1']], 'edges' => []];
    $result = $this->builder->build($state, []);

    // preprocessWorkflowState() normalises nodes into a slim structure.
    $expectedState = [
      'nodes' => [
        [
          'id' => 'llm_node.1',
          'position' => ['x' => 0, 'y' => 0],
          'label' => '',
          'type' => '',
          'config' => [],
          'inputs' => [],
          'outputs' => [],
        ],
      ],
      'edges' => [],
    ];
    $expected = json_encode($expectedState, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $this->assertNotFalse($expected);
    $this->assertStringContainsString($expected, $result);
  }

  /**
   * Tests placeholder substitution for {{CHAT_HISTORY}}.
   */
  public function testChatHistoryPlaceholderSubstitution(): void {
    $template = 'History: {{CHAT_HISTORY}}';
    $this->config->get('system_prompt_template')->willReturn($template);

    $history = [
      ['role' => 'user', 'content' => 'Add an LLM node'],
      ['role' => 'assistant', 'content' => 'Done!'],
    ];
    $result = $this->builder->build([], $history);

    $this->assertStringContainsString('<message role="user">Add an LLM node</message>', $result);
    $this->assertStringContainsString('<message role="assistant">Done!</message>', $result);
  }

  /**
   * Tests that empty chat history shows placeholder text.
   */
  public function testEmptyChatHistory(): void {
    $template = 'History: {{CHAT_HISTORY}}';
    $this->config->get('system_prompt_template')->willReturn($template);

    $result = $this->builder->build([], []);

    $this->assertStringContainsString('No previous messages.', $result);
  }

  /**
   * Tests that {{USER_MESSAGE}} section is stripped from output.
   */
  public function testUserMessageSectionIsStripped(): void {
    $template = "Some content\n---\n\n## User Message\n\n{{USER_MESSAGE}}\n\n---\nEnd";
    $this->config->get('system_prompt_template')->willReturn($template);

    $result = $this->builder->build([], []);

    $this->assertStringNotContainsString('{{USER_MESSAGE}}', $result);
    $this->assertStringNotContainsString('## User Message', $result);
    $this->assertStringContainsString('Some content', $result);
    $this->assertStringContainsString('End', $result);
  }

  /**
   * Tests fallback {{USER_MESSAGE}} removal when pattern doesn't match.
   */
  public function testUserMessagePlaceholderFallbackRemoval(): void {
    $template = 'Prompt with {{USER_MESSAGE}} inline';
    $this->config->get('system_prompt_template')->willReturn($template);

    $result = $this->builder->build([], []);

    $this->assertStringNotContainsString('{{USER_MESSAGE}}', $result);
    $this->assertStringContainsString('Prompt with  inline', $result);
  }

  /**
   * Tests fallback to built-in template when config template is empty.
   */
  public function testFallbackToDefaultTemplate(): void {
    $this->config->get('system_prompt_template')->willReturn('');

    $result = $this->builder->build([], []);

    // The default template contains the FlowDrop header.
    $this->assertStringContainsString('FlowDrop Workflow Builder', $result);
    $this->assertStringContainsString('DSL Command Reference', $result);
    // User message section should be stripped even from default template.
    $this->assertStringNotContainsString('{{USER_MESSAGE}}', $result);
  }

  /**
   * Tests fallback to default when config returns NULL.
   */
  public function testFallbackToDefaultTemplateWhenNull(): void {
    $this->config->get('system_prompt_template')->willReturn(NULL);

    $result = $this->builder->build([], []);

    $this->assertStringContainsString('FlowDrop Workflow Builder', $result);
  }

  /**
   * Tests that workflow state as string is used directly.
   */
  public function testWorkflowStateAsString(): void {
    $template = 'State: {{WORKFLOW_STATE}}';
    $this->config->get('system_prompt_template')->willReturn($template);

    $stateJson = '{"nodes":[],"edges":[]}';
    $result = $this->builder->build($stateJson, []);

    // String state is decoded, preprocessed, and re-encoded with pretty-print.
    $expectedState = json_encode(['nodes' => [], 'edges' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $this->assertStringContainsString('State: ' . $expectedState, $result);
  }

  /**
   * Builds N stub node types with realistic ports, config schema and text.
   *
   * @param int $count
   *   How many types to build.
   *
   * @return array<string, array<string, mixed>>
   *   Node types keyed by id, in NodeMetadata::toArray() shape.
   */
  private static function stubNodeTypes(int $count): array {
    $types = [];
    for ($i = 1; $i <= $count; $i++) {
      $id = 'stub_type_' . $i;
      $types[$id] = [
        'node_type_id' => $id,
        'name' => 'Stub Type ' . $i,
        'type' => 'default',
        'supportedTypes' => ['default'],
        'description' => "Does the stub thing number {$i} to its input. Longer detail follows here, mentioning edge cases and options.",
        'category' => $i % 2 === 0 ? 'processing' : 'data',
        'icon' => 'cog',
        'tags' => ['stub', 'test'],
        'inputs' => [
          [
            'id' => 'input',
            'name' => 'Input',
            'dataType' => 'string',
            'required' => TRUE,
            'description' => 'The text to process.',
          ],
          ['id' => 'trigger', 'name' => 'Trigger', 'dataType' => 'trigger'],
        ],
        'outputs' => [
          [
            'id' => 'output',
            'name' => 'Output',
            'dataType' => 'string',
            'description' => 'The processed text.',
          ],
          ['id' => 'error', 'name' => 'Error', 'dataType' => 'string'],
        ],
        'configSchema' => [
          'type' => 'object',
          'properties' => [
            'mode' => [
              'type' => 'string',
              'enum' => ['fast', 'careful'],
              'default' => 'fast',
              'description' => 'How hard to try.',
            ],
            'limit' => ['type' => 'integer', 'default' => 10, 'minimum' => 1],
            'template' => ['type' => 'string', 'format' => 'multiline'],
          ],
        ],
      ];
    }
    return $types;
  }

  /**
   * Above the threshold the catalogue collapses to a compact index.
   */
  public function testIndexModeAboveThreshold(): void {
    $this->config->get('system_prompt_template')->willReturn('Types: {{AVAILABLE_NODE_TYPES}}');
    $this->config->get('node_type_index_threshold')->willReturn(3);
    $this->nodeTypeManager->getAllNodeTypes()->willReturn(self::stubNodeTypes(4));

    $json = $this->builder->getSlimNodeTypesJson();
    $decoded = json_decode($json, TRUE);
    $this->assertIsArray($decoded);
    $this->assertCount(4, $decoded);
    $this->assertSame(
      [
        'id' => 'stub_type_1',
        'name' => 'Stub Type 1',
        'category' => 'data',
        'summary' => 'Does the stub thing number 1 to its input.',
      ],
      $decoded[0],
    );
    $this->assertStringNotContainsString('"inputs"', $json);
    $this->assertStringNotContainsString('"configSchema"', $json);

    $prompt = $this->builder->build([], []);
    $this->assertStringContainsString('compact index', $prompt);
    $this->assertStringContainsString('describe <type>', $prompt);
    $this->assertStringContainsString('"summary": "Does the stub thing number 4 to its input."', $prompt);
  }

  /**
   * At or below the threshold the full slim shape is kept and no note is added.
   */
  public function testFullShapeAtThreshold(): void {
    $this->config->get('system_prompt_template')->willReturn('Types: {{AVAILABLE_NODE_TYPES}}');
    $this->config->get('node_type_index_threshold')->willReturn(4);
    $this->nodeTypeManager->getAllNodeTypes()->willReturn(self::stubNodeTypes(4));

    $json = $this->builder->getSlimNodeTypesJson();
    $this->assertStringContainsString('"inputs"', $json);
    $this->assertStringContainsString('"configSchema"', $json);
    $this->assertStringNotContainsString('"summary"', $json);

    $prompt = $this->builder->build([], []);
    $this->assertStringNotContainsString('compact index', $prompt);
  }

  /**
   * A missing or malformed threshold falls back to the shipped default.
   */
  public function testThresholdFallsBackToDefaultWhenUnset(): void {
    $this->config->get('system_prompt_template')->willReturn('{{AVAILABLE_NODE_TYPES}}');
    $this->config->get('node_type_index_threshold')->willReturn(NULL);

    $this->nodeTypeManager->getAllNodeTypes()->willReturn(self::stubNodeTypes(SystemPromptBuilder::DEFAULT_INDEX_THRESHOLD));
    $this->assertStringContainsString('"inputs"', $this->builder->getSlimNodeTypesJson());

    $this->nodeTypeManager->getAllNodeTypes()->willReturn(self::stubNodeTypes(SystemPromptBuilder::DEFAULT_INDEX_THRESHOLD + 1));
    $this->assertStringContainsString('"summary"', $this->builder->getSlimNodeTypesJson());
  }

  /**
   * The default prompt for a 100-type site stays under 40 kB.
   *
   * Before the index, 102 real types produced a 215 kB prompt (~54k tokens)
   * on the dev site, 92 % of it the node-type block.
   */
  public function testDefaultPromptStaysCompactForLargeCatalogue(): void {
    $this->config->get('system_prompt_template')->willReturn('');
    $this->nodeTypeManager->getAllNodeTypes()->willReturn(self::stubNodeTypes(100));

    $prompt = $this->builder->build(['nodes' => [], 'edges' => []], []);

    $this->assertLessThan(40_000, strlen($prompt), sprintf('Prompt is %d bytes', strlen($prompt)));
    $this->assertStringContainsString('describe <type>', $prompt);
    $this->assertStringContainsString('"id": "stub_type_100"', $prompt);
  }

  /**
   * Pre-built index JSON (workflow mode) gets the same instruction.
   */
  public function testBuildWithNodeTypesJsonAnnotatesIndex(): void {
    $this->config->get('system_prompt_template')->willReturn('Types: {{AVAILABLE_NODE_TYPES}}');

    $index = json_encode([['id' => 'a', 'name' => 'A', 'category' => 'c', 'summary' => 'Does A.']]);
    $this->assertNotFalse($index);
    $prompt = $this->builder->buildWithNodeTypesJson([], $index);
    $this->assertStringContainsString('compact index', $prompt);
    $this->assertStringContainsString($index, $prompt);

    $full = json_encode([['id' => 'a', 'name' => 'A', 'inputs' => [], 'outputs' => [], 'configSchema' => []]]);
    $this->assertNotFalse($full);
    $prompt = $this->builder->buildWithNodeTypesJson([], $full);
    $this->assertStringNotContainsString('compact index', $prompt);
  }

  /**
   * The default template teaches the lookup commands the parser accepts.
   */
  public function testDefaultTemplateTeachesLookupCommands(): void {
    $this->config->get('system_prompt_template')->willReturn('');

    $prompt = $this->builder->build([], []);

    $this->assertStringContainsString('describe <type>', $prompt);
    $this->assertStringContainsString('search <query>', $prompt);
    $this->assertStringContainsString('get <nodeId>  ', $prompt);
    $this->assertStringContainsString('Describe a type before its first use in a batch', $prompt);
  }

  // -- Agent prompt (tool-calling turns) --------------------------------------

  /**
   * The default agent prompt teaches call order, not grammar.
   */
  public function testAgentPromptTeachesOrderNotGrammar(): void {
    $this->config->get('agent_prompt_template')->willReturn('');

    $prompt = $this->builder->buildAgentPrompt("3 node(s), 2 edge(s).\nNodes:\n- http_request.1 (http_request)");

    $this->assertStringContainsString('- http_request.1 (http_request)', $prompt);
    // Call order and the tool names, not the DSL.
    $this->assertStringContainsString('describe_type', $prompt);
    $this->assertStringContainsString('batch', $prompt);
    $this->assertStringContainsString('run_status', $prompt);
    $this->assertStringContainsString('PENDING', $prompt);
    $this->assertStringContainsString('REJECTED', $prompt);
    $this->assertStringNotContainsString('```flowdrop', $prompt);
    $this->assertStringNotContainsString('{{AVAILABLE_NODE_TYPES}}', $prompt);
    $this->assertStringNotContainsString('{{WORKFLOW_SUMMARY}}', $prompt);
    // Semantic rules the schemas cannot carry.
    $this->assertStringContainsString('trigger', $prompt);
    $this->assertStringContainsString('json_to_data', $prompt);
    $this->assertStringContainsString('branches', $prompt);
    // Honesty rules: a rolled-back batch is not done, an impossible request
    // is said so, and the reply describes only what the results confirm.
    $this->assertStringContainsString('rolled back', $prompt);
    $this->assertStringContainsString('stop and say so', $prompt);
    $this->assertStringContainsString('failed or was rejected, say so first', $prompt);
    $this->assertLessThan(7000, strlen($prompt));
  }

  /**
   * A configured template replaces the default; the final round adds its note.
   */
  public function testAgentPromptTemplateAndFinalRound(): void {
    $this->config->get('agent_prompt_template')->willReturn("Custom.\n{{WORKFLOW_SUMMARY}}");

    $this->assertSame("Custom.\nThe canvas is empty.", $this->builder->buildAgentPrompt(''));
    $final = $this->builder->buildAgentPrompt('S', TRUE);
    $this->assertStringStartsWith("Custom.\nS", $final);
    $this->assertStringContainsString('every tool round', $final);
  }

  /**
   * The workflow summary lists nodes with type and config keys, and edges.
   */
  public function testSummarizeWorkflowState(): void {
    $state = [
      'nodes' => [
        [
          'id' => 'http_request.1',
          'type' => 'default',
          'data' => [
            'config' => ['url' => 'https://example.com', 'method' => 'GET'],
            'metadata' => ['node_type_id' => 'http_request'],
          ],
        ],
        ['id' => 'text_output.1', 'type' => 'default', 'data' => []],
      ],
      'edges' => [
        [
          'id' => 'e1',
          'source' => 'http_request.1',
          'sourceHandle' => 'body',
          'target' => 'text_output.1',
          'targetHandle' => 'text',
        ],
      ],
    ];

    $summary = $this->builder->summarizeWorkflowState($state);

    $this->assertSame(implode("\n", [
      '2 node(s), 1 edge(s).',
      'Nodes:',
      '- http_request.1 (http_request) — config: url, method',
      '- text_output.1 (text_output)',
      'Edges:',
      '- http_request.1:body -> text_output.1:text',
    ]), $summary);
    // The same state as a JSON string.
    $this->assertSame($summary, $this->builder->summarizeWorkflowState((string) json_encode($state)));
    // Nothing usable.
    $this->assertSame('The canvas is empty.', $this->builder->summarizeWorkflowState(NULL));
    $this->assertSame('The canvas is empty.', $this->builder->summarizeWorkflowState('not json'));
    $this->assertSame('The canvas is empty.', $this->builder->summarizeWorkflowState(['nodes' => []]));
  }

  /**
   * A large canvas is capped with a count of what was left out.
   */
  public function testSummarizeWorkflowStateCaps(): void {
    $nodes = [];
    for ($i = 1; $i <= 70; $i++) {
      $nodes[] = ['id' => "text_input.$i", 'type' => 'default', 'data' => []];
    }
    $summary = $this->builder->summarizeWorkflowState(['nodes' => $nodes, 'edges' => []]);
    $this->assertStringContainsString('- text_input.60 (text_input)', $summary);
    $this->assertStringNotContainsString('- text_input.61 (', $summary);
    $this->assertStringContainsString('… and 10 more', $summary);
    $this->assertLessThan(3000, strlen($summary));
  }

}
