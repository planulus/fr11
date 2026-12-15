<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatInterface;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_ai_provider\Cost\NullCostCalculator;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\Chat;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\AiPromptResolver;
use Drupal\flowdrop_ai_provider\Service\TokenUsageBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests the ChatModel node processor plugin.
 *
 * @coversDefaultClass \Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\Chat
 * @group flowdrop_ai_provider
 */
class ChatModelTest extends TestCase {

  /**
   * The plugin under test.
   */
  protected Chat $plugin;

  /**
   * Mock AI model service.
   *
   * @var \Drupal\flowdrop_ai_provider\Service\AiModelService|\PHPUnit\Framework\MockObject\MockObject
   */
  protected AiModelService|MockObject $aiModelService;

  /**
   * Mock AI provider manager.
   *
   * @var \Drupal\Component\Plugin\PluginManagerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected PluginManagerInterface|MockObject $aiProviderManager;

  /**
   * Mock AI prompt resolver.
   *
   * @var \Drupal\flowdrop_ai_provider\Service\AiPromptResolver|\PHPUnit\Framework\MockObject\MockObject
   */
  protected AiPromptResolver|MockObject $aiPromptResolver;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->aiModelService = $this->createMock(AiModelService::class);
    $this->aiProviderManager = $this->createMock(PluginManagerInterface::class);
    $this->aiPromptResolver = $this->createMock(AiPromptResolver::class);

