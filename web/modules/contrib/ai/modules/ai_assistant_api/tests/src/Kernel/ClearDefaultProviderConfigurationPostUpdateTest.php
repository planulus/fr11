<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_assistant_api\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\SchemaCheckTestTrait;
use Drupal\ai_assistant_api\Entity\AiAssistant;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests ai_assistant_api_post_update_clear_default_provider_configuration().
 *
 * @group ai_assistant_api
 */
#[Group('ai_assistant_api')]
#[RunTestsInSeparateProcesses]
class ClearDefaultProviderConfigurationPostUpdateTest extends KernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'key',
    'ai',
    'ai_assistant_api',
  ];

  /**
   * A stored LLM configuration that only fits one provider and model.
   */
  protected const LLM_CONFIGURATION = [
    'max_tokens' => 4096,
    'temperature' => 1,
    'top_p' => 1,
  ];

  /**
   * An assistant bound to the site default provider loses its configuration.
   *
   * The assistant form never stores a model or configuration together with
   * the "__default__" provider, because the provider is only resolved at
   * request time. Config shipped by recipes did, so the post update brings
   * those assistants in line with what the form would have saved.
   */
  public function testClearsConfigurationOfDefaultProviderAssistant(): void {
    $this->createAssistant('default_assistant', '__default__', '', self::LLM_CONFIGURATION);

    $this->runPostUpdate();

    $assistant = $this->reloadAssistant('default_assistant');
    $this->assertSame('__default__', $assistant->get('llm_provider'));
    $this->assertSame('', $assistant->get('llm_model'));
    $this->assertSame([], $assistant->get('llm_configuration'));
    $this->assertConfigSchemaByName('ai_assistant_api.ai_assistant.default_assistant');
  }

  /**
   * An assistant with an explicit provider keeps its configuration.
   */
  public function testKeepsConfigurationOfExplicitProviderAssistant(): void {
    $this->createAssistant('explicit_assistant', 'echoai', 'gpt-test', self::LLM_CONFIGURATION);

    $this->runPostUpdate();

    $assistant = $this->reloadAssistant('explicit_assistant');
    $this->assertSame('echoai', $assistant->get('llm_provider'));
    $this->assertSame('gpt-test', $assistant->get('llm_model'));
    $this->assertSame(self::LLM_CONFIGURATION, $assistant->get('llm_configuration'));
  }

  /**
   * Creates and saves an assistant through the entity API.
   */
  protected function createAssistant(string $id, string $provider, string $model, array $configuration): void {
    AiAssistant::create([
      'id' => $id,
      'label' => 'Test Assistant',
      'description' => '',
      'instructions' => '',
      'allow_history' => '',
      'error_message' => 'An error occurred.',
      'llm_provider' => $provider,
      'llm_model' => $model,
      'llm_configuration' => $configuration,
      'specific_error_messages' => [],
    ])->save();
  }

  /**
   * Loads a fresh copy of an assistant.
   */
  protected function reloadAssistant(string $id): AiAssistant {
    $storage = $this->container->get('entity_type.manager')->getStorage('ai_assistant');
    $storage->resetCache([$id]);
    /** @var \Drupal\ai_assistant_api\Entity\AiAssistant $assistant */
    $assistant = $storage->load($id);
    return $assistant;
  }

  /**
   * Runs the post update under test.
   */
  protected function runPostUpdate(): void {
    $this->container->get('module_handler')->loadInclude('ai_assistant_api', 'php', 'ai_assistant_api.post_update');
    $sandbox = [];
    ai_assistant_api_post_update_clear_default_provider_configuration($sandbox);
  }

}
