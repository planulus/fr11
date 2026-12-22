<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_chatbot\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Exception\AiRequestErrorException;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai_assistant_api\AiAssistantApiRunner;
use Drupal\ai_assistant_api\Entity\AiAssistant;
use Drupal\ai_chatbot\Plugin\ChatProcessor\AiAssistantApiProcessor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * Tests the AI Assistant API chat processor.
 *
 * @group ai_chatbot
 */
#[Group('ai_chatbot')]
#[RunTestsInSeparateProcesses]
class AiAssistantApiProcessorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'token', 'key', 'ai', 'ai_assistant_api', 'ai_chatbot'];

  /**
   * Tests that a runner exception is logged and kept as the previous one.
   */
  public function testRunnerExceptionIsLogged(): void {
    $assistant = AiAssistant::create([
      'id' => 'test',
      'label' => 'Test',
      'description' => '',
      'instructions' => '',
      'allow_history' => '',
      'error_message' => 'Configured error.',
      'specific_error_messages' => [],
      'llm_provider' => 'echoai',
      'llm_model' => 'gpt-test',
      'llm_configuration' => [],
    ]);
    $assistant->save();

    $original = new \RuntimeException('Tool failed');
    $runner = $this->createStub(AiAssistantApiRunner::class);
    $runner->method('process')->willThrowException($original);
    $runner->method('getAssistant')->willReturn($assistant);
    $this->container->set('ai_assistant_api.runner', $runner);

    $logger = new BufferingLogger();
    $this->container->get('logger.factory')->addLogger($logger);

    $processor = AiAssistantApiProcessor::create($this->container, ['assistant_id' => 'test'], 'ai_assistant_api_processor', []);
    $processor->setInput(new ChatInput([new ChatMessage('user', 'Hi')]));
    try {
      $processor->execute();
      $this->fail('Expected an AiRequestErrorException.');
    }
    catch (AiRequestErrorException $e) {
      $this->assertSame('Configured error.', $e->getMessage());
      $this->assertSame($original, $e->getPrevious());
    }

    [[, , $context]] = $logger->cleanLogs();
    $this->assertSame('ai_chatbot', $context['channel']);
    $this->assertSame(\RuntimeException::class, $context['%type']);
    $this->assertSame('Tool failed', (string) $context['@message']);
  }

}
