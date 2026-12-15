<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;

/**
 * Base for Kernel tests that run the AI nodes against the EchoAI provider.
 *
 * EchoAI is the test provider of the AI module (ai_test). It answers a chat
 * request that matches a file in tests/resources/ai_test/requests/chat of an
 * enabled module with the response stored in that file, token usage
 * included. It answers any other chat request by echoing the first message,
 * without token usage.
 */
abstract class FlowDropAiProviderKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'text',
    'options',
    'views',
    'key',
    'ai',
    'ai_test',
    'modeler_api',
    'ai_agents',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_session',
    'flowdrop_interrupt',
    'flowdrop_ai_provider',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    // EchoAI also looks for mock responses stored as entities.
    $this->installEntitySchema('ai_mock_provider_result');
    $this->installConfig(['ai']);
    $this->config('ai.settings')
      ->set('default_providers.chat', [
        'provider_id' => 'echoai',
        'model_id' => 'gpt-test',
      ])
      ->save();
  }

  /**
   * Runs a Chat or Simple Chat node with the default chat model.
   *
   * @param string $message
   *   The message to send.
   * @param \Drupal\flowdrop\DTO\ExecutionContextDTO|null $context
   *   The execution context the FlowDrop runtime injects, if any.
   * @param string $plugin_id
   *   The node processor plugin ID.
   *
   * @return array
   *   The node output.
   */
  protected function runChatNode(string $message, ?ExecutionContextDTO $context = NULL, string $plugin_id = 'flowdrop_ai_provider:chat'): array {
    $processor = $this->container->get('flowdrop.node_processor_plugin_manager')
      ->createInstance($plugin_id);
    if ($context !== NULL) {
      // The runtime injects the context only into processors that implement
      // this interface.
      $this->assertInstanceOf(ExecutionContextAwareInterface::class, $processor);
      $processor->setExecutionContext($context);
    }
    return $processor->process(new ParameterBag(['message' => $message]));
  }

}
