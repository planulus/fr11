<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Service;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;

/**
 * LLM client for the FlowDrop Chat module.
 *
 * @internal
 */
class ChatLlmClient implements ChatLlmClientInterface {

  /**
   * Constructs a new ChatLlmClient.
   *
   * @param \Drupal\flowdrop_ai_provider\Service\AiModelService $aiModelService
   *   The FlowDrop AI model service for model discovery.
   * @param \Drupal\ai\AiProviderPluginManager $aiProviderManager
   *   The AI provider plugin manager for executing requests.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected readonly AiModelService $aiModelService,
    protected readonly AiProviderPluginManager $aiProviderManager,
    protected readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function chat(string $systemPrompt, string $userPrompt, array $tags = []): string {
    [$providerId, $modelId] = $this->resolveProviderAndModel();

    // drupal/ai is not a composer dependency of this package (see
    // phpstan.neon), so under standalone analysis the provider manager's
    // return type is mixed and has to be narrowed before the call below.
    $provider = $this->aiProviderManager->createInstance($providerId);
    if (!is_object($provider)) {
      throw new \RuntimeException('The AI provider plugin manager did not return a provider instance.');
    }

    $messages = [
      new ChatMessage('user', $userPrompt),
    ];

    $input = new ChatInput($messages);
    $input->setSystemPrompt($systemPrompt);
    $input->setStreamedOutput(FALSE);

    // ProviderProxy uses __call to delegate to the underlying ChatInterface.
    // @phpstan-ignore method.notFound
    $output = $provider->chat($input, $modelId, $tags);
    if (!$output instanceof ChatOutput) {
      throw new \RuntimeException('Unexpected response from the AI provider chat operation.');
    }
    $normalized = $output->getNormalized();
    if (!$normalized instanceof ChatMessage) {
      throw new \RuntimeException('Expected a non-streamed chat response from the AI provider.');
    }

    $text = $normalized->getText();
    if (!is_string($text)) {
      throw new \RuntimeException('Expected a textual chat response from the AI provider.');
    }

    return $text;
  }

  /**
   * Resolves provider ID and model ID from config or system defaults.
   *
   * @return array{0: string, 1: string}
   *   A tuple of [providerId, modelId].
   */
  protected function resolveProviderAndModel(): array {
    $configured = $this->configFactory
      ->get('flowdrop_chat.settings')
      ->get('llm_provider');
    if (!is_string($configured)) {
      $configured = '';
    }

    // Parse configured "provider:model" value.
    if (!empty($configured) && str_contains($configured, ':')) {
      [$providerId, $modelId] = explode(':', $configured, 2);
      return [$providerId, $modelId];
    }

    // Fall back to system default. AiModelService lives in
    // flowdrop_ai_provider, which cannot be a composer dependency (see the
    // note in phpstan.neon), so its return types are mixed under standalone
    // analysis and every value it hands back has to be narrowed here.
    $default = $this->aiModelService->getDefaultModelForOperationType('chat');
    $modelId = is_string($default) ? $default : '';

    if (empty($modelId)) {
      $available = $this->aiModelService->getAvailableModels('chat');
      $modelIds = is_array($available) ? array_keys($available) : [];
      $modelId = $modelIds !== [] ? (string) $modelIds[0] : '';
    }

    if (empty($modelId)) {
      throw new \RuntimeException('No AI models configured for chat operations. Please configure at least one AI provider.');
    }

    $modelConfig = $this->aiModelService->getModel($modelId, 'chat');
    if (!is_array($modelConfig) || $modelConfig === []) {
      throw new \RuntimeException('Configured AI model is not available for chat operations.');
    }

    $provider = $modelConfig['provider'] ?? NULL;
    if (!is_string($provider)) {
      throw new \RuntimeException('Configured AI model does not declare a provider.');
    }

    return [$provider, $modelId];
  }

}
