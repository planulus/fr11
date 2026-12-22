<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_assistant_api\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai_assistant_api\Data\UserMessage;
use Drupal\ai_assistant_api\Entity\AiAssistant;
use Drupal\ai_assistant_api\Service\AgentRunner;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that agent-backed assistants pass their LLM configuration on.
 *
 * @group ai_assistant_api
 */
#[Group('ai_assistant_api')]
#[RunTestsInSeparateProcesses]
class AgentAssistantConfigurationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_agents',
    'ai_assistant_api',
  ];

  /**
   * The assistant's LLM configuration reaches the agent runner.
   */
  public function testLlmConfigurationIsPassedToAgent(): void {
    $llm_configuration = [
      'max_completion_tokens' => 1234,
      'reasoning_effort' => 'low',
    ];
    $defaults = $this->processAgentAssistant($llm_configuration);
    $this->assertSame('echoai', $defaults['provider_id']);
    $this->assertSame('gpt-test', $defaults['model_id']);
    $this->assertSame($llm_configuration, $defaults['configuration']);
  }

  /**
   * An assistant without LLM configuration passes an empty configuration.
   */
  public function testEmptyLlmConfigurationIsPassedToAgent(): void {
    $defaults = $this->processAgentAssistant([]);
    $this->assertSame([], $defaults['configuration']);
  }

  /**
   * Processes a message through an agent-backed assistant.
   *
   * @param array $llm_configuration
   *   The assistant's LLM configuration.
   *
   * @return array
   *   The defaults the assistant runner passed to the agent runner.
   */
  protected function processAgentAssistant(array $llm_configuration): array {
    $captured_defaults = NULL;
    $agent_runner = $this->createMock(AgentRunner::class);
    $agent_runner->expects($this->once())
      ->method('runAsAgent')
      ->willReturnCallback(function (string $agent_id, array $chat_history, array $defaults) use (&$captured_defaults) {
        $this->assertSame('test_agent', $agent_id);
        $captured_defaults = $defaults;
        return new ChatOutput(new ChatMessage('assistant', 'Hello'), [], []);
      });
    $this->container->set('ai_assistant_api.agent_runner', $agent_runner);

    $assistant = AiAssistant::create([
      'id' => 'test_assistant',
      'label' => 'Test Assistant',
      'allow_history' => '',
      'llm_provider' => 'echoai',
      'llm_model' => 'gpt-test',
      'llm_configuration' => $llm_configuration,
      'roles' => [],
      'ai_agent' => 'test_agent',
    ]);

    /** @var \Drupal\ai_assistant_api\AiAssistantApiRunner $runner */
    $runner = $this->container->get('ai_assistant_api.runner');
    $runner->setAssistant($assistant);
    $runner->setUserMessage(new UserMessage('Hi'));
    $runner->process();

    $this->assertIsArray($captured_defaults);
    return $captured_defaults;
  }

}
