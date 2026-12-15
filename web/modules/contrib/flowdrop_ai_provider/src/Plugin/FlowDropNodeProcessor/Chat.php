<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\Dto\HostnameFilterDto;
use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\AiPromptResolver;
use Drupal\flowdrop_ai_provider\Service\TokenUsageBuilder;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * AI-specific executor for Chat nodes.
 */
#[FlowDropNodeProcessor(
  id: "chat",
  label: new TranslatableMarkup("Chat"),
  description: "AI chat model integration for conversational AI",
  version: "1.1.0",
)]
final class Chat extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

  use RunTagsTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected AiModelService $aiModelService,
    protected $aiProviderManager,
    protected AiPromptResolver $aiPromptResolver,
    protected TokenUsageBuilder $tokenUsageBuilder,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('flowdrop_ai_provider.model_service'),
      $container->get('ai.provider'),
      $container->get('flowdrop_ai_provider.ai_prompt_resolver'),
      $container->get('flowdrop_ai_provider.token_usage'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $message = $params->get('message') ?? $params->get('text', '');
    $history = $params->get('history', []);

    if (empty($message)) {
      throw new \Exception('No message provided to chat model');
    }

    // Operation type drives default-model resolution when no explicit model is
    // configured. Defaults to 'chat' for backwards compatibility when unset.
    $operation_type = $params->get('operation_type', 'chat') ?: 'chat';

    // Resolve the model: an explicit model wins, otherwise it is resolved from
    // the operation type (honoring capability tiers like chat_with_tools).
    $model_config = $this->aiModelService->resolveModel($operation_type, $params->get('model', ''));
    if (!$model_config) {
      throw new \Exception(sprintf('No AI model available for operation type "%s". Configure an AI provider or select a model.', $operation_type));
    }
    $model_id = $model_config['id'];

    $temperature = $params->get('temperature', 0.7);
    $max_tokens = $params->get('maxTokens', 1000);
    $system_prompt = $this->aiPromptResolver->resolve(
      $params->get('systemPrompt', ''),
      ['message' => $message],
    );

    // Execute AI chat request.
    $response = $this->executeChatRequest(
      $message,
      $model_id,
      $temperature,
      $max_tokens,
      $model_config,
      $system_prompt,
      $history,
      (bool) $params->get('plainTextResponse', FALSE),
    );
    return [
      'response' => $response['content'],
      'model' => $model_id,
      'provider' => $model_config['provider'],
      'usage' => $response['usage'],
      // tokens_used is deprecated in flowdrop_ai_provider:2.2.0 and is removed
      // from flowdrop_ai_provider:3.0.0. Use usage.total instead. See
      // https://www.drupal.org/i/3635027.
      'tokens_used' => $response['usage']['total'] ?? 0,
      'temperature' => $temperature,
      'max_tokens' => $max_tokens,
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function validateParams(array $params): ValidationResult {
    // An empty model is resolved from the operation type at runtime, so there
    // is nothing to validate here — only check an explicitly chosen model.
    $model_id = $params['model'] ?? '';
    if ($model_id !== '') {
      $operation_type = ($params['operation_type'] ?? 'chat') ?: 'chat';
      if (!$this->aiModelService->resolveModel($operation_type, $model_id)) {
        throw new \Exception("Model {$model_id} does not support {$operation_type} functionality");
      }
    }
    return parent::validateParams($params);
  }

  /**
   * Execute chat request with AI model.
   *
   * @param string $message
   *   The message to send to the AI model.
   * @param string $model_id
   *   The model ID to use.
   * @param float $temperature
   *   The temperature setting.
   * @param int $max_tokens
   *   The maximum tokens to generate.
   * @param array $model_config
   *   The model configuration.
   * @param string $system_prompt
   *   The system prompt to set AI behavior.
   * @param array $history
   *   Previous chat messages for multi-turn conversations.
   * @param bool $plain_text
   *   Whether the AI module's output filter treats the response as plain
   *   text rather than HTML.
   *
   * @return array
   *   The response content and its usage.
   */
  private function executeChatRequest(string $message, string $model_id, float $temperature, int $max_tokens, array $model_config, string $system_prompt = '', array $history = [], bool $plain_text = FALSE): array {
    // Use the Drupal AI module to make the actual request.
    $provider_id = $model_config['provider'];

    // Get the AI provider instance.
    $provider = $this->aiProviderManager->createInstance($provider_id, [
      'temperature' => $temperature,
      'max_tokens' => $max_tokens,
    ]);

    // Set up the chat request with ChatInput object.
    $chat_messages = [];

    // Add system message if provided.
    if (!empty($system_prompt)) {
      $chat_messages[] = new ChatMessage('system', $system_prompt);
    }

    // Add chat history for multi-turn conversations.
    // Only allow 'user' and 'assistant' roles to prevent role injection.
    $allowed_roles = ['user', 'assistant'];
    if (!empty($history)) {
      foreach ($history as $hist_msg) {
        if (isset($hist_msg['role']) && isset($hist_msg['content'])
          && in_array($hist_msg['role'], $allowed_roles, TRUE)) {
          $chat_messages[] = new ChatMessage($hist_msg['role'], $hist_msg['content']);
        }
      }
    }

    // Add user message.
    $chat_messages[] = new ChatMessage('user', $message);
    $chat_input = new ChatInput($chat_messages);
    // The AI module's hostname filter parses the response as HTML and
    // serializes it again, which closes tags the text only mentions and
    // encodes "&". That breaks a response that is data, such as JSON. In
    // plain text mode it still removes disallowed URLs but leaves the rest of
    // the text as the model wrote it.
    if ($plain_text) {
      $chat_input->setHostnameFilter(new HostnameFilterDto(plainTextMode: TRUE));
    }

    // Call the provider's chat method.
    $response = $provider->chat($chat_input, $model_id, $this->runTags());

    // Extract the response content.
    $content = '';
    $usage = $this->tokenUsageBuilder->fromTokenUsage(new TokenUsageDto(), $provider_id, $model_id);

    // Handle ChatOutput response object
    // (preferred - Drupal AI module standard).
    if (is_object($response) && method_exists($response, 'getNormalized')) {
      $normalized = $response->getNormalized();

      // getNormalized() returns a ChatMessage object, use getText() method.
      if (is_object($normalized) && method_exists($normalized, 'getText')) {
        $content = $normalized->getText();
      }
      elseif (is_array($normalized) && isset($normalized['text'])) {
        // Fallback for array-based normalized response.
        $content = $normalized['text'];
      }

      // Get token usage from the ChatOutput object.
      if ($response instanceof ChatOutput) {
        $usage = $this->tokenUsageBuilder->fromChatOutput($response, $provider_id, $model_id);
      }
    }
    // Handle array response (OpenAI-style).
    elseif (is_array($response) && isset($response['choices'][0]['message']['content'])) {
      $content = $response['choices'][0]['message']['content'];
      $usage = $this->tokenUsageBuilder->fromTokenUsage(new TokenUsageDto(total: $response['usage']['total_tokens'] ?? NULL), $provider_id, $model_id);
    }
    // Handle string response.
    elseif (is_string($response)) {
      $content = $response;
    }
    // Handle response object with getText method directly.
    elseif (is_object($response) && method_exists($response, 'getText')) {
      $content = $response->getText();
    }

    return [
      'content' => $content,
      'usage' => $usage,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'response' => [
          'type' => 'string',
          'description' => 'The AI model response',
        ],
        'model' => [
          'type' => 'string',
          'description' => 'The model used',
        ],
        'provider' => [
          'type' => 'string',
          'description' => 'The AI provider',
        ],
        'usage' => TokenUsageBuilder::getOutputSchema(),
        'tokens_used' => [
          'type' => 'integer',
          'description' => 'Deprecated in flowdrop_ai_provider:2.2.0 and is removed from flowdrop_ai_provider:3.0.0. Use usage.total instead. See https://www.drupal.org/i/3635027.',
        ],
        "temperature" => [
          "type" => "number",
          "description" => "The temperature setting",
        ],
        'max_tokens' => [
          'type' => 'integer',
          'description' => 'Maximum tokens setting',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    $default_model = NULL;
    $model_ids = [];
    $model_options = [];
    $operation_type_ids = [];
    $operation_type_options = [];

    if ($this->aiModelService->hasProvidersForOperationType('chat')) {
      $available_models = $this->aiModelService->getAvailableModels('chat');
      // An empty model is resolved from the operation type when the node
      // runs, so it is a valid value: a workflow that must work on any site,
      // such as one shipped in a recipe, leaves it empty.
      $model_ids = ['', ...array_keys($available_models)];
      $model_options[] = [
        'value' => '',
        'label' => 'Default model for the operation type',
      ];

      foreach ($available_models as $model_id => $model_info) {
        $model_options[] = [
          'value' => $model_id,
          'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
        ];
      }

      // Get default model from AI settings, or fallback to first available.
      $default_model = $this->aiModelService->getDefaultModelForOperationType('chat');
      if (empty($default_model) && !empty($available_models)) {
        $default_model = array_key_first($available_models);
      }

      // Operation type options drive default-model resolution when no explicit
      // model is selected. Scoped to chat-family types (including capability
      // tiers like chat_with_tools) since this node only performs chat.
      $operation_type_options = $this->aiModelService->getOperationTypeOptions('chat');
      $operation_type_ids = array_column($operation_type_options, 'value');
    }

    return [
      'type' => 'object',
      'properties' => [
        'message' => [
          'type' => 'string',
          'title' => 'Message',
          'description' => 'Message to send to AI model',
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for chat',
          'default' => $default_model,
          'enum' => $model_ids,
          'options' => $model_options,
        ],
        'operation_type' => [
          'type' => 'string',
          'title' => 'Operation Type',
          'description' => 'AI operation type used to resolve the default model when no model is selected. Defaults to chat.',
          'default' => 'chat',
          'enum' => $operation_type_ids,
          'options' => $operation_type_options,
          'required' => FALSE,
        ],
        "temperature" => [
          "type" => "number",
          "title" => "Temperature",
          "description" => "Model temperature (0.0 to 2.0)",
          "default" => 0.7,
          "minimum" => 0,
          "maximum" => 2,
          "step" => "0.01",
          "format" => "range",
        ],
        'maxTokens' => [
          'type' => 'integer',
          'title' => 'Max Tokens',
          'description' => 'Maximum tokens to generate',
          'default' => 1000,
          'minimum' => 1,
          'maximum' => 4000,
        ],
        'systemPrompt' => [
          'type' => 'string',
          'title' => 'System Prompt',
          'description' => 'System prompt to set AI behavior',
          'default' => '',
          'format' => 'ai_prompt',
          'x-ai-prompt' => [
            'promptTypes' => ['flowdrop'],
            'allowDirect' => TRUE,
            'allowReference' => TRUE,
          ],
        ],
        'plainTextResponse' => [
          'type' => 'boolean',
          'title' => 'Plain text response',
          'description' => 'Treat the response as plain text, not HTML. Disallowed URLs are still removed, but the text is not re-serialized as HTML. Turn on when the response is data, such as JSON.',
          'default' => FALSE,
          'required' => FALSE,
        ],
        'history' => [
          'type' => 'array',
          'title' => 'Chat History',
          'description' => 'Previous chat messages for multi-turn conversations. Each item should have "role" and "content" keys.',
          'default' => [],
          'required' => FALSE,
        ],
      ],
    ];
  }

}