    $this->plugin = new Chat(
      [],
      'chat',
      [
        'id' => 'chat',
        'label' => 'Chat',
        'description' => 'AI chat model integration for conversational AI',
        'version' => '1.1.0',
      ],
      $this->aiModelService,
      $this->aiProviderManager,
      $this->aiPromptResolver,
      new TokenUsageBuilder(new NullCostCalculator()),
    );
  }

  /**
   * Creates a mock chat provider returning the given content and tokens.
   *
   * @param string $content
   *   The response content text.
   * @param int $tokens
   *   The token count to return.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatInterface|\PHPUnit\Framework\MockObject\MockObject
   *   The mock provider.
   */
  protected function createMockProvider(string $content, int $tokens): ChatInterface|MockObject {
    $normalized = new ChatMessage('assistant', $content);
    $tokenUsage = new TokenUsageDto(total: $tokens);
    $chatResponse = new ChatOutput($normalized, NULL, NULL, $tokenUsage);

    $provider = $this->createMock(ChatInterface::class);
    $provider->method('chat')->willReturn($chatResponse);

    return $provider;
  }

  /**
   * Tests process() with a plain text system prompt.
   *
   * @covers ::process
   */
  public function testProcessWithPlainTextSystemPrompt(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, 'Hello AI'],
        ['text', '', 'Hello AI'],
        ['history', [], []],
        ['model', '', 'gpt-4'],
        ['temperature', 0.7, 0.7],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', 'You are helpful.'],
      ]);

    $this->aiPromptResolver->expects($this->once())
      ->method('resolve')
      ->with('You are helpful.', ['message' => 'Hello AI'])
      ->willReturn('You are helpful.');

    $this->aiModelService->method('resolveModel')
      ->with('chat', 'gpt-4')
      ->willReturn([
        'id' => 'gpt-4',
        'name' => 'GPT-4',
        'provider' => 'openai',
        'operation_type' => 'chat',
      ]);

    $provider = $this->createMockProvider('Hello! How can I help?', 42);
    $this->aiProviderManager->method('createInstance')
      ->with('openai', $this->anything())
      ->willReturn($provider);

    $result = $this->plugin->process($params);

    $this->assertSame('Hello! How can I help?', $result['response']);
    $this->assertSame('gpt-4', $result['model']);
    $this->assertSame('openai', $result['provider']);
    $this->assertSame(42, $result['tokens_used']);
    $this->assertSame(0.7, $result['temperature']);
    $this->assertSame(1000, $result['max_tokens']);
  }

  /**
   * Tests process() resolves an ai_prompt: reference for systemPrompt.
   *
   * @covers ::process
   */
  public function testProcessWithAiPromptReference(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, 'Write me a poem'],
        ['text', '', 'Write me a poem'],
        ['history', [], []],
        ['model', '', 'gpt-4'],
        ['temperature', 0.7, 0.9],
        ['maxTokens', 1000, 2000],
        ['systemPrompt', '', 'ai_prompt:creative_writer'],
      ]);

    $this->aiPromptResolver->expects($this->once())
      ->method('resolve')
      ->with('ai_prompt:creative_writer', ['message' => 'Write me a poem'])
      ->willReturn('You are a creative writing assistant.');

    $this->aiModelService->method('resolveModel')
      ->with('chat', 'gpt-4')
      ->willReturn([
        'id' => 'gpt-4',
        'name' => 'GPT-4',
        'provider' => 'openai',
        'operation_type' => 'chat',
      ]);

    $provider = $this->createMockProvider('Here is your poem...', 100);
    $this->aiProviderManager->method('createInstance')
      ->willReturn($provider);

    $result = $this->plugin->process($params);

    $this->assertSame('Here is your poem...', $result['response']);
    $this->assertSame('gpt-4', $result['model']);
  }

  /**
   * Tests process() throws exception when no message is provided.
   *
   * @covers ::process
   */
  public function testProcessThrowsWhenNoMessage(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, NULL],
        ['text', '', ''],
        ['history', [], []],
        ['model', '', 'gpt-4'],
        ['temperature', 0.7, 0.7],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', ''],
      ]);

    $this->aiPromptResolver->method('resolve')
      ->willReturn('');

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('No message provided to chat model');

    $this->plugin->process($params);
  }

  /**
   * Tests process() throws when no AI models are configured.
   *
   * @covers ::process
   */
  public function testProcessThrowsWhenNoModelsConfigured(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, 'Hello'],
        ['text', '', 'Hello'],
        ['history', [], []],
        ['model', '', ''],
        ['temperature', 0.7, 0.7],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', ''],
      ]);

    $this->aiModelService->method('resolveModel')
      ->with('chat', '')
      ->willReturn(NULL);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('No AI model available for operation type "chat"');

    $this->plugin->process($params);
  }

  /**
   * Tests process() throws when model is not found.
   *
   * @covers ::process
   */
  public function testProcessThrowsWhenModelNotFound(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, 'Hello'],
        ['text', '', 'Hello'],
        ['history', [], []],
        ['model', '', 'nonexistent-model'],
        ['temperature', 0.7, 0.7],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', ''],
      ]);

    $this->aiPromptResolver->method('resolve')
      ->willReturn('');

    $this->aiModelService->method('resolveModel')
      ->with('chat', 'nonexistent-model')
      ->willReturn(NULL);

    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('No AI model available for operation type "chat"');

    $this->plugin->process($params);
  }

  /**
   * Tests process() falls back to default model when model param is empty.
   *
   * @covers ::process
   */
  public function testProcessFallsBackToDefaultModel(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, 'Hello'],
        ['text', '', 'Hello'],
        ['history', [], []],
        ['model', '', ''],
        ['temperature', 0.7, 0.7],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', ''],
      ]);

    $this->aiPromptResolver->method('resolve')
      ->willReturn('');

    $this->aiModelService->method('resolveModel')
      ->with('chat', '')
      ->willReturn([
        'id' => 'claude-3',
        'name' => 'Claude 3',
        'provider' => 'anthropic',
        'operation_type' => 'chat',
      ]);

    $provider = $this->createMockProvider('Response text', 10);
    $this->aiProviderManager->method('createInstance')
      ->willReturn($provider);

    $result = $this->plugin->process($params);

    $this->assertSame('Response text', $result['response']);
    $this->assertSame('claude-3', $result['model']);
    $this->assertSame('anthropic', $result['provider']);
  }

  /**
   * Tests process() falls back to first available model.
   *
   * @covers ::process
   */
  public function testProcessFallsBackToFirstAvailableModel(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, 'Hello'],
        ['text', '', 'Hello'],
        ['history', [], []],
        ['model', '', ''],
        ['temperature', 0.7, 0.7],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', ''],
      ]);

    $this->aiPromptResolver->method('resolve')
      ->willReturn('');

    $this->aiModelService->method('resolveModel')
      ->with('chat', '')
      ->willReturn([
        'id' => 'llama-3',
        'name' => 'Llama 3',
        'provider' => 'ollama',
        'operation_type' => 'chat',
      ]);

    $provider = $this->createMockProvider('Ollama response', 5);
    $this->aiProviderManager->method('createInstance')
      ->willReturn($provider);

    $result = $this->plugin->process($params);

    $this->assertSame('Ollama response', $result['response']);
    $this->assertSame('llama-3', $result['model']);
    $this->assertSame('ollama', $result['provider']);
  }

  /**
   * Tests getParameterSchema() returns expected structure.
   *
   * @covers ::getParameterSchema
   */
  public function testGetParameterSchemaStructure(): void {
    $this->aiModelService->method('hasProvidersForOperationType')
      ->with('chat')
      ->willReturn(TRUE);
    $this->aiModelService->method('getAvailableModels')
      ->willReturn([
        'gpt-4' => ['name' => 'GPT-4', 'provider' => 'openai'],
        'claude-3' => ['name' => 'Claude 3', 'provider' => 'anthropic'],
      ]);
    $this->aiModelService->method('getDefaultModelForOperationType')
      ->with('chat')
      ->willReturn('gpt-4');

    $schema = $this->plugin->getParameterSchema();

    $this->assertSame('object', $schema['type']);
    $this->assertArrayHasKey('properties', $schema);

    $props = $schema['properties'];
    $this->assertArrayHasKey('message', $props);
    $this->assertArrayHasKey('model', $props);
    $this->assertArrayHasKey('temperature', $props);
    $this->assertArrayHasKey('maxTokens', $props);
    $this->assertArrayHasKey('systemPrompt', $props);
    $this->assertArrayHasKey('history', $props);
  }

  /**
   * Tests getParameterSchema() model enum matches available models.
   *
   * @covers ::getParameterSchema
   */
  public function testGetParameterSchemaModelEnum(): void {
    $this->aiModelService->method('hasProvidersForOperationType')
      ->with('chat')
      ->willReturn(TRUE);
    $this->aiModelService->method('getAvailableModels')
      ->willReturn([
        'gpt-4' => ['name' => 'GPT-4', 'provider' => 'openai'],
        'claude-3' => ['name' => 'Claude 3', 'provider' => 'anthropic'],
      ]);
    $this->aiModelService->method('getDefaultModelForOperationType')
      ->with('chat')
      ->willReturn('gpt-4');

    $schema = $this->plugin->getParameterSchema();

    $this->assertSame(['', 'gpt-4', 'claude-3'], $schema['properties']['model']['enum']);
    $this->assertSame('gpt-4', $schema['properties']['model']['default']);
  }

  /**
   * Tests getParameterSchema() accepts an empty model.
   *
   * An empty model is resolved from the operation type when the node runs, so
   * a workflow that leaves it empty, such as one shipped in a recipe for any
   * site, must pass parameter validation.
   *
   * @covers ::getParameterSchema
   */
  public function testGetParameterSchemaAllowsEmptyModel(): void {
    $this->aiModelService->method('hasProvidersForOperationType')
      ->with('chat')
      ->willReturn(TRUE);
    $this->aiModelService->method('getAvailableModels')
      ->willReturn([
        'gpt-4' => ['name' => 'GPT-4', 'provider' => 'openai'],
      ]);
    $this->aiModelService->method('getDefaultModelForOperationType')
      ->with('chat')
      ->willReturn('gpt-4');

    $schema = $this->plugin->getParameterSchema();
    $model = $schema['properties']['model'];

    $this->assertContains('', $model['enum']);
    $this->assertSame('', $model['options'][0]['value']);
    $this->assertSame('Default model for the operation type', $model['options'][0]['label']);
  }

  /**
   * Tests getParameterSchema() model options include provider labels.
   *
   * @covers ::getParameterSchema
   */
  public function testGetParameterSchemaModelOptions(): void {
    $this->aiModelService->method('hasProvidersForOperationType')
      ->with('chat')
      ->willReturn(TRUE);
    $this->aiModelService->method('getAvailableModels')
      ->willReturn([
        'gpt-4' => ['name' => 'GPT-4', 'provider' => 'openai'],
      ]);
    $this->aiModelService->method('getDefaultModelForOperationType')
      ->with('chat')
      ->willReturn('gpt-4');

    $schema = $this->plugin->getParameterSchema();
    $options = $schema['properties']['model']['options'];

    $this->assertCount(2, $options);
    $this->assertSame('gpt-4', $options[1]['value']);
    $this->assertSame('GPT-4 (openai)', $options[1]['label']);
  }

  /**
   * Tests getParameterSchema() systemPrompt has ai_prompt format.
   *
   * @covers ::getParameterSchema
   */
  public function testGetParameterSchemaSystemPromptFormat(): void {
    $this->aiModelService->method('hasProvidersForOperationType')
      ->with('chat')
      ->willReturn(TRUE);
    $this->aiModelService->method('getAvailableModels')->willReturn([]);
    $this->aiModelService->method('getDefaultModelForOperationType')
      ->willReturn(NULL);

    $schema = $this->plugin->getParameterSchema();
    $systemPrompt = $schema['properties']['systemPrompt'];

    $this->assertSame('ai_prompt', $systemPrompt['format']);
    $this->assertArrayHasKey('x-ai-prompt', $systemPrompt);
    $this->assertSame(['flowdrop'], $systemPrompt['x-ai-prompt']['promptTypes']);
    $this->assertTrue($systemPrompt['x-ai-prompt']['allowDirect']);
    $this->assertTrue($systemPrompt['x-ai-prompt']['allowReference']);
  }

  /**
   * Tests getParameterSchema() temperature range boundaries.
   *
   * @covers ::getParameterSchema
   */
  public function testGetParameterSchemaTemperatureRange(): void {
    $this->aiModelService->method('hasProvidersForOperationType')
      ->with('chat')
      ->willReturn(TRUE);
    $this->aiModelService->method('getAvailableModels')->willReturn([]);
    $this->aiModelService->method('getDefaultModelForOperationType')
      ->willReturn(NULL);

    $schema = $this->plugin->getParameterSchema();
    $temp = $schema['properties']['temperature'];

    $this->assertSame('number', $temp['type']);
    $this->assertSame(0.7, $temp['default']);
    $this->assertSame(0, $temp['minimum']);
    $this->assertSame(2, $temp['maximum']);
    $this->assertSame('range', $temp['format']);
  }

  /**
   * Tests getParameterSchema() falls back to first model when no default.
   *
   * @covers ::getParameterSchema
   */
  public function testGetParameterSchemaFallbackDefault(): void {
    $this->aiModelService->method('hasProvidersForOperationType')
      ->with('chat')
      ->willReturn(TRUE);
    $this->aiModelService->method('getAvailableModels')
      ->willReturn([
        'llama-3' => ['name' => 'Llama 3', 'provider' => 'ollama'],
      ]);
    $this->aiModelService->method('getDefaultModelForOperationType')
      ->with('chat')
      ->willReturn(NULL);

    $schema = $this->plugin->getParameterSchema();

    $this->assertSame('llama-3', $schema['properties']['model']['default']);
  }

  /**
   * Tests getOutputSchema() returns expected structure.
   *
   * @covers ::getOutputSchema
   */
  public function testGetOutputSchema(): void {
    $schema = $this->plugin->getOutputSchema();

    $this->assertSame('object', $schema['type']);
    $this->assertArrayHasKey('properties', $schema);

    $props = $schema['properties'];
    $this->assertArrayHasKey('response', $props);
    $this->assertArrayHasKey('model', $props);
    $this->assertArrayHasKey('provider', $props);
    $this->assertArrayHasKey('tokens_used', $props);
    $this->assertArrayHasKey('temperature', $props);
    $this->assertArrayHasKey('max_tokens', $props);

    $this->assertSame('string', $props['response']['type']);
    $this->assertSame('integer', $props['tokens_used']['type']);
  }

  /**
   * Tests process() threads operation_type into default-model resolution.
   *
   * @covers ::process
   */
  public function testProcessUsesOperationTypeForDefaultModel(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, 'Hello'],
        ['text', '', 'Hello'],
        ['history', [], []],
        ['operation_type', 'chat', 'chat_with_tools'],
        ['model', '', ''],
        ['temperature', 0.7, 0.7],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', ''],
      ]);

    $this->aiPromptResolver->method('resolve')->willReturn('');

    // The node passes the selected operation type straight to resolveModel,
    // which is responsible for honoring pseudo types like chat_with_tools.
    $this->aiModelService->expects($this->once())
      ->method('resolveModel')
      ->with('chat_with_tools', '')
      ->willReturn([
        'id' => 'claude-tools',
        'name' => 'Claude Tools',
        'provider' => 'anthropic',
        'operation_type' => 'chat',
      ]);

    $provider = $this->createMockProvider('Tool response', 7);
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $result = $this->plugin->process($params);

    $this->assertSame('claude-tools', $result['model']);
    $this->assertSame('anthropic', $result['provider']);
  }

  /**
   * Tests getParameterSchema() exposes an operation_type select field.
   *
   * @covers ::getParameterSchema
   */
  public function testGetParameterSchemaIncludesOperationType(): void {
    $this->aiModelService->method('hasProvidersForOperationType')
      ->with('chat')
      ->willReturn(TRUE);
    $this->aiModelService->method('getAvailableModels')->willReturn([]);
    $this->aiModelService->method('getDefaultModelForOperationType')
      ->willReturn(NULL);
    $this->aiModelService->method('getOperationTypeOptions')
      ->willReturn([
        ['value' => 'chat', 'label' => 'Chat'],
        ['value' => 'chat_with_tools', 'label' => 'Chat with Tools'],
      ]);

    $schema = $this->plugin->getParameterSchema();

    $this->assertArrayHasKey('operation_type', $schema['properties']);
    $operation_type = $schema['properties']['operation_type'];
    $this->assertSame('chat', $operation_type['default']);
    $this->assertSame(['chat', 'chat_with_tools'], $operation_type['enum']);
    $this->assertSame('Chat with Tools', $operation_type['options'][1]['label']);
  }

  /**
   * Tests process() uses text parameter when message is null.
   *
   * @covers ::process
   */
  public function testProcessFallsBackToTextParam(): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, NULL],
        ['text', '', 'Fallback text'],
        ['history', [], []],
        ['model', '', 'gpt-4'],
        ['temperature', 0.7, 0.7],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', ''],
      ]);

    $this->aiPromptResolver->method('resolve')
      ->willReturn('');

    $this->aiModelService->method('resolveModel')
      ->with('chat', 'gpt-4')
      ->willReturn([
        'id' => 'gpt-4',
        'name' => 'GPT-4',
        'provider' => 'openai',
        'operation_type' => 'chat',
      ]);

    $provider = $this->createMockProvider('Response to fallback', 15);
    $this->aiProviderManager->method('createInstance')
      ->willReturn($provider);

    $result = $this->plugin->process($params);

    $this->assertSame('Response to fallback', $result['response']);
  }

  /**
   * Tests the hostname filter mode the chat input is sent with.
   *
   * @covers ::process
   * @dataProvider plainTextResponseProvider
   */
  public function testPlainTextResponseSetsHostnameFilter(?bool $plain_text, ?bool $expected): void {
    $params = $this->createMock(ParameterBagInterface::class);
    $params->method('get')
      ->willReturnMap([
        ['message', NULL, '{"a": 1}'],
        ['history', [], []],
        ['model', '', 'gpt-4'],
        ['temperature', 0.7, 0.0],
        ['maxTokens', 1000, 1000],
        ['systemPrompt', '', ''],
        ['plainTextResponse', FALSE, $plain_text],
      ]);
    $this->aiPromptResolver->method('resolve')->willReturn('');
    $this->aiModelService->method('resolveModel')->willReturn([
      'id' => 'gpt-4',
      'name' => 'GPT-4',
      'provider' => 'openai',
      'operation_type' => 'chat',
    ]);

    $sent = NULL;
    $provider = $this->createMock(ChatInterface::class);
    $provider->method('chat')->willReturnCallback(function (ChatInput $input) use (&$sent): ChatOutput {
      $sent = $input;
      return new ChatOutput(new ChatMessage('assistant', '{"b": 2}'), NULL, NULL, new TokenUsageDto(total: 1));
    });
    $this->aiProviderManager->method('createInstance')->willReturn($provider);

    $this->plugin->process($params);

    $this->assertInstanceOf(ChatInput::class, $sent);
    $this->assertSame($expected, $sent->getHostnameFilter()?->plainTextMode);
  }

  /**
   * Data provider for testPlainTextResponseSetsHostnameFilter().
   *
   * @return array<string, array{0: bool|null, 1: bool|null}>
   *   The option value and the plain text mode the input carries.
   */
  public static function plainTextResponseProvider(): array {
    return [
      'unset' => [NULL, NULL],
      'off' => [FALSE, NULL],
      'on' => [TRUE, TRUE],
    ];
  }

}
