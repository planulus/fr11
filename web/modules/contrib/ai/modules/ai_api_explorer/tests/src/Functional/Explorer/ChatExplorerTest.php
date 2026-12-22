<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Component\Utility\Html;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\TestFileCreationTrait;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\Dto\StructuredOutputSchema;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatInterface;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\StreamedChatMessageIteratorInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_test\Entity\AIMockProviderResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Chat explorer with the echo provider of the AI test module.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ChatExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use TestFileCreationTrait;
  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'ai_api_explorer'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/chat_generator';

  /**
   * The echo provider and model.
   */
  private const MODEL = 'echoai__gpt-test';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Sends a user message on the open page.
   */
  private function send(string $text, array $extra = []): void {
    $this->submitForm(['message' => $text, 'provider[provider_model]' => self::MODEL] + $extra, 'Send');
  }

  /**
   * Returns the stored chats.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface[]
   *   The chats.
   */
  private function chats(): array {
    return array_values(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Makes the echo provider answer one user message with a set response.
   */
  private function mockChat(string $text, array $response, ?StructuredOutputSchema $schema = NULL): void {
    $input = new ChatInput([new ChatMessage('user', $text)]);
    if ($schema) {
      $input->setChatStructuredJsonSchema($schema);
    }
    $request = $input->toArray();
    // The provider adds the keys a test leaves out, such as the timestamp.
    unset($request['messages'][0]['timestamp']);
    AIMockProviderResult::create([
      'label' => 'Chat explorer test',
      'operation_type' => 'chat',
      'mock_enabled' => TRUE,
      'request' => Yaml::encode($request),
      'response' => Yaml::encode($response),
    ])->save();
  }

  /**
   * Tests sending a message, the stored chat and its code.
   */
  public function testSend(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->elementExists('css', '.aie-chat .aie-chat__chats');
    $session->elementTextContains('css', '.aie-chat__thread .aie-empty', 'Start a conversation');
    // User is the default role; assistant and tool are in the same dropdown.
    $session->fieldValueEquals('role', 'user');
    $session->optionExists('role', 'Assistant');
    $session->optionExists('role', 'Tool');
    // Stream and tool running live in the settings, not in the composer.
    $session->elementNotExists('css', '.aie-chat__composer input[name="stream"]');
    $session->elementExists('css', '.aie-chat__settings input[name="stream"]');
    // With streaming on the answer shows while it comes in, and the setting
    // says so.
    $session->elementTextContains('css', '.aie-chat__settings .form-item--stream', 'The answer shows in the thread while the provider streams it.');

    $this->send("Hi it's me");
    $session->elementTextContains('css', '.aie-msg--user .aie-chat__bubble', "Hi it's me");
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', "Hello world! Input: Hi it's me.");
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__meta', 'EchoAI · gpt-test');
    $session->elementTextContains('css', '.aie-chat__head .aie-chat__title', "Hi it's me");

    $chats = $this->chats();
    $this->assertCount(1, $chats);
    $chat = $chats[0];
    $this->assertSame('chat_generator', $chat->getExplorer());
    $this->assertSame("Hi it's me", $chat->label());
    $this->assertCount(2, $chat->getInput()['messages']);
    $this->assertSame('echoai', $chat->getProvider());

    // The chat is listed, opens again, and its code sends the history.
    $this->drupalGet(self::PATH);
    $link = $session->elementExists('css', '.aie-chat__list a.aie-chat__item');
    $this->assertStringContainsString('chat=' . $chat->uuid(), $link->getAttribute('href'));
    $this->drupalGet(self::PATH, ['query' => ['chat' => $chat->uuid()]]);
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 2);
    $code = $this->codeFromElement($session->elementExists('css', '#aie-chat-php .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => ChatInterface::class,
      'output' => ChatOutput::class,
    ]);
    $this->assertStringContainsString("new ChatMessage('user', 'Hi it\\'s me'),", $code);
    $this->assertStringContainsString("chat(\$input, 'gpt-test', ['my_module']);", $code);

    // Another user does not get the chat.
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH, ['query' => ['chat' => $chat->uuid()]]);
    $session->elementNotExists('css', '.aie-chat__inner .aie-msg');
  }

  /**
   * Tests adding assistant and tool messages by hand.
   */
  public function testMessagesByHand(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm(['message' => 'What is 2 + 2?', 'role' => 'user'], 'Add to history');
    $this->submitForm(['message' => 'Let me check.', 'role' => 'assistant'], 'Add to history');
    $this->submitForm(['message' => '4', 'role' => 'tool', 'tool_call_id' => 'call_1'], 'Add to history');
    $session = $this->assertSession();
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 3);
    $session->elementTextContains('css', '.aie-msg--tool .aie-chat__note', 'result of call_1');
    $session->elementTextContains('css', '.aie-msg--tool', 'Added by hand');
    $session->elementNotExists('css', '.aie-chat__meta');
    $session->pageTextContains('The model has not seen these tool results yet.');

    $this->submitForm(['provider[provider_model]' => self::MODEL], 'Send results to model');
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 4);
    $session->elementTextContains('css', '.aie-msg--assistant:last-child .aie-chat__answer', 'Hello world! Input: What is 2 + 2?');
    $session->pageTextNotContains('The model has not seen these tool results yet.');
  }

  /**
   * Tests that an attached image is stored, sent and part of the code.
   */
  public function testAttachment(): void {
    $images = array_filter($this->getTestFiles('image'), fn (object $file) => str_ends_with($file->filename, '.png'));
    $image = reset($images);
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'message' => 'What is this?',
      'provider[provider_model]' => self::MODEL,
      'files[attachment]' => \Drupal::service('file_system')->realpath($image->uri),
    ], 'Send');
    $session = $this->assertSession();
    // The file shows with the message it belongs to, not in the composer.
    $session->elementTextContains('css', '.aie-msg--user a.aie-chat__file .aie-chat__file-name', $image->filename);
    $session->elementTextContains('css', '.aie-msg--user a.aie-chat__file .aie-chat__file-meta', 'image/png');
    $session->elementNotExists('css', '.aie-chat__composer a[href*="' . $image->filename . '"]');

    // The message keeps the file, and so does the chat.
    $chat = $this->chats()[0];
    $messages = $chat->getInput()['messages'];
    $this->assertCount(1, $messages[0]['files']);
    $files = $chat->getFiles();
    $this->assertCount(1, $files);
    $this->assertSame((int) $messages[0]['files'][0], (int) reset($files)->id());

    // The request to the model had the image.
    $request = Json::decode($session->elementExists('css', '[data-aie-chat-code-panel="request"] .aie-code__pre')->getText());
    $this->assertSame([$image->filename . ' (image/png)'], $request['messages'][0]['files']);

    // The code reads the file and adds it to the message.
    $code = $this->codeFromElement($session->elementExists('css', '#aie-chat-php .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => ChatInterface::class,
      'output' => ChatOutput::class,
    ]);
    $this->assertStringContainsString("\$file_1 = new ImageFile(file_get_contents('path/to/" . $image->filename . "'), 'image/png', '" . $image->filename . "');", $code);
    $this->assertStringContainsString("new ChatMessage('user', 'What is this?', [\$file_1]),", $code);

    // The stored chat opens again with its file.
    $this->drupalGet(self::PATH, ['query' => ['chat' => $chat->uuid()]]);
    $session->elementTextContains('css', '.aie-msg--user a.aie-chat__file .aie-chat__file-name', $image->filename);
  }

  /**
   * Tests deleting, editing, moving and running again from a message.
   */
  public function testMessageActions(): void {
    $this->drupalGet(self::PATH);
    $this->send('First');
    $session = $this->assertSession();
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 2);
    $session->elementExists('css', '[data-aie-chat-action="delete:1"]');

    $this->submitForm(['chat_action' => 'delete:1'], 'Apply message action');
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 1);

    $this->submitForm(['chat_action' => 'edit:0'], 'Apply message action');
    $session->pageTextContains('Editing message #1');
    $session->fieldValueEquals('message', 'First');
    $this->submitForm(['message' => 'Edited'], 'Save message');
    $session->elementTextContains('css', '.aie-msg--user .aie-chat__bubble', 'Edited');
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 1);

    $this->submitForm(['message' => 'Second', 'role' => 'user'], 'Add to history');
    $this->submitForm(['chat_action' => 'up:1'], 'Apply message action');
    $session->elementTextContains('css', '.aie-msg[data-aie-msg="0"] .aie-chat__bubble', 'Second');
    // Dragging sends "move" with the old and the new place.
    $session->elementExists('css', '.aie-msg[data-aie-msg="0"] [data-aie-chat-drag]');
    $this->submitForm(['chat_action' => 'move:0:1'], 'Apply message action');
    $session->elementTextContains('css', '.aie-msg[data-aie-msg="0"] .aie-chat__bubble', 'Edited');
    $this->submitForm(['chat_action' => 'move:1:0'], 'Apply message action');
    $session->elementTextContains('css', '.aie-msg[data-aie-msg="0"] .aie-chat__bubble', 'Second');

    $this->submitForm(['chat_action' => 'rerun:1', 'provider[provider_model]' => self::MODEL], 'Apply message action');
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 3);
    $session->elementTextContains('css', '.aie-msg[data-aie-msg="2"] .aie-chat__answer', 'Hello world! Input: Second.');

    $this->submitForm([], 'Clear messages');
    $session->elementNotExists('css', '.aie-chat__inner .aie-msg');
    // The stored chat is emptied too, so the messages do not come back.
    $chat = $this->chats()[0];
    $this->assertSame([], $chat->getInput()['messages']);
    $this->drupalGet(self::PATH, ['query' => ['chat' => $chat->uuid()]]);
    $session->elementNotExists('css', '.aie-chat__inner .aie-msg');
  }

  /**
   * Tests that an open edit follows its message when the history changes.
   */
  public function testEditFollowsMessage(): void {
    $this->drupalGet(self::PATH);
    foreach (['A', 'B', 'C'] as $text) {
      $this->submitForm(['message' => $text, 'role' => 'user'], 'Add to history');
    }
    $session = $this->assertSession();
    $this->submitForm(['chat_action' => 'edit:1'], 'Apply message action');
    $this->submitForm(['chat_action' => 'delete:0'], 'Apply message action');
    $session->pageTextContains('Editing message #1');
    $this->submitForm(['message' => 'B edited'], 'Save message');
    $this->assertSame(['B edited', 'C'], array_column($this->chats()[0]->getInput()['messages'], 'text'));

    // Deleting the message that is edited ends the edit.
    $this->submitForm(['chat_action' => 'edit:1'], 'Apply message action');
    $this->submitForm(['chat_action' => 'delete:1'], 'Apply message action');
    $session->pageTextNotContains('Editing message');
    $session->fieldValueEquals('message', '');
    $session->buttonExists('Add to history');
  }

  /**
   * Tests that Run again needs a user message to start from.
   */
  public function testRerunNeedsPrompt(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm(['message' => 'You are a pirate.', 'role' => 'assistant'], 'Add to history');
    $this->submitForm(['message' => 'Who are you?', 'role' => 'user'], 'Add to history');
    $session = $this->assertSession();
    $session->elementNotExists('css', '[data-aie-chat-action="rerun:0"]');
    $session->elementExists('css', '[data-aie-chat-action="rerun:1"]');

    $this->submitForm(['chat_action' => 'rerun:0', 'provider[provider_model]' => self::MODEL], 'Apply message action');
    $session->pageTextContains('There is no user message before this one to run again from.');
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 2);
    $this->assertCount(2, $this->chats()[0]->getInput()['messages']);
  }

  /**
   * Tests tool calls, run and shown, and the settings they come from.
   */
  public function testToolCalls(): void {
    $this->importChat([
      'messages' => [],
      'settings' => [
        'provider' => ['provider' => 'echoai', 'model' => 'gpt-test', 'config' => [], 'use_default' => FALSE],
        'tools' => ['ai:weather'],
        'tool_mode' => 'run',
      ],
    ]);
    $this->send('Weather?');
    $session = $this->assertSession();
    // The call is a row in the turn, with its result inside it.
    $call = '.aie-msg--assistant .aie-chat__call';
    $session->elementTextContains('css', $call . ' .aie-chat__fn-name', 'weather');
    $session->elementTextContains('css', $call . ' .aie-chat__fn-label', 'Weather');
    $session->elementTextContains('css', $call . ' .aie-chat__args', '"city": "test"');
    $session->elementNotExists('css', '.aie-msg--tool');
    // The echo provider sends "test" as the unit, which the tool refuses.
    $session->elementExists('css', $call . '.is-error[open]');
    $session->elementTextContains('css', $call . ' .aie-chat__out', 'Unit:');
    $session->elementTextContains('css', $call . ' .aie-chat__call-head', 'Validation failed');
    // A failed call offers to fix its arguments or send the error on.
    $session->elementExists('css', $call . ' .aie-chat__call-fail [data-aie-chat-action="args:1"]');
    $session->elementExists('css', $call . ' .aie-chat__call-fail [data-aie-chat-action="continue:2"]');

    $chat = $this->chats()[0];
    $messages = $chat->getInput()['messages'];
    $this->assertSame(['user', 'assistant', 'tool'], array_column($messages, 'role'));
    $this->assertSame('weather', $messages[1]['tool_calls'][0]['name']);
    $this->assertSame('invalid', $messages[2]['status']);
    $id = $messages[1]['tool_calls'][0]['id'];
    $this->assertSame($id, $messages[2]['tool_call_id']);

    // The code adds the tools through the service and their normalized
    // definitions, and runs the calls.
    $code = $this->codeFromElement($session->elementExists('css', '#aie-chat-php .aie-code__pre'));
    $this->assertValidCodeExample($code);
    $this->assertStringContainsString("foreach (['ai:weather'] as \$tool_id) {", $code);
    $this->assertStringContainsString("\$functions[] = \\Drupal::service('plugin.manager.ai.function_calls')->createInstance(\$tool_id)->normalize();", $code);
    $this->assertStringContainsString('$input->setChatTools(new ToolsInput($functions));', $code);
    $this->assertStringNotContainsString('\\Drupal::provider(', $code);
    $this->assertStringContainsString('ChatMessage::fromArray([', $code);

    // Editing the arguments runs the call again, in place of the old result.
    $this->submitForm(['chat_action' => 'args:1'], 'Apply message action');
    $session->pageTextContains('Editing message #2');
    $session->elementExists('css', 'textarea[name="tool_calls"][data-aie-chat-focus]');
    $this->assertStringContainsString('"city": "test"', $session->fieldExists('tool_calls')->getValue());
    $this->submitForm([
      'tool_calls' => Json::encode([
        ['id' => $id, 'name' => 'weather', 'arguments' => ['city' => 'London', 'country' => 'UK']],
      ]),
    ], 'Save message');
    $messages = $this->chats()[0]->getInput()['messages'];
    $this->assertSame(['user', 'assistant', 'tool'], array_column($messages, 'role'));
    $this->assertSame('London', $messages[1]['tool_calls'][0]['arguments']['city']);
    $this->assertSame('ok', $messages[2]['status']);
    $session->elementTextContains('css', $call . ' .aie-chat__out', '15°C');
    $session->elementNotExists('css', $call . '.is-error');

    // Invalid JSON keeps the calls as they were.
    $this->submitForm(['chat_action' => 'args:1'], 'Apply message action');
    $this->submitForm(['tool_calls' => '[not json'], 'Save message');
    $session->pageTextContains('The tool calls are not valid JSON');
    $this->assertSame('London', $this->chats()[0]->getInput()['messages'][1]['tool_calls'][0]['arguments']['city']);

    // The result goes to the model, which calls the tool again.
    $this->submitForm(['chat_action' => 'continue:2', 'provider[provider_model]' => self::MODEL], 'Apply message action');
    $roles = array_column($this->chats()[0]->getInput()['messages'], 'role');
    $this->assertSame(['user', 'assistant', 'tool', 'assistant'], array_slice($roles, 0, 4));

    // Only showing the call runs nothing.
    $this->submitForm(['tool_mode' => 'show'], 'Clear messages');
    $this->send('Again');
    $session->elementExists('css', $call);
    $session->elementTextContains('css', $call . ' .aie-chat__call-head', 'Not run');
    $session->elementNotExists('css', '.aie-msg--tool');
  }

  /**
   * Tests picking tools in the Tools tab, and leaving them out again.
   */
  public function testPickTools(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    // Tools sit in their groups as checkboxes, with name and plugin ID.
    $session->elementExists('css', '.aie-chat__settings details.aie-chat__tool-group');
    $session->elementNotExists('css', '.aie-chat__settings [data-drupal-selector*="tools-library"]');
    $weather = $session->elementExists('css', '.aie-chat__tool-row input[type="checkbox"][value="ai:weather"]');
    $row = $session->elementExists('xpath', '//input[@value="ai:weather"]/ancestor::*[contains(@class, "aie-chat__tool-row")][1]');
    $this->assertStringContainsString('Weather', $row->getText());
    $this->assertStringContainsString('ai:weather', $row->getText());
    $weather->check();
    $this->send('Weather?', ['tool_mode' => 'show']);
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__fn-name', 'weather');
    $this->assertSame(['ai:weather'], $this->chats()[0]->getInput()['tools']);
    // The picked tool stays picked in the rebuilt form.
    $session->checkboxChecked($session->elementExists('css', '.aie-chat__tool-row input[value="ai:weather"]')->getAttribute('id'));

    $session->elementExists('css', '.aie-chat__tool-row input[value="ai:weather"]')->uncheck();
    $this->send('Again');
    $this->assertSame([], $this->chats()[0]->getInput()['tools']);
    $session->elementNotExists('css', '.aie-msg--assistant:last-child .aie-chat__fn-name');
  }

  /**
   * Tests deleting chats from the list and the header.
   */
  public function testDeleteChat(): void {
    $this->drupalGet(self::PATH);
    $this->send('First chat');
    $first = $this->chats()[0];
    $this->drupalGet(self::PATH);
    $this->send('Second chat');
    $this->assertCount(2, $this->chats());
    $session = $this->assertSession();
    // Each stored chat has a delete button, and so does the open one.
    $session->elementExists('css', '.aie-chat__row [data-aie-chat-action="delete-chat:' . $first->uuid() . '"]');
    $session->elementExists('css', '.aie-chat__head .aie-chat__delete[data-aie-chat-confirm]');

    // Deleting another chat keeps the open one.
    $this->submitForm(['chat_action' => 'delete-chat:' . $first->uuid()], 'Apply message action');
    $session->pageTextContains('The chat was deleted.');
    // A full page shows the message once, at its top, not again in the chat.
    $this->assertSame(1, substr_count($this->getSession()->getPage()->getText(), 'The chat was deleted.'));
    $session->elementNotExists('css', '.aie-chat__inner [data-drupal-messages]');
    $this->assertCount(1, $this->chats());
    $session->elementTextContains('css', '.aie-msg--user .aie-chat__bubble', 'Second chat');
    $session->elementNotExists('css', '[data-aie-chat-action="delete-chat:' . $first->uuid() . '"]');

    // Deleting the open chat starts a new one.
    $open = $this->chats()[0];
    $this->submitForm(['chat_action' => 'delete-chat:' . $open->uuid()], 'Apply message action');
    $this->assertCount(0, $this->chats());
    $session->elementNotExists('css', '.aie-chat__inner .aie-msg');
    $session->elementTextContains('css', '.aie-chat__head .aie-chat__title', 'New chat');
    $session->elementNotExists('css', '.aie-chat__head .aie-chat__delete');

    // A chat of another user is not deleted.
    $this->send('Mine');
    $theirs = $this->chats()[0];
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['chat_action' => 'delete-chat:' . $theirs->uuid()], 'Apply message action');
    $session->pageTextContains('That chat no longer exists.');
    $this->assertCount(1, $this->chats());
  }

  /**
   * Imports a chat on a fresh page.
   */
  private function importChat(array $data, string $mode = 'new', bool $settings = TRUE): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'import_json' => Json::encode($data),
      'import_mode' => $mode,
      'import_settings' => $settings,
    ], 'Import');
  }

  /**
   * Tests that an exported chat imports again, and broken JSON is refused.
   */
  public function testExportAndImport(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm(['system' => 'Be brief.'], 'Add to history');
    $this->send('Hello');
    $export = $this->assertSession()->elementExists('css', '[data-aie-export]')->getAttribute('data-aie-export');
    $data = Json::decode($export);
    $this->assertSame('ai_api_explorer_chat', $data['format']);
    $this->assertSame('Be brief.', $data['system']);
    $this->assertSame(['user', 'assistant'], array_column($data['messages'], 'role'));
    $this->assertArrayNotHasKey('raw', $data['messages'][1]['meta']);

    $this->importChat($data);
    $session = $this->assertSession();
    $session->pageTextContains('Imported 2 messages.');
    $session->elementTextContains('css', '.aie-msg--system .aie-chat__system', 'Be brief.');
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 3);
    $this->assertCount(2, $this->chats());

    // A plain list of messages in the OpenAI shape works too.
    $this->importChat([
      ['role' => 'system', 'content' => 'You are terse.'],
      ['role' => 'user', 'content' => 'Hi'],
    ], 'new', TRUE);
    $session->elementTextContains('css', '.aie-msg--system', 'You are terse.');
    $session->elementTextContains('css', '.aie-msg--user', 'Hi');

    $this->importChat(['nothing' => TRUE]);
    $session->pageTextContains('The JSON has no list of messages.');
  }

  /**
   * Tests that every untrusted text of a chat shows as text, not markup.
   *
   * An imported chat can come from anyone, so it carries the payloads in
   * every field a message has: the system prompt, user and assistant text,
   * tool calls and their results, and the model facts under an answer.
   */
  public function testMarkupShowsAsText(): void {
    $text = self::xssText();
    $this->importChat([
      'system' => self::xssText('System'),
      'messages' => [
        ['role' => 'user', 'text' => self::xssText('User')],
        [
          'role' => 'assistant',
          'text' => self::xssText('Assistant'),
          'meta' => ['provider' => $text, 'model' => $text, 'finish' => $text, 'usage' => ['input' => 3, 'output' => 5]],
          'tool_calls' => [['id' => $text, 'name' => $text, 'arguments' => ['city' => $text]]],
        ],
        ['role' => 'tool', 'text' => self::xssText('Tool'), 'tool_call_id' => $text, 'tool_name' => $text],
      ],
      'settings' => ['tools' => [$text], 'schema' => $text, 'guardrail_set' => $text],
    ]);
    $session = $this->assertSession();
    $session->pageTextContains('Imported 3 messages.');
    $chat = $this->chats()[0];
    $assert = function () use ($text): void {
      // The title is the start of the first user message.
      $title = array_slice(self::xssPayloads(), 0, 2);
      $this->assertXssShownAsText('.aie-chat__head .aie-chat__title', $title);
      $this->assertXssShownAsText('.aie-chat__list .aie-chat__item-title', $title);
      $this->assertXssShownAsText('.aie-msg--system .aie-chat__system');
      $this->assertXssShownAsText('.aie-msg--user .aie-chat__bubble');
      $this->assertXssShownAsText('.aie-msg--assistant .aie-chat__answer');
      $this->assertXssShownAsText('.aie-msg--assistant .aie-chat__meta');
      $this->assertStringContainsString('finish: ' . $text, $this->assertSession()->elementExists('css', '.aie-msg--assistant .aie-chat__meta')->getText());
      $this->assertXssShownAsText('.aie-msg--assistant .aie-chat__call .aie-chat__fn-name');
      $this->assertXssShownAsText('.aie-msg--assistant .aie-chat__call .aie-chat__call-id');
      // Arguments show as JSON, which puts a backslash before quotes.
      $arguments = [...array_slice(self::xssPayloads(), 0, 2), self::xssUrl()];
      $this->assertXssShownAsText('.aie-msg--assistant .aie-chat__args', $arguments);
      // The result shows in the row of its call.
      $this->assertXssShownAsText('.aie-msg--assistant .aie-chat__call .aie-chat__out');
      $this->assertSame(self::xssText('System'), $this->assertSession()->fieldExists('system')->getValue());
      $this->assertNoXss();

      // The export gets the texts back as they were.
      $export = Json::decode($this->assertSession()->elementExists('css', '[data-aie-export]')->getAttribute('data-aie-export'));
      $this->assertSame(self::xssText('System'), $export['system']);
      $this->assertSame([self::xssText('User'), self::xssText('Assistant'), self::xssText('Tool')], array_column($export['messages'], 'text'));
      $this->assertSame($text, $export['messages'][1]['tool_calls'][0]['name']);
      $this->assertSame($text, $export['messages'][2]['tool_call_id']);

      $code = $this->codeFromElement($this->assertSession()->elementExists('css', '#aie-chat-php .aie-code__pre'));
      $this->assertValidCodeExample($code);
      $this->assertStringContainsString(var_export(self::xssText('User'), TRUE), $code);
      $this->assertStringContainsString(var_export(self::xssText('System'), TRUE), $code);
    };
    $assert();
    // The same when the stored chat opens again.
    $this->drupalGet(self::PATH, ['query' => ['chat' => $chat->uuid()]]);
    $assert();

    // A message sent to the model, and its answer.
    $this->send(self::xssText('Sent'));
    $this->assertXssShownAsText('.aie-msg[data-aie-msg="3"] .aie-chat__bubble');
    // Echoai answers with the first message, which it filters itself.
    $this->assertSession()->elementTextContains('css', '.aie-msg[data-aie-msg="4"] .aie-chat__answer', 'Hello world! Input: User <img src="x">');
    $this->assertNoXss();
  }

  /**
   * Tests that an imported chat with values of the wrong type still opens.
   */
  public function testImportWrongTypes(): void {
    $this->importChat([
      'system' => ['not', 'text'],
      'messages' => [
        ['role' => 'user', 'text' => ['not', 'text']],
        [
          'role' => 'assistant',
          'text' => 'Answer',
          'meta' => [
            'provider' => [],
            'model' => 5,
            'finish' => [],
            'duration' => 'soon',
            'usage' => ['input' => [], 'output' => 'x'],
          ],
          'tool_calls' => 'none',
        ],
        ['role' => 'tool', 'text' => 'Result', 'tool_call_id' => [], 'tool_name' => [], 'status' => []],
      ],
      'settings' => [
        'provider' => 'echoai',
        'tools' => 'ai:weather',
        'tool_mode' => [],
        'stream' => 'yes',
        'structured' => [],
        'schema' => [],
        'guardrail_set' => [],
      ],
    ]);
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->pageTextContains('Imported 3 messages.');
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', 'Answer');
    $session->elementTextContains('css', '.aie-msg--tool .aie-chat__out', 'Result');
    $this->drupalGet(self::PATH, ['query' => ['chat' => $this->chats()[0]->uuid()]]);
    $session->statusCodeEquals(200);
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', 'Answer');
  }

  /**
   * Tests the system prompt and the request the last turn sent.
   */
  public function testSystemPromptAndRequest(): void {
    $this->drupalGet(self::PATH);
    $this->send('Hello', ['system' => 'You are a test.']);
    $session = $this->assertSession();
    $session->elementTextContains('css', '.aie-msg--system', 'Sent before the history');
    $request = Json::decode($session->elementExists('css', '[data-aie-chat-code-panel="request"] .aie-code__pre')->getText());
    $this->assertSame('gpt-test', $request['model']);
    $this->assertSame('You are a test.', $request['system_prompt']);
    $this->assertSame('Hello', $request['messages'][0]['text']);
    // The Code tab also has the normalized and the raw answer.
    $normalized = Json::decode($session->elementExists('css', '[data-aie-chat-code-panel="normalized"] .aie-code__pre')->getText());
    $this->assertSame('assistant', $normalized['role']);
    $this->assertStringContainsString('Hello world! Input: Hello.', $normalized['text']);
    $session->elementExists('css', '[data-aie-chat-code-panel="raw"] .aie-code__pre');
    $session->elementExists('css', '[data-aie-view-switch="chat-code"] [data-aie-view="normalized"]');
    $session->elementExists('css', '[data-aie-chat-code-panel="raw"][data-aie-view-pane="chat-code:raw"]');
  }

  /**
   * Tests that Render Markdown shows HTML and keeps the raw text.
   */
  public function testRenderMarkdown(): void {
    $session = $this->assertSession();
    $markdown = "# Title\n\nSome **bold** text.\n\n| Name | Status |\n| --- | --- |\n| Example | ~~Old~~ |\n\n- [x] Done\n- [ ] Pending";
    $this->mockChat('Give me markdown', [
      'normalized' => ['role' => 'assistant', 'text' => $markdown],
      'rawOutput' => [],
    ]);

    // Off by default, so the Markdown shows as the text it is.
    $this->drupalGet(self::PATH);
    $this->send('Give me markdown');
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', '# Title');
    $session->elementNotExists('css', '.aie-msg--assistant .aie-chat__answer h1');

    // On, the same answer renders as HTML.
    $this->drupalGet(self::PATH);
    $this->send('Give me markdown', ['markdown' => TRUE]);
    $session->elementExists('css', '.aie-msg--assistant .aie-chat__answer--markdown h1');
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer--markdown h1', 'Title');
    $session->elementExists('css', '.aie-msg--assistant .aie-chat__answer--markdown strong');
    $session->elementTextContains('css', '.aie-chat__answer--markdown table th', 'Name');
    $session->elementTextContains('css', '.aie-chat__answer--markdown td del', 'Old');
    $session->elementExists('css', '.aie-chat__answer--markdown [aria-label="Completed task"]');
    $session->elementExists('css', '.aie-chat__answer--markdown [aria-label="Incomplete task"]');
    $this->assertSame($markdown, $session->elementExists('css', '.aie-msg--assistant [data-aie-copy-text]')->getAttribute('data-aie-copy-text'));

    // The stored history keeps the raw Markdown, so copy, export and the next
    // request still carry what the model actually returned.
    $chats = $this->chats();
    $texts = array_column(end($chats)->getInput()['messages'], 'text');
    $this->assertContains($markdown, $texts);
    $this->assertTrue(end($chats)->getInput()['markdown']);

    // Reopening and importing the export retain both the setting and raw text.
    $this->drupalGet(self::PATH, ['query' => ['chat' => end($chats)->uuid()]]);
    $session->checkboxChecked('markdown');
    $export = Json::decode($session->elementExists('css', '[data-aie-export]')->getAttribute('data-aie-export'));
    $this->assertTrue($export['settings']['markdown']);
    $this->assertSame($markdown, $export['messages'][1]['text']);
    $this->importChat($export);
    $session->checkboxChecked('markdown');
    $session->elementExists('css', '.aie-chat__answer--markdown h1');

    // A further request sends the original answer back to the provider.
    $this->send('Continue', ['markdown' => TRUE]);
    $chats = $this->chats();
    $messages = end($chats)->getInput()['messages'];
    $this->assertSame($markdown, end($messages)['meta']['request']['messages'][1]['text']);

    // An unchecked checkbox must override the stored TRUE value.
    $this->send('Plain again', ['markdown' => FALSE]);
    $session->checkboxNotChecked('markdown');
    $session->elementNotExists('css', '.aie-chat__answer--markdown');
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', '# Title');
    $chats = $this->chats();
    $this->assertFalse(end($chats)->getInput()['markdown']);
  }

  /**
   * Tests that hostname filtering preserves Markdown before it is rendered.
   */
  #[DataProvider('hostnameFilteredMarkdownProvider')]
  public function testRenderMarkdownPreservesFilteredFormatting(string $markdown, string $selector, string $expected): void {
    $this->mockChat('Preserve Markdown formatting', [
      'normalized' => ['role' => 'assistant', 'text' => $markdown],
      'rawOutput' => [],
    ]);
    $this->drupalGet(self::PATH);
    $this->send('Preserve Markdown formatting', ['markdown' => TRUE]);
    $session = $this->assertSession();
    $element = $session->elementExists('css', '.aie-chat__answer--markdown ' . $selector);
    $this->assertSame($expected, Html::decodeEntities($element->getHtml()));
    $this->assertSame($markdown, $this->chats()[0]->getInput()['messages'][1]['text']);
    $this->assertSame($markdown, $session->elementExists('css', '.aie-msg--assistant [data-aie-copy-text]')->getAttribute('data-aie-copy-text'));
    $export = Json::decode($session->elementExists('css', '[data-aie-export]')->getAttribute('data-aie-export'));
    $this->assertSame($markdown, $export['messages'][1]['text']);
  }

  /**
   * Provides Markdown formatting cases for hostname filtering.
   */
  public static function hostnameFilteredMarkdownProvider(): array {
    return [
      'blockquote' => [
        "> Quoted update\n\n```php\n<?php\n\$ready = TRUE;\n```",
        'blockquote p',
        'Quoted update',
      ],
      'HTML code' => [
        "```html\n<!DOCTYPE html>\n<html>\n<body>Example</body>\n</html>\n```",
        'code.language-html',
        "<!DOCTYPE html>\n<html>\n<body>Example</body>\n</html>\n",
      ],
      'PHP code' => [
        "```php\n<?php\n\$ready = TRUE;\n```",
        'code.language-php',
        "<?php\n\$ready = TRUE;\n",
      ],
    ];
  }

  /**
   * Provides answer rendering modes for structured output.
   */
  public static function markdownModes(): array {
    return ['plain' => [FALSE], 'Markdown' => [TRUE]];
  }

  /**
   * Tests that rendered Markdown is filtered for XSS.
   */
  public function testRenderMarkdownFiltersXss(): void {
    $hostile = "Hello\n\n<script>alert(1)</script>\n\n<img src=x onerror=\"alert(2)\">";
    $this->mockChat('Be hostile', [
      'normalized' => ['role' => 'assistant', 'text' => $hostile],
      'rawOutput' => [],
    ]);
    $this->drupalGet(self::PATH);
    $this->send('Be hostile', ['markdown' => TRUE]);
    $answer = $this->assertSession()->elementExists('css', '.aie-msg--assistant .aie-chat__answer--markdown');
    $html = $answer->getHtml();
    $this->assertStringNotContainsString('<script', $html);
    $this->assertStringNotContainsString('onerror', $html);
  }

  /**
   * Tests the landmarks, tabs and dialogs of the layout.
   */
  public function testLayout(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    // The three regions have a role and a heading that names them.
    $session->elementExists('css', '#aie-chat-chats[role="complementary"][aria-labelledby="aie-chat-chats-title"] h2#aie-chat-chats-title');
    $session->elementExists('css', '.aie-chat__thread[role="region"][aria-labelledby="aie-chat-title"]');
    $session->elementExists('css', '#aie-chat-settings[role="region"] h2#aie-chat-settings-title');
    // The drawer toggles say what they open and whether it is open.
    $session->elementExists('css', '.aie-chat__show-chats[aria-controls="aie-chat-chats"][aria-expanded="false"]');
    $session->elementExists('css', '.aie-chat__show-settings[aria-controls="aie-chat-settings"][aria-expanded="false"]');
    // Each tab controls its panel, and only the selected tab is in the tab
    // order.
    foreach (['model' => '0', 'tools' => '-1', 'output' => '-1', 'code' => '-1'] as $tab => $tabindex) {
      $session->elementExists('css', '#aie-chat-tab-' . $tab . '[role="tab"][aria-controls="aie-chat-panel-' . $tab . '"][tabindex="' . $tabindex . '"]');
      $session->elementExists('css', '#aie-chat-panel-' . $tab . '[role="tabpanel"][aria-labelledby="aie-chat-tab-' . $tab . '"]');
    }
    // The chats list has quiet actions in its head, not boxed buttons.
    $session->elementExists('css', '.aie-chat__chats-head a.aie-chat__new');
    $session->elementExists('css', '.aie-chat__chats-head [data-aie-dialog-open="aie-chat-import"]');
    // The system instructions are edited in a dialog, the panel shows a
    // preview.
    $session->elementExists('css', '#aie-chat-panel-model [data-aie-chat-system-preview][data-aie-dialog-open="aie-chat-system"]');
    $session->elementExists('css', 'dialog#aie-chat-system textarea[name="system"][data-mdxeditor]');
    $session->elementTextContains('css', 'dialog#aie-chat-system h2', 'Edit system instructions');
    $session->elementExists('css', 'dialog#aie-chat-system [data-aie-chat-system-save]');
    // The model settings open in a dialog; the panel keeps the model.
    $session->elementExists('css', '#aie-chat-panel-model select[name="provider[provider_model]"]');
    $session->elementExists('css', '#aie-chat-panel-model [data-aie-chat-config-summary] [data-aie-dialog-open="aie-chat-config"]');
    $session->elementsCount('css', 'dialog#aie-chat-config', 1);
    // The schema editor shows only while structured output is on.
    $schema = $session->elementExists('xpath', '//*[@id="aie-chat-panel-output"]//input[@name="schema"]/ancestor::*[@data-drupal-states][1]');
    $this->assertSame(['visible' => [':input[name="structured"]' => ['checked' => TRUE]]], Json::decode($schema->getAttribute('data-drupal-states')));
    $this->submitForm(['provider[provider_model]' => self::MODEL], 'Clear messages');
    $session->elementExists('css', 'dialog#aie-chat-config [name^="provider[config]"]');
    $session->elementsCount('css', 'dialog#aie-chat-config', 1);
  }

  /**
   * Tests that an answer cut off by the token limit says so.
   */
  public function testCutOffAnswer(): void {
    $this->mockChat('Long story', [
      'normalized' => ['role' => 'assistant', 'text' => 'Once upon a'],
      'rawOutput' => [],
      'metadata' => ['finish_reason' => 'length'],
      'tokenUsage' => ['input' => 5, 'output' => 3, 'total' => 8],
    ]);
    $this->mockChat('Short story', [
      'normalized' => ['role' => 'assistant', 'text' => 'The end.'],
      'rawOutput' => [],
      'metadata' => ['finish_reason' => 'stop'],
    ]);
    $this->drupalGet(self::PATH);
    $this->send('Long story');
    $session = $this->assertSession();
    // The test provider sends a default Max Tokens, which the note names.
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__cutoff', 'The answer stopped at the limit of');
    // The note names the button that opens the settings, as the panel does.
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__cutoff', 'Raise it under Model › All model settings');
    $session->elementTextContains('css', '#aie-chat-panel-model [data-aie-dialog-open="aie-chat-config"]', 'All model settings');
    $this->send('Short story');
    $session->elementsCount('css', '.aie-chat__cutoff', 1);
  }

  /**
   * Tests that a structured answer is checked against its schema.
   */
  #[DataProvider('markdownModes')]
  public function testStructuredOutput(bool $markdown): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'use ai json schema generator']));
    $schema = [
      'type' => 'object',
      'properties' => ['answer' => ['type' => 'string']],
      'required' => ['answer'],
    ];
    $this->mockChat('Answer in JSON', [
      'normalized' => ['role' => 'assistant', 'text' => '{"answer": "Yes"}'],
      'rawOutput' => [],
    ], new StructuredOutputSchema(json_schema: $schema, name: 'answer', description: '', strict: FALSE));
    // The schema editor keeps its value in a hidden input, so import it.
    $this->importChat([
      'messages' => [],
      'settings' => [
        'structured' => TRUE,
        'markdown' => $markdown,
        'schema' => Json::encode(['name' => 'answer', 'schema' => $schema]),
      ],
    ]);
    $this->send('Answer in JSON');
    $session = $this->assertSession();
    $session->elementTextContains('css', '.aie-msg--assistant .aie-code__pre', '"answer": "Yes"');
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__schema', 'Matches the schema');
    $session->pageTextNotContains('Sent without a schema');
    $session->elementTextContains('css', '.aie-chat__item.is-current .aie-chat__item-meta', 'JSON schema');
    // "Create with AI" can start from the last answer.
    $this->assertSame('{"answer": "Yes"}', $session->elementExists('css', '[data-ai-json-schema-answer]')->getAttribute('data-ai-json-schema-answer'));
    // The code passes the schema in the constructor's order: name,
    // description, strict, schema.
    $code = $this->codeFromElement($session->elementExists('css', '#aie-chat-php .aie-code__pre'));
    $this->assertValidCodeExample($code);
    $this->assertStringContainsString("new StructuredOutputSchema('answer', NULL, FALSE, [", $code);

    // The echo answer is plain text, which is not the object the schema asks
    // for.
    $this->send('Not JSON');
    $session->elementTextContains('css', '.aie-msg--assistant:last-child .aie-chat__schema', 'Does not match the schema');
  }

  /**
   * Tests that a turn sent without a usable schema says so.
   *
   * With structured output on, an empty schema, broken JSON, JSON without a
   * schema or properties key, or a full schema with an empty schema in it
   * sends no schema.
   */
  public function testStructuredOutputWithoutSchema(): void {
    $session = $this->assertSession();
    $schemas = [
      '',
      '{"name": "answer"',
      '{"type": "object"}',
      '{"name": "answer", "strict": true, "schema": {}}',
    ];
    foreach ($schemas as $schema) {
      $this->importChat([
        'messages' => [],
        'settings' => ['structured' => TRUE, 'schema' => $schema],
      ]);
      $this->send('Answer in JSON');
      $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__schema', 'Sent without a schema');
      // Only a chat that sent a schema is labelled with it.
      $session->elementTextContains('css', '.aie-chat__item.is-current .aie-chat__item-meta', '2 messages');
      $session->elementTextNotContains('css', '.aie-chat__item.is-current .aie-chat__item-meta', 'JSON schema');
    }
    $chats = $this->chats();
    $this->assertCount(count($schemas), $chats);
    foreach ($chats as $chat) {
      $answer = $chat->getInput()['messages'][1];
      $this->assertTrue($answer['schema_missing']);
      $this->assertArrayNotHasKey('schema_errors', $answer);
      $this->assertArrayNotHasKey('structured_output', $answer['meta']['request']);
    }

    // A streamed answer keeps the mark when the browser sends it back.
    $edit = [
      'message' => 'Stream me',
      'stream' => TRUE,
      'structured' => TRUE,
      'provider[provider_model]' => self::MODEL,
    ];
    $this->drupalGet(self::PATH);
    $this->submitForm($edit, 'Stream answer');
    [, $json] = explode("\naie-stream-end", $this->getSession()->getPage()->getContent(), 2);
    $this->assertTrue(Json::decode($json)['schema_missing']);
    $this->drupalGet(self::PATH);
    $this->submitForm($edit + ['streamed_answer' => $json], 'Add streamed answer');
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__schema', 'Sent without a schema');
  }

  /**
   * Tests the token usage and metadata a turn shows.
   */
  public function testUsage(): void {
    $this->mockChat('Count', [
      'normalized' => ['role' => 'assistant', 'text' => 'Counted.'],
      'rawOutput' => ['id' => 'mock'],
      'metadata' => ['finish_reason' => 'stop'],
      'tokenUsage' => ['input' => 12, 'output' => 3, 'total' => 15],
    ]);
    $this->drupalGet(self::PATH);
    $this->send('Count');
    $session = $this->assertSession();
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', 'Counted.');
    $details = '.aie-msg--assistant .ai-response-metadata';
    $session->elementTextContains('css', $details, 'Input tokens');
    $session->elementTextContains('css', $details, '12');
    $session->elementTextContains('css', $details, 'Finish reason');
    $this->assertSame(15, $this->chats()[0]->getInput()['messages'][1]['meta']['usage']['total']);
    $session->elementExists('css', '.aie-msg--assistant .aie-chat__raw');
  }

  /**
   * Tests that an empty raw output does not show as a raw response.
   */
  public function testEmptyRawOutput(): void {
    $this->mockChat('No raw', [
      'normalized' => ['role' => 'assistant', 'text' => 'Answered.'],
      'rawOutput' => [],
    ]);
    $this->drupalGet(self::PATH);
    $this->send('No raw');
    $session = $this->assertSession();
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', 'Answered.');
    $session->elementNotExists('css', '.aie-msg--assistant .aie-chat__raw');
    $session->elementTextContains('css', '[data-aie-chat-code-panel="raw"]', 'The provider returned no raw response.');
    $this->assertSame('', $this->chats()[0]->getInput()['messages'][1]['meta']['raw']);
  }

  /**
   * Tests the two requests behind live streaming.
   *
   * The browser posts to "Stream answer", shows the text as it comes, and
   * sends the answer at the end of the stream back with "Add streamed
   * answer".
   */
  public function testStreaming(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'message' => 'Stream me',
      'stream' => TRUE,
      'provider[provider_model]' => self::MODEL,
    ], 'Stream answer');
    // The browser sends a random end marker; without one the default ends
    // the text.
    $body = $this->getSession()->getPage()->getContent();
    [$text, $json] = explode("\naie-stream-end", $body, 2);
    $this->assertStringContainsString('Hello world! Input: Stream me.', $text);
    $answer = Json::decode($json);
    $this->assertSame('assistant', $answer['role']);
    $this->assertSame($text, $answer['text']);
    $this->assertSame('gpt-test', $answer['meta']['model']);
    $this->assertTrue($answer['meta']['request']['stream']);
    // Streaming stores nothing; the answer comes back in the next request.
    $this->assertCount(0, $this->chats());

    // The browser sends the answer back, here with markup and an unknown key.
    $answer['text'] = '<b>Streamed</b> answer';
    $answer['injected'] = 'dropped';
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'message' => 'Stream me',
      'stream' => TRUE,
      'provider[provider_model]' => self::MODEL,
      'streamed_answer' => Json::encode($answer),
    ], 'Add streamed answer');
    $session = $this->assertSession();
    $session->elementTextContains('css', '.aie-msg--user .aie-chat__bubble', 'Stream me');
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', '<b>Streamed</b> answer');
    $session->elementTextContains('css', '.aie-msg--assistant .aie-chat__meta', 'EchoAI · gpt-test');
    $messages = $this->chats()[0]->getInput()['messages'];
    $this->assertSame(['user', 'assistant'], array_column($messages, 'role'));
    $this->assertArrayNotHasKey('injected', $messages[1]);

    // The code reads the token usage from the stream once it has ended: the
    // output of a streamed call has none.
    $code = $this->codeFromElement($session->elementExists('css', '#aie-chat-php .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => ChatInterface::class,
      'output' => ChatOutput::class,
      'stream' => StreamedChatMessageIteratorInterface::class,
    ]);
    $this->assertStringContainsString('$input->setStreamedOutput(TRUE);', $code);
    $this->assertStringContainsString('foreach ($stream as $chunk) {', $code);
    $this->assertStringContainsString('$usage = $stream->reconstructChatOutput()->getTokenUsage()->toArray();', $code);
    $this->assertStringNotContainsString('$output->getTokenUsage()', $code);
  }

  /**
   * Tests that a streamed answer with tool calls runs them.
   */
  public function testStreamedToolCalls(): void {
    $this->importChat([
      'messages' => [],
      'settings' => ['tools' => ['ai:weather'], 'tool_mode' => 'run'],
    ]);
    $answer = [
      'role' => 'assistant',
      'text' => '',
      'tool_calls' => [['id' => 'call_9', 'name' => 'weather', 'arguments' => ['city' => 'London', 'country' => 'UK']]],
      'meta' => ['provider' => 'echoai', 'model' => 'gpt-test'],
    ];
    $this->submitForm([
      'message' => 'Weather in London?',
      'provider[provider_model]' => self::MODEL,
      'streamed_answer' => Json::encode($answer),
    ], 'Add streamed answer');
    $session = $this->assertSession();
    $session->elementTextContains('css', '.aie-chat__call[data-aie-chat-call="call_9"] .aie-chat__out', '15°C');
  }

  /**
   * Tests that nothing is stored while history is off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->drupalGet(self::PATH);
    $this->send('One');
    $this->send('Two');
    $session = $this->assertSession();
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 4);
    $session->pageTextContains('History is off');
    // Only the open chat is listed, so there is nothing to search.
    $session->elementExists('css', '.aie-chat__chats--compact');
    $session->elementNotExists('css', '[data-aie-chat-search]');
    $this->assertCount(0, $this->chats());
    $this->drupalGet(self::PATH);
    $session->elementNotExists('css', '.aie-chat__inner .aie-msg');
  }

  /**
   * Tests that a failed call shows its error and is stored as failed.
   */
  public function testFailedCall(): void {
    // A normalized message that is not an array makes the provider throw.
    $this->mockChat('Break it', ['normalized' => 'broken']);
    $this->drupalGet(self::PATH);
    $this->send('Break it');
    $session = $this->assertSession();
    $session->elementTextContains('css', '.aie-msg--assistant .aie-run-error', 'must be of type array');
    $chat = $this->chats()[0];
    $this->assertSame(ExplorerRunStatus::Error, $chat->getStatus());

    // Retry sits next to the error and asks again in its place.
    $session->elementExists('css', '.aie-run-error [data-aie-chat-action="retry:1"]');
    $this->submitForm(['chat_action' => 'retry:1', 'provider[provider_model]' => self::MODEL], 'Apply message action');
    $session->elementsCount('css', '.aie-chat__inner .aie-msg', 2);
    $session->elementsCount('css', '.aie-run-error', 1);
    $this->assertCount(2, $this->chats()[0]->getInput()['messages']);
  }

  /**
   * A schema that references another document is refused before sending.
   */
  public function testExternalSchemaReferenceRejected(): void {
    $this->importChat([
      'messages' => [],
      'settings' => [
        'structured' => TRUE,
        'schema' => Json::encode([
          'name' => 'answer',
          'schema' => ['type' => 'object', 'properties' => ['a' => ['$ref' => 'http://127.0.0.1:1/schema.json']]],
        ]),
      ],
    ]);
    $this->send('Hi');
    $session = $this->assertSession();
    $session->pageTextContains('The schema has a $ref to another document');
    $session->elementNotExists('css', '.aie-msg--assistant');
  }

}
