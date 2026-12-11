<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\Core\Form\FormState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Kernel tests for the "ai_integration_eca_execute_chat"-action plugin.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ChatTest extends AiActionTestBase {

  /**
   * The chat input the provider was called with, once one has been captured.
   *
   * @var \Drupal\ai\OperationType\Chat\ChatInput|null
   */
  protected ?ChatInput $capturedInput = NULL;

  /**
   * Records the chat input on its way to the provider.
   *
   * The Echo AI provider only echoes the first message and the provider
   * configuration back, so the system prompt, which is neither, can only be
   * observed on the request itself.
   */
  protected function captureChatInput(): void {
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event): void {
        $input = $event->getInput();
        if ($input instanceof ChatInput) {
          $this->capturedInput = $input;
        }
      }
    );
  }

  /**
   * Test action-plugin with all options provided.
   */
  public function testAllOptions(): void {
    $this->captureChatInput();
    // Token result name.
    $tokenResultName = $this->randomMachineName();
    // Token input name.
    $tokenInputName = $this->randomMachineName();
    $tokenInputValue = [$this->randomMachineName() => $this->randomMachineName()];
    $this->tokenService->addTokenData($tokenInputName, $tokenInputValue);
    // Prompt.
    $prompt = sprintf('%s [%s]', $this->randomMachineName(), $tokenInputName);
    // System prompt, carrying a token of its own.
    $systemPrompt = sprintf('You are %s [%s]', $this->randomMachineName(), $tokenInputName);
    // Model config.
    $config = [
      'max_tokens' => 2023,
      'temperature' => 0.5,
    ];

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'system_prompt' => $systemPrompt,
      'prompt' => $prompt,
      'config' => Yaml::dump($config),
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $output = $this->tokenService->replace(sprintf('[%s]', $tokenResultName));
    // Assert that the hardcoded string of Echo AI is present.
    $this->assertStringContainsString('Hello world!', $output);
    // Assert that the given data is present.
    $this->assertStringContainsString(reset($tokenInputValue), $output);
    // Assert that the input token name is not present.
    $this->assertStringNotContainsString($tokenInputName, $output);
    // Assert that config is present.
    $this->assertStringContainsString(json_encode($config), $output);

    // The system prompt is set as such on the request, with its tokens
    // replaced, and is not appended to the messages.
    $this->assertInstanceOf(ChatInput::class, $this->capturedInput);
    $captured = $this->capturedInput->getSystemPrompt();
    $this->assertStringStartsWith('You are ', $captured);
    $this->assertStringContainsString(reset($tokenInputValue), $captured);
    $this->assertStringNotContainsString($tokenInputName, $captured);
    $this->assertCount(1, $this->capturedInput->getMessages());
    $this->assertSame('user', $this->capturedInput->getMessages()[0]->getRole());
  }

  /**
   * Test action-plugin with necessary options provided.
   */
  public function testNecessaryOptions(): void {
    $this->captureChatInput();
    // Token result name.
    $tokenResultName = $this->randomMachineName();
    // Prompt.
    $prompt = $this->randomMachineName();
    // System prompt.
    $systemPrompt = 'You are a helpful assistant.';

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'system_prompt' => $systemPrompt,
      'prompt' => $prompt,
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $output = $this->tokenService->replace(sprintf('[%s]', $tokenResultName));
    // Assert that the hardcoded string of Echo AI is present.
    $this->assertStringContainsString('Hello world!', $output);
    // Assert that the prompt is present.
    $this->assertStringContainsString($prompt, $output);
    // Assert that the system prompt is set on the request.
    $this->assertInstanceOf(ChatInput::class, $this->capturedInput);
    $this->assertSame($systemPrompt, $this->capturedInput->getSystemPrompt());
  }

  /**
   * An action without a system prompt sends a request without one.
   */
  public function testWithoutSystemPrompt(): void {
    $this->captureChatInput();
    $tokenResultName = $this->randomMachineName();

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $this->assertInstanceOf(ChatInput::class, $this->capturedInput);
    $this->assertSame('', $this->capturedInput->getSystemPrompt());
  }

  /**
   * The legacy keys in the model configuration are plain provider settings.
   *
   * Until the "System prompt" field existed, a system prompt had to be typed
   * into the model configuration as "system_name" and "system_prompt", where
   * the action picked it up again. Both keys are now nothing but provider
   * configuration: they neither produce a system prompt nor are they excused
   * from the validation of that field any more.
   *
   * @see ai_integration_eca_post_update_chat_system_prompt()
   */
  public function testLegacyModelConfigIsProviderConfigurationOnly(): void {
    $this->captureChatInput();
    $tokenResultName = $this->randomMachineName();
    $config = [
      'system_name' => 'charles',
      'system_prompt' => 'You are an English butler.',
    ];

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
      'config' => Yaml::dump($config),
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $this->assertInstanceOf(ChatInput::class, $this->capturedInput);
    $this->assertSame('', $this->capturedInput->getSystemPrompt());
    $this->assertCount(1, $this->capturedInput->getMessages());
    // The keys reach the provider as-is, which is what the model configuration
    // field is for.
    $output = $this->tokenService->replace(sprintf('[%s]', $tokenResultName));
    $this->assertStringContainsString(json_encode($config), $output);
  }

  /**
   * The system prompt has a field of its own, in front of the prompt.
   */
  public function testSystemPromptField(): void {
    $systemPrompt = 'You are a helpful assistant.';

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'echoai__ai',
      'system_prompt' => $systemPrompt,
      'prompt' => $this->randomMachineName(),
    ]);

    $form = $action->buildConfigurationForm([], new FormState());

    $this->assertSame('textarea', $form['system_prompt']['#type']);
    $this->assertSame($systemPrompt, $form['system_prompt']['#default_value']);
    $keys = array_keys($form);
    $this->assertLessThan(array_search('prompt', $keys), array_search('system_prompt', $keys));
    // The model configuration field no longer advertises the system prompt.
    $this->assertStringNotContainsString('system_prompt', (string) $form['config']['#description']);
  }

  /**
   * The system prompt is stored from the configuration form.
   */
  public function testSystemPromptIsSubmitted(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
    ]);

    $form = $action->buildConfigurationForm([], new FormState());
    $form_state = new FormState();
    $form_state->setValues([
      'model' => 'echoai__ai',
      'system_prompt' => 'You are a helpful assistant.',
      'prompt' => $this->randomMachineName(),
      'schema' => '',
      'config' => '',
      'token_result' => '',
    ]);

    $action->submitConfigurationForm($form, $form_state);

    $this->assertSame('You are a helpful assistant.', $action->getConfiguration()['system_prompt']);
  }

  /**
   * The dead token input field is gone from the form, defaults and submit.
   */
  public function testTokenInputFieldIsRemoved(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
    ]);

    $form = $action->buildConfigurationForm([], new FormState());
    $this->assertArrayNotHasKey('token_input', $form);
    $this->assertArrayNotHasKey('token_input', $action->defaultConfiguration());

    $form_state = new FormState();
    $form_state->setValues([
      'model' => 'echoai__ai',
      'system_prompt' => '',
      'prompt' => $this->randomMachineName(),
      'schema' => '',
      'config' => '',
      'token_result' => '',
    ]);
    $action->submitConfigurationForm($form, $form_state);

    $this->assertArrayNotHasKey('token_input', $action->getConfiguration());
  }

  /**
   * Test action-plugin without input specifically configured.
   */
  public function testWithoutInput(): void {
    \Drupal::configFactory()->getEditable('system.site')
      ->set('name', 'My AI/ECA site')
      ->save();
    // Token result name.
    $tokenResultName = $this->randomMachineName();
    // Token input name.
    $tokenInputName = $this->randomMachineName();
    $tokenInputValue = [$this->randomMachineName() => $this->randomMachineName()];
    $this->tokenService->addTokenData($tokenInputName, $tokenInputValue);
    // Prompt.
    $prompt = sprintf('%s [site:name] [%s]', $this->randomMachineName(), $tokenInputName);

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'prompt' => $prompt,
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $output = $this->tokenService->replace(sprintf('[%s]', $tokenResultName));
    // Assert that the hardcoded string of Echo AI is present.
    $this->assertStringContainsString('Hello world!', $output);
    // Assert that the given data is present.
    $this->assertStringContainsString(reset($tokenInputValue), $output);
    $this->assertStringContainsString('My AI/ECA site', $output);
    // Assert that the input token name is not present.
    $this->assertStringNotContainsString($tokenInputName, $output);
  }

  /**
   * The schema field uses the ai_json_schema editor element.
   *
   * Regression guard for the structured-output schema being a purpose-built
   * JSON editor rather than a plain textarea, while the stored value stays a
   * JSON string for backward compatibility.
   */
  public function testSchemaUsesJsonSchemaElement(): void {
    $schema = '{"name":"answer","schema":{"type":"object"}}';

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
      'schema' => $schema,
    ]);

    $form = $action->buildConfigurationForm([], new FormState());

    // The schema field must use the dedicated JSON schema editor element.
    $this->assertSame('ai_json_schema', $form['schema']['#type']);
    // The stored JSON string is handed to the element unchanged.
    $this->assertSame($schema, $form['schema']['#default_value']);
  }

  /**
   * Invalid JSON schema values are rejected in form validation.
   */
  public function testInvalidSchemaIsRejectedInValidation(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
    ]);

    $form = $action->buildConfigurationForm([], new FormState());
    $form_state = new FormState();
    $form_state->setValues([
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
      'schema' => '{"type": "object",}',
      'config' => '',
      'token_result' => '',
    ]);

    $action->validateConfigurationForm($form, $form_state);

    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('schema', $errors);
    $this->assertStringContainsString('The schema must be valid JSON.', (string) $errors['schema']);
  }

  /**
   * Valid JSON schema values pass form validation.
   */
  public function testValidSchemaPassesValidation(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
    ]);

    $form = $action->buildConfigurationForm([], new FormState());
    $form_state = new FormState();
    $form_state->setValues([
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
      'schema' => '{"type":"object","properties":{"answer":{"type":"string"}},"required":["answer"]}',
      'config' => '',
      'token_result' => '',
    ]);

    $action->validateConfigurationForm($form, $form_state);

    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * An unconfigured action denies access instead of throwing.
   *
   * Regression guard for ::access() calling ::getModelData() outside any
   * try/catch: with the empty default model that threw an uncaught
   * \InvalidArgumentException while ECA was processing the model, taking down
   * the whole request instead of just skipping the action.
   */
  public function testAccessWithoutModelIsForbidden(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'prompt' => $this->randomMachineName(),
    ]);

    $access = $action->access(NULL, NULL, TRUE);
    $this->assertTrue($access->isForbidden());
    $this->assertStringContainsString('Could not determine provider and model', (string) $access->getReason());
    // The scalar form of the same call must not throw either.
    $this->assertFalse($action->access(NULL));
  }

  /**
   * A model naming an uninstalled provider denies access instead of throwing.
   */
  public function testAccessWithMissingProviderIsForbidden(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'ai_integration_eca_absent_provider__some_model',
      'prompt' => $this->randomMachineName(),
    ]);

    $access = $action->access(NULL, NULL, TRUE);
    $this->assertTrue($access->isForbidden());
    $this->assertFalse($action->access(NULL));
  }

  /**
   * Validating the form without a model reports the model, not an exception.
   *
   * ::validateConfigurationForm() also resolved the model outside its
   * try/catch, so submitting the action form without picking a model
   * produced a fatal instead of the field error the parent had already
   * recorded.
   */
  public function testValidationWithoutModelReportsTheModelField(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'echoai__ai',
      'prompt' => $this->randomMachineName(),
    ]);

    $form = $action->buildConfigurationForm([], new FormState());
    $form_state = new FormState();
    $form_state->setValues([
      'model' => '',
      'prompt' => $this->randomMachineName(),
      'schema' => '',
      'config' => '',
      'token_result' => '',
    ]);

    $action->validateConfigurationForm($form, $form_state);

    $errors = $form_state->getErrors();
    // The unusable model is reported once, on the field that owns it.
    $this->assertArrayHasKey('model', $errors);
    $this->assertStringContainsString('is not configured for this operation', (string) $errors['model']);
    // And not a second time as an internal message on the config field.
    $this->assertArrayNotHasKey('config', $errors);
  }

}
