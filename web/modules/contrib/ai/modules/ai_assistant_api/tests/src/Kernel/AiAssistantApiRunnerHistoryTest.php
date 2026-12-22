<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_assistant_api\Kernel;

use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai_assistant_api\Entity\AiAssistant;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests what the runner writes into a conversation's history.
 *
 * @coversDefaultClass \Drupal\ai_assistant_api\AiAssistantApiRunner
 *
 * @group ai_assistant_api
 */
#[Group('ai_assistant_api')]
#[RunTestsInSeparateProcesses]
#[CoversMethod(\Drupal\ai_assistant_api\AiAssistantApiRunner::class, 'setAssistantMessage')]
class AiAssistantApiRunnerHistoryTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_assistant_api',
    'key',
    'file',
    'system',
    'user',
  ];

  /**
   * The assistant under test.
   */
  protected AiAssistant $assistant;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['ai_assistant_api']);
    $this->setUpCurrentUser();

    $this->assistant = AiAssistant::create([
      'id' => 'test_assistant',
      'label' => 'Test assistant',
      'description' => '',
      'allow_history' => 'private_tempstore_pool',
      'chat_memory_settings' => ['max_messages' => 2, 'expiry' => 604800],
      'system_role' => '',
      'preprompt_instructions' => '',
      'assistant_message' => '',
      'error_message' => '',
      'llm_provider' => '',
      'llm_model' => '',
      'llm_configuration' => [],
      'specific_error_messages' => [],
    ]);
    $this->assistant->save();
  }

  /**
   * Gets a runner bound to the test assistant and thread.
   */
  protected function runner(string $thread_id) {
    $runner = $this->container->get('ai_assistant_api.runner');
    $runner->setAssistant($this->assistant);
    $runner->setThreadsKey($thread_id);
    return $runner;
  }

  /**
   * Tests that a turn with no text is not written to the history.
   *
   * @covers ::setAssistantMessage
   */
  #[Test]
  public function testEmptyAssistantMessageIsNotStored(): void {
    $thread_id = 'assistant_thread_test_0';
    $runner = $this->runner($thread_id);

    $runner->setAssistantMessage('');
    $runner->setAssistantMessage('   ');

    $this->assertSame([], $this->assistant->getChatMemory()->loadMessages($thread_id));

    $runner->setAssistantMessage('A real answer.');
    $messages = $this->assistant->getChatMemory()->loadMessages($thread_id);
    $this->assertCount(1, $messages);
    $this->assertSame('assistant', $messages[0]->getRole());
    $this->assertSame('A real answer.', $messages[0]->getText());
  }

  /**
   * Tests that the question survives a turn that made several tool calls.
   *
   * @covers ::setAssistantMessage
   */
  #[Test]
  public function testQuestionSurvivesMultiToolTurn(): void {
    $thread_id = 'assistant_thread_test_1';
    $runner = $this->runner($thread_id);
    $memory = $this->assistant->getChatMemory();

    $memory->appendMessages($thread_id, [
      new ChatMessage('user', 'What did we say about Myanmar?'),
    ]);
    // Three tool-calling turns, then the answer.
    $runner->setAssistantMessage('');
    $runner->setAssistantMessage('');
    $runner->setAssistantMessage('');
    $runner->setAssistantMessage('The Myanmar answer.');

    $roles = array_map(
      static fn ($message) => $message->getRole(),
      $memory->loadMessages($thread_id),
    );
    $this->assertSame(['user', 'assistant'], $roles);
  }

}
