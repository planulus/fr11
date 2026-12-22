<?php

namespace Drupal\ai\Base;

use Drupal\ai\Exception\AiSetupFailureException;
use Drupal\ai\OperationType\Embeddings\EmbeddingsCollectionInput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsCollectionInterface;
use Drupal\ai\OperationType\Embeddings\EmbeddingsCollectionOutput;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Bytes;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\Dto\ChatProviderLimitsDto;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Enum\AiProviderCapability;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\Exception\AiQuotaException;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\Exception\AiRequestErrorException;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatInterface;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\OpenAiTypeStreamedChatMessageIterator;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\DecisionRequestValidator;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use Drupal\ai\OperationType\Decision\Value\AnswerFactory;
use Drupal\ai\OperationType\Decision\Value\AnswerValidation;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\Decision\Value\QuestionInterface;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInterface;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\Moderation\ModerationInput;
use Drupal\ai\OperationType\Moderation\ModerationInterface;
use Drupal\ai\OperationType\Moderation\ModerationOutput;
use Drupal\ai\OperationType\Moderation\ModerationResponse;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInput;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInterface;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextOutput;
use Drupal\ai\OperationType\TextToImage\TextToImageInput;
use Drupal\ai\OperationType\TextToImage\TextToImageInterface;
use Drupal\ai\OperationType\TextToImage\TextToImageOutput;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechInput;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechInterface;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechOutput;
use Drupal\ai\ProviderClient\OpenAiBasedProviderClientInterface;
use Drupal\ai\Traits\OperationType\EmbeddingsTrait;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Stream;
use OpenAI\Client;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Responses\Meta\MetaInformation;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Base class for OpenAI-based provider implementations.
 *
 * The decision operation is implemented here but is opt-in: a provider gets
 * it by implementing \Drupal\ai\OperationType\Decision\DecisionInterface,
 * adding 'decision' to getSupportedOperationTypes() and listing its decision
 * models in getDecisionModelIds().
 */
abstract class OpenAiBasedProviderClientBase extends AiProviderClientBase implements
  OpenAiBasedProviderClientInterface,
  ChatInterface,
  ModerationInterface,
  EmbeddingsInterface,
  EmbeddingsCollectionInterface,
  TextToSpeechInterface,
  SpeechToTextInterface,
  TextToImageInterface {

  use EmbeddingsTrait;

  /**
   * The OpenAI Client.
   *
   * @var \OpenAI\Client|null
   */
  protected $client;

  /**
   * API Key.
   *
   * @var string
   */
  protected string $apiKey = '';

  /**
   * Custom endpoint URL.
   *
   * @var string
   */
  protected string $endpoint = '';

  /**
   * The rate limit headers.
   *
   * @var array
   */
  protected array $rateLimitHeaders = [];

  /**
   * The image mime types the image endpoints may return, with file extension.
   */
  protected const ALLOWED_IMAGE_MIME_TYPES = [
    'image/png' => 'png',
    'image/jpeg' => 'jpeg',
    'image/webp' => 'webp',
  ];

  /**
   * The audio mime types the audio endpoints may return, with file extension.
   */
  protected const ALLOWED_AUDIO_MIME_TYPES = [
    'audio/mpeg' => 'mp3',
  ];

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    // A provider that requires authentication is not usable until it has
    // either a configured Key reference or runtime authentication.
    if ($this->hasAuthentication()
      && empty($this->apiKey)
      && !$this->getConfig()->get('api_key')) {
      return FALSE;
    }
    if ($operation_type) {
      return in_array($operation_type, $this->getSupportedOperationTypes());
    }
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
    $this->apiKey = $authentication;
    $this->client = NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getClient(string $api_key = ''): Client {
    if ($api_key) {
      $this->setAuthentication($api_key);
    }
    $this->loadClient();
    return $this->client;
  }

  /**
   * {@inheritdoc}
   */
  public function hasAuthentication(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedCapabilities(): array {
    return [
      AiProviderCapability::StreamChatOutput,
      AiProviderCapability::ChatFiberSupport,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getEndpoint(): ?string {
    return !empty($this->endpoint) ? $this->endpoint : NULL;
  }

  /**
   * Loads the OpenAI Client with authentication if not initialized.
   *
   * @throws \Drupal\ai\Exception\AiSetupFailureException
   *   Thrown when the API key cannot be loaded or authentication setup fails.
   */
  protected function loadClient(): void {
    if (empty($this->client)) {
      $this->client = $this->createClient();
    }
  }

  /**
   * Sets a custom endpoint for the client.
   *
   * @param string $endpoint
   *   The endpoint URL.
   */
  protected function setEndpoint(string $endpoint): void {
    $this->endpoint = $endpoint;
  }

  /**
   * Gets the current HTTP client.
   *
   * @return \Psr\Http\Client\ClientInterface
   *   The HTTP client instance.
   */
  protected function getHttpClient(): ClientInterface {
    return $this->httpClient;
  }

  /**
   * Sets a custom HTTP client.
   *
   * @param \Psr\Http\Client\ClientInterface $httpClient
   *   The HTTP client instance.
   */
  protected function setHttpClient(ClientInterface $httpClient): void {
    $this->httpClient = $httpClient;
  }

  /**
   * Creates the OpenAI client with proper configuration.
   *
   * @return \OpenAI\Client
   *   The configured OpenAI client instance.
   *
   * @throws \Drupal\ai\Exception\AiSetupFailureException
   *   Thrown when the API key cannot be loaded or authentication setup fails.
   */
  protected function createClient(): Client {
    $clientFactory = \OpenAI::factory();

    // Only set the API key if it is not empty.
    if ($this->hasAuthentication()) {
      // Only set authentication when not set.
      if (empty($this->apiKey)) {
        try {
          $key = $this->loadApiKey();
        }
        catch (AiSetupFailureException $e) {
          $this->loggerFactory->get('ai')->error($e->getMessage());
        }
        if (!empty($key)) {
          $this->setAuthentication($key);
        }
      }
      if (!empty($this->apiKey)) {
        $clientFactory = $clientFactory->withApiKey($this->apiKey);
      }
    }

    $client = $clientFactory->withHttpClient($this->httpClient);

    // If the configuration has a custom endpoint, we set it.
    if ($this->getEndpoint()) {
      $client = $client->withBaseUri($this->getEndpoint());
    }

    return $client->make();
  }

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    $module_name = $this->pluginDefinition['provider'];
    return $this->configFactory->get($module_name . '.settings');
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    $module_name = $this->pluginDefinition['provider'];
    $module_path = $this->moduleHandler->getModule($module_name)->getPath();
    $definition_file = $module_path . '/definitions/api_defaults.yml';

    try {
      return Yaml::parseFile($definition_file);
    }
    catch (\Exception $e) {
      throw new \RuntimeException('Failed to parse API definition file ' . $definition_file . ': ' . $e->getMessage(), 0, $e);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function chat(array|string|ChatInput $input, string $model_id, array $tags = []): ChatOutput {
    $this->loadClient();
    // Normalize the input if needed.
    $chat_input = $input;
    if ($input instanceof ChatInput) {
      $chat_input = [];
      // Add a system role if wanted.
      if ($this->chatSystemRole) {
        $chat_input[] = [
          'role' => 'system',
          'content' => $this->chatSystemRole,
        ];
      }
      /** @var \Drupal\ai\OperationType\Chat\ChatMessage $message */
      foreach ($input->getMessages() as $message) {
        // For basic text-only messages, use simple string content.
        $content = $message->getText();

        // For messages with images, use the complex content format.
        if (count($message->getImages())) {
          $content = [
            [
              'type' => 'text',
              'text' => $message->getText(),
            ],
          ];

          foreach ($message->getImages() as $image) {
            $content[] = [
              'type' => 'image_url',
              'image_url' => [
                'url' => $image->getAsBase64EncodedString(),
              ],
            ];
          }
        }

        $new_message = [
          'role' => $message->getRole(),
          'content' => $content,
        ];

        // If it is a tools' response.
        if ($message->getToolsId()) {
          $new_message['tool_call_id'] = $message->getToolsId();
        }

        // If we want the results from some older tools call.
        if ($message->getTools()) {
          $new_message['tool_calls'] = $message->getRenderedTools();
        }

        $chat_input[] = $new_message;
      }
    }

    $payload = [
      'model' => $model_id,
      'messages' => $chat_input,
    ] + $this->configuration;

    if (method_exists($input, 'getChatTools') && $input->getChatTools()) {
      $payload['tools'] = $input->getChatTools()->renderToolsArray();
      foreach ($payload['tools'] as $key => $tool) {
        $payload['tools'][$key]['function']['strict'] = FALSE;
      }
    }

    if (method_exists($input, 'getChatStructuredJsonSchema') && $input->getChatStructuredJsonSchema()) {
      $payload['response_format'] = [
        'type' => 'json_schema',
        'json_schema' => $input->getChatStructuredJsonSchema(),
      ];
    }

    try {
      if ($this->streamed && in_array(AiProviderCapability::StreamChatOutput, $this->getSupportedCapabilities())) {
        $payload['stream_options'] = [
          'include_usage' => TRUE,
        ];
        $response = $this->client->chat()->createStreamed($payload);
        $message = new OpenAiTypeStreamedChatMessageIterator($response);
        $chat_output = new ChatOutput($message, $response, []);
      }
      // If we are in a fibre, we will use a streamed response as the SDK
      // doesn't support direct async. The stream is consumed here and a
      // normal message is returned, so this is transport only, not streamed
      // output. Skip this branch if the caller explicitly requested
      // synchronous transport, or if the provider does not declare
      // ChatFiberSupport.
      elseif (\Fiber::getCurrent() && !($input instanceof ChatInput && $input->isForceSynchronous()) && in_array(AiProviderCapability::ChatFiberSupport, $this->getSupportedCapabilities())) {
        $payload['stream_options'] = [
          'include_usage' => TRUE,
        ];
        $response = $this->client->chat()->createStreamed($payload);
        $stream = new OpenAiTypeStreamedChatMessageIterator($response);
        // We consume the stream in a fiber.
        foreach ($stream as $chunk) {
          // Suspend fiber if we haven't finished yet.
          if (empty($stream->getFinishReason()) && !empty($chunk)) {
            \Fiber::suspend();
          }
        }

        // Create the final message from accumulated data, carrying over the
        // token usage collected while consuming the stream. The raw output
        // is the data of the chunks, not the stream object: that object
        // holds no data of its own, so callers that show what the provider
        // sent would have nothing to show.
        $reconstructed = $stream->reconstructChatOutput();
        $message = $reconstructed->getNormalized();
        $chat_output = new ChatOutput($message, $reconstructed->getRawOutput(), [], $reconstructed->getTokenUsage());
      }
      else {
        $initialResponse = $this->client->chat()->create($payload);
        $this->captureRateLimitHeaders($initialResponse?->meta());
        $response = $initialResponse->toArray();
        $message = new ChatMessage($response['choices'][0]['message']['role'], $response['choices'][0]['message']['content'] ?? '', []);

        // Handle tool calls if present.
        if (isset($response['choices'][0]['finish_reason']) && $response['choices'][0]['finish_reason'] == 'tool_calls') {
          $tools = [];
          if (!empty($response['choices'][0]['message']['tool_calls'])) {
            foreach ($response['choices'][0]['message']['tool_calls'] as $tool) {
              $arguments = Json::decode($tool['function']['arguments']);
              $tools[] = new ToolsFunctionOutput($input->getChatTools()->getFunctionByName($tool['function']['name']), $tool['id'], $arguments);
            }
          }
          if (!empty($tools)) {
            $message->setTools($tools);
          }
        }
        $chat_output = new ChatOutput($message, $response, []);
        if ($rate_limits = $this->mapRateLimits()) {
          $chat_output->setRateLimits($rate_limits);
        }
        $chat_output = $this->setChatTokenUsage($chat_output, $response);
      }

      return $chat_output;
    }
    catch (\Throwable $e) {
      $this->handleApiThrowable($e);
      throw $e;
    }
    return new ChatOutput($message, $response, []);
  }

  /**
   * {@inheritdoc}
   */
  public function moderation(string|ModerationInput $input, ?string $model_id = NULL, array $tags = []): ModerationOutput {
    $this->loadClient();

    // Do not allow empty model IDs for moderation.
    if (empty($model_id)) {
      throw new AiRequestErrorException('Model ID is required for moderation requests.');
    }

    if ($input instanceof ModerationInput) {
      $input = $input->getPrompt();
    }

    $payload = [
      'model' => $model_id,
      'input' => $input,
    ] + $this->configuration;

    try {
      $response = $this->client->moderations()->create($payload)->toArray();
    }
    catch (\Throwable $e) {
      $this->handleApiThrowable($e);
      throw $e;
    }
    $normalized = new ModerationResponse($response['results'][0]['flagged'], $response['results'][0]['category_scores']);
    return new ModerationOutput($normalized, $response, []);
  }

  /**
   * {@inheritdoc}
   */
  public function textToImage(string|TextToImageInput $input, string $model_id, array $tags = []): TextToImageOutput {
    $this->loadClient();

    if ($input instanceof TextToImageInput) {
      $input = $input->getText();
    }

    $payload = [
      'model' => $model_id,
      'prompt' => $input,
    ] + $this->configuration;

    try {
      $response = $this->client->images()->create($payload)->toArray();
    }
    catch (\Throwable $e) {
      $this->handleApiThrowable($e);
    }

    $images = [];
    if (empty($response['data'][0])) {
      throw new AiResponseErrorException('No image data found in the response.');
    }

    foreach ($response['data'] as $data) {
      if (isset($data['b64_json'])) {
        $image_content = base64_decode($data['b64_json'], TRUE);
        if ($image_content === FALSE) {
          throw new AiResponseErrorException('Failed to decode base64 image data from the API response.');
        }
        // Determine the mime type from the actual binary data, so that only
        // real images can end up in the output.
        $mime_type = $this->detectMimeType($image_content, static::ALLOWED_IMAGE_MIME_TYPES);
        if ($mime_type === NULL) {
          throw new AiResponseErrorException('The API returned an image with an unsupported mime type.');
        }
        // The payload is decoded once, above. Hand out those bytes together
        // with the mime type that was just validated, so that the file is
        // named and labelled as the format the API actually returned.
        $file_ext = static::ALLOWED_IMAGE_MIME_TYPES[$mime_type];
        $images[] = new ImageFile($image_content, $mime_type, 'generated.' . $file_ext);
      }
    }

    if (empty($images)) {
      throw new AiResponseErrorException('Failed to process any valid images from the API response.');
    }

    return new TextToImageOutput($images, $response, []);
  }

  /**
   * {@inheritdoc}
   */
  public function textToSpeech(string|TextToSpeechInput $input, string $model_id, array $tags = []): TextToSpeechOutput {
    $this->loadClient();

    if ($input instanceof TextToSpeechInput) {
      $input = $input->getText();
    }

    $payload = [
      'model' => $model_id,
      'input' => $input,
    ] + $this->configuration;

    try {
      $response = $this->client->audio()->speech($payload);
    }
    catch (\Throwable $e) {
      $this->handleApiThrowable($e);
      throw $e;
    }
    // Determine the mime type from the actual binary data, so that only
    // real audio files can end up in the output.
    $mime_type = $this->detectMimeType($response, static::ALLOWED_AUDIO_MIME_TYPES);
    if ($mime_type === NULL) {
      throw new AiResponseErrorException('The API returned an audio file with an unsupported mime type.');
    }
    $output = new AudioFile($response, 'audio/mpeg', 'speech.mp3');
    return new TextToSpeechOutput([$output], $response, []);
  }

  /**
   * {@inheritdoc}
   */
  public function speechToText(string|SpeechToTextInput $input, string $model_id, array $tags = []): SpeechToTextOutput {
    $this->loadClient();

    $filename = 'audio';
    if ($input instanceof SpeechToTextInput) {
      $filename = $input->getFile()->getFilename() ?: $filename;
      $input = $input->getBinary();
    }
    // The API derives the audio format from the extension, so default to mp3
    // when the filename has none.
    if (pathinfo($filename, PATHINFO_EXTENSION) === '') {
      $filename .= '.mp3';
    }

    // The copy below duplicates the audio, so fail with a catchable exception
    // instead of a fatal "allowed memory size exhausted" error. The limit is
    // enforced against the real allocated size, so that is what is compared.
    $memory_limit = (string) ini_get('memory_limit');
    if ($memory_limit !== '-1' && strlen($input) > Bytes::toNumber($memory_limit) - memory_get_usage(TRUE)) {
      throw new AiRequestErrorException('The audio file is too large to be processed in memory.');
    }

    // Keep the audio in memory, so it is never written to disk where other
    // requests or local users could read it. php://temp is not used because
    // it spills to a file on disk above 2 MB. The API derives the audio
    // format from the uploaded filename, which the multipart builder only
    // sends for non-php:// streams, so the filename is set as metadata.
    $handle = fopen('php://memory', 'r+');
    fwrite($handle, $input);
    rewind($handle);
    $file = new Stream($handle, ['metadata' => ['uri' => $filename]]);

    $payload = [
      'model' => $model_id,
      'file' => $file,
    ] + $this->configuration;

    try {
      $response = $this->client->audio()->transcribe($payload)->toArray();
    }
    catch (\Throwable $e) {
      $this->handleApiThrowable($e);
      throw $e;
    }
    finally {
      $file->close();
    }
    return new SpeechToTextOutput($response['text'], $response, []);
  }

  /**
   * Moderate a collection of embeddings inputs before they are sent to the API.
   *
   * The default implementation is a no-op. Providers that offer moderation
   * (e.g. OpenAI) override this to flag unsafe content, ideally in a single
   * batched request rather than one call per input.
   *
   * @param array $prompts
   *   The list of prompts about to be embedded.
   * @param array $tags
   *   The request tags (e.g. 'skip_moderation').
   */
  protected function moderateEmbeddingsCollectionInput(array $prompts, array $tags): void {}

  /**
   * Get multi embeddings.
   *
   * @param \Drupal\ai\OperationType\Embeddings\EmbeddingsCollectionInput $input
   *   The multi embeddings input.
   * @param string $model_id
   *   The model to use.
   * @param array $tags
   *   The list of tags.
   *
   * @return \Drupal\ai\OperationType\Embeddings\EmbeddingsCollectionOutput
   *   The embeddings collection output.
   */
  public function embeddingsCollection(EmbeddingsCollectionInput $input, string $model_id, array $tags = []): EmbeddingsCollectionOutput {
    $this->loadClient();
    // Let providers run moderation (or any other pre-processing) on the batch.
    // The default implementation is a no-op.
    $this->moderateEmbeddingsCollectionInput($input->getPrompts(), $tags);
    $payload = [
      'model' => $model_id,
      'input' => $input->getPrompts(),
    ] + $this->configuration;
    $inputCount = $input->getPromptCount();
    try {
      $response = $this->client->embeddings()->create($payload)->toArray();
    }
    catch (\Throwable $e) {
      $this->handleApiThrowable($e);
      throw $e;
    }

    // Validate the response structure before processing.
    if (!isset($response['data']) || !is_array($response['data'])) {
      $errorMessage = $response['detail'] ?? $response['message'] ?? $response['error'] ?? 'Unknown error';
      throw new \RuntimeException(sprintf(
        'Embeddings request failed for %d input(s): %s',
        $inputCount,
        is_array($errorMessage) ? Json::encode($errorMessage) : $errorMessage
      ));
    }
    $embeddings = [];
    // OpenAI returns embeddings in 'data' array, indexed by 'index' field.
    // Sort by index to ensure order matches input order.
    $dataItems = $response['data'];
    usort($dataItems, fn($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
    foreach ($dataItems as $item) {
      if (isset($item['embedding'])) {
        $embeddings[] = $item['embedding'];
      }
    }

    if (count($embeddings) !== $inputCount) {
      throw new \RuntimeException(sprintf(
        'Embeddings API returned %d embeddings for %d inputs',
        count($embeddings),
        $inputCount
      ));
    }

    return new EmbeddingsCollectionOutput($embeddings, $response, []);
  }

  /**
   * {@inheritdoc}
   */
  public function embeddings(string|EmbeddingsInput $input, string $model_id, array $tags = []): EmbeddingsOutput {
    $this->loadClient();

    if ($input instanceof EmbeddingsInput) {
      $input = $input->getPrompt();
    }

    $payload = [
      'model' => $model_id,
      'input' => $input,
    ] + $this->configuration;

    try {
      $response = $this->client->embeddings()->create($payload)->toArray();
    }
    catch (\Throwable $e) {
      $this->handleApiThrowable($e);
      throw $e;
    }

    // Single embedding response.
    if (!isset($response['data'][0]['embedding'])) {
      throw new \RuntimeException('Embeddings response missing embedding data');
    }
    return new EmbeddingsOutput($response['data'][0]['embedding'], $response, []);
  }

  /**
   * Makes a decision through an OpenAI-compatible Decisions API.
   *
   * Only reachable through the AI provider proxy for providers that opt in
   * to the decision operation, see the class documentation.
   *
   * @param \Drupal\ai\OperationType\Decision\DecisionInput $input
   *   The decision input.
   * @param string $model_id
   *   The model id.
   * @param array $tags
   *   Extra tags to set.
   *
   * @return \Drupal\ai\OperationType\Decision\DecisionOutput
   *   The decision output, with one answer per question id.
   *
   * @throws \Drupal\ai\Exception\AiMissingFeatureException
   *   When the model or the input uses a feature the model does not have.
   * @throws \Drupal\ai\Exception\AiBadRequestException
   *   When the input breaks a limit of the model or the API rejects it.
   * @throws \Drupal\ai\Exception\AiBrokenOutputException
   *   When the response does not answer every question.
   *
   * @see \Drupal\ai\OperationType\Decision\DecisionInterface::decision()
   */
  public function decision(DecisionInput $input, string $model_id, array $tags = []): DecisionOutput {
    $this->validateDecisionInput($input, $model_id);
    $this->loadClient();
    $this->beforeDecisionRequest($input, $tags);
    $response = $this->sendDecisionRequest($this->buildDecisionPayload($input, $model_id));
    return $this->buildDecisionOutput($input, $model_id, $response);
  }

  /**
   * Gets the decision capabilities of a model.
   *
   * Only models listed in getDecisionModelIds() support the decision
   * operation. This makes no request to the API.
   *
   * @param string $model_id
   *   The model id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\DecisionCapabilities
   *   The decision capabilities and limits of the model.
   *
   * @throws \Drupal\ai\Exception\AiMissingFeatureException
   *   When the model does not support the decision operation.
   *
   * @see \Drupal\ai\OperationType\Decision\DecisionInterface::getDecisionCapabilities()
   */
  public function getDecisionCapabilities(string $model_id): DecisionCapabilities {
    if (!in_array($model_id, $this->getDecisionModelIds(), TRUE)) {
      throw new AiMissingFeatureException(sprintf('Model "%s" of the "%s" provider does not support the decision operation.', $model_id, $this->getPluginId()));
    }
    return $this->getDefaultDecisionCapabilities($model_id);
  }

  /**
   * Validates a decision input against the capabilities of a model.
   *
   * @param \Drupal\ai\OperationType\Decision\DecisionInput $input
   *   The decision input.
   * @param string $model_id
   *   The model id.
   *
   * @throws \Drupal\ai\Exception\AiMissingFeatureException
   *   When the input uses a feature the model does not have.
   * @throws \Drupal\ai\Exception\AiBadRequestException
   *   When the input breaks a limit of the model.
   *
   * @see \Drupal\ai\OperationType\Decision\DecisionInterface::validateDecisionInput()
   */
  public function validateDecisionInput(DecisionInput $input, string $model_id): void {
    DecisionRequestValidator::validate($input, $this->getDecisionCapabilities($model_id), $this->getPluginId(), $model_id);
  }

  /**
   * Gets the ids of the models that support the decision operation.
   *
   * Empty by default, so a provider has no decision models until it lists
   * them here.
   *
   * @return string[]
   *   The model ids.
   */
  protected function getDecisionModelIds(): array {
    return [];
  }

  /**
   * Gets the decision capabilities of a model that supports decisions.
   *
   * The default is what the OpenAI Decisions API supports. Override this to
   * declare other capabilities or limits, per model if needed.
   *
   * @param string $model_id
   *   The model id, one of getDecisionModelIds().
   *
   * @return \Drupal\ai\OperationType\Decision\Value\DecisionCapabilities
   *   The decision capabilities and limits of the model.
   *
   * @see https://developers.openai.com/api/docs/guides/decisions
   */
  protected function getDefaultDecisionCapabilities(string $model_id): DecisionCapabilities {
    return new DecisionCapabilities([
      AiModelCapability::DecisionNoul,
      AiModelCapability::DecisionChoice,
      AiModelCapability::DecisionChoiceDescriptions,
      AiModelCapability::DecisionScore,
      AiModelCapability::DecisionMultipleQuestions,
      AiModelCapability::DecisionRefusals,
    ], maxChoiceOptions: 255, maxScoreLevels: 10, maxQuestions: 400, minChoiceOptions: 2);
  }

  /**
   * Checks whether a model lookup is for the decision operation.
   *
   * @param string $operation_type
   *   The operation type, or an empty string for all.
   * @param array $capabilities
   *   The requested capabilities.
   *
   * @return bool
   *   TRUE for the decision operation or a decision capability.
   */
  protected function isDecisionRequest(string $operation_type, array $capabilities): bool {
    if ($operation_type === 'decision') {
      return TRUE;
    }
    foreach ($capabilities as $capability) {
      if ($capability instanceof AiModelCapability && $capability->getBaseOperationType() === 'decision') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Gets the decision models that support every requested capability.
   *
   * @param array $capabilities
   *   The requested capabilities.
   *
   * @return string[]
   *   The model ids, keyed by model id.
   */
  protected function getDecisionModels(array $capabilities): array {
    $models = [];
    foreach ($this->getDecisionModelIds() as $model_id) {
      if ($this->getDecisionCapabilities($model_id)->supports($capabilities)) {
        $models[$model_id] = $model_id;
      }
    }
    return $models;
  }

  /**
   * Runs before a decision request is sent.
   *
   * Does nothing by default. Override this to, for example, moderate the
   * input first.
   *
   * @param \Drupal\ai\OperationType\Decision\DecisionInput $input
   *   The validated decision input.
   * @param array $tags
   *   The tags of the request.
   */
  protected function beforeDecisionRequest(DecisionInput $input, array $tags): void {
  }

  /**
   * Builds the Decisions API request body.
   *
   * @param \Drupal\ai\OperationType\Decision\DecisionInput $input
   *   The validated decision input.
   * @param string $model_id
   *   The model id.
   *
   * @return array
   *   The request body.
   *
   * @throws \Drupal\ai\Exception\AiMissingFeatureException
   *   When a question type has no API mapping.
   */
  protected function buildDecisionPayload(DecisionInput $input, string $model_id): array {
    $questions = [];
    foreach ($input->getQuestions() as $question_id => $question) {
      $questions[] = $this->buildDecisionQuestion((string) $question_id, $question);
    }
    return [
      'model' => $model_id,
      'input' => $input->getState(),
      'questions' => $questions,
    ];
  }

  /**
   * Builds one Decisions API question, named after the question id.
   *
   * Noul questions are sent as predicates, score levels as labels and choice
   * options as values with an optional description.
   *
   * @param string $question_id
   *   The question id, which the API returns as the answer name.
   * @param \Drupal\ai\OperationType\Decision\Value\QuestionInterface $question
   *   The question.
   *
   * @return array
   *   The question in the API's format.
   *
   * @throws \Drupal\ai\Exception\AiMissingFeatureException
   *   When the question type has no API mapping.
   */
  protected function buildDecisionQuestion(string $question_id, QuestionInterface $question): array {
    $wire_question = [
      'type' => $question->getType(),
      'name' => $question_id,
      'instructions' => $question->getInstructions(),
    ];
    if ($question instanceof NoulQuestion) {
      $wire_question['type'] = 'predicate';
      return $wire_question;
    }
    if ($question instanceof ScoreQuestion) {
      foreach ($question->getCriteria() as $level) {
        $wire_question['levels'][] = ['label' => $level];
      }
      return $wire_question;
    }
    if (!$question instanceof ChoiceQuestion) {
      throw new AiMissingFeatureException(sprintf('The decision operation of the "%s" provider does not support %s questions.', $this->getPluginId(), $question->getType()));
    }
    foreach ($question->getCriteria() as $value => $description) {
      $choice = ['value' => (string) $value];
      if ($description !== NULL) {
        $choice['description'] = $description;
      }
      $wire_question['choices'][] = $choice;
    }
    return $wire_question;
  }

  /**
   * Gets the path of the Decisions API, relative to the API base URI.
   *
   * @return string
   *   The path, with a leading slash.
   */
  protected function getDecisionEndpointPath(): string {
    return '/decisions';
  }

  /**
   * Sends a request to the Decisions API.
   *
   * Sent through the provider's HTTP client because openai-php/client 0.22
   * drops the model and usage from Decisions responses.
   *
   * @todo Use $this->client->decisions() once openai-php/client 0.23 is
   *   released, see https://github.com/openai-php/client/issues/827.
   *
   * @param array $payload
   *   The request body.
   *
   * @return array
   *   The decoded response.
   *
   * @throws \Drupal\ai\Exception\AiSetupFailureException
   *   When the provider needs an API key and has none.
   * @throws \Drupal\ai\Exception\AiRateLimitException
   * @throws \Drupal\ai\Exception\AiQuotaException
   * @throws \Drupal\ai\Exception\AiBadRequestException
   * @throws \Drupal\ai\Exception\AiResponseErrorException
   * @throws \Drupal\ai\Exception\AiBrokenOutputException
   *   When the response is not a JSON object.
   */
  protected function sendDecisionRequest(array $payload): array {
    $headers = ['Content-Type' => 'application/json'];
    if ($this->hasAuthentication()) {
      if (empty($this->apiKey)) {
        throw new AiSetupFailureException(sprintf('Could not load the API key of the "%s" provider.', $this->getPluginId()));
      }
      $headers['Authorization'] = 'Bearer ' . $this->apiKey;
    }
    $base_uri = $this->getEndpoint() ?? 'api.openai.com/v1';
    if (!preg_match('#^https?://#', $base_uri)) {
      $base_uri = 'https://' . $base_uri;
    }
    $request = new Request('POST', rtrim($base_uri, '/') . $this->getDecisionEndpointPath(), $headers, Json::encode($payload));
    try {
      $http_response = $this->httpClient->sendRequest($request);
    }
    catch (ClientExceptionInterface $e) {
      throw new AiResponseErrorException(sprintf('The decision request of the "%s" provider failed: %s', $this->getPluginId(), $e->getMessage()), 0, $e);
    }

    $body = (string) $http_response->getBody();
    $response = Json::decode($body);
    $status = $http_response->getStatusCode();
    if ($status >= 400) {
      $message = sprintf('The decision request of the "%s" provider failed with HTTP %d: %s', $this->getPluginId(), $status, $response['error']['message'] ?? $body);
      if ($status === 429) {
        // OpenAI reports an exhausted quota with the rate limit status code.
        if (($response['error']['code'] ?? NULL) === 'insufficient_quota' || str_contains($message, 'You exceeded your current quota')) {
          throw new AiQuotaException($message);
        }
        throw new AiRateLimitException($message);
      }
      if ($status === 400) {
        throw new AiBadRequestException($message);
      }
      throw new AiResponseErrorException($message);
    }
    if (!is_array($response)) {
      throw new AiBrokenOutputException(sprintf('The "%s" provider returned a decision response that is not a JSON object.', $this->getPluginId()));
    }
    return $response;
  }

  /**
   * Maps a Decisions API response to a decision output.
   *
   * The token usage goes into the normalized response, so that logging and
   * observability get it as they do for chat.
   *
   * @param \Drupal\ai\OperationType\Decision\DecisionInput $input
   *   The input the response answers.
   * @param string $model_id
   *   The requested model id.
   * @param array $response
   *   The decoded response.
   *
   * @return \Drupal\ai\OperationType\Decision\DecisionOutput
   *   The output with one answer per question id.
   *
   * @throws \Drupal\ai\Exception\AiBrokenOutputException
   *   When an answer is missing or does not match its question.
   */
  protected function buildDecisionOutput(DecisionInput $input, string $model_id, array $response): DecisionOutput {
    $wire_answers = [];
    foreach (is_array($response['answers'] ?? NULL) ? $response['answers'] : [] as $wire_answer) {
      if (is_array($wire_answer) && isset($wire_answer['name']) && is_scalar($wire_answer['name'])) {
        $wire_answers[(string) $wire_answer['name']] = $wire_answer;
      }
    }
    $allow_refusal = $this->getDecisionCapabilities($model_id)->has(AiModelCapability::DecisionRefusals);
    $answers = [];
    try {
      foreach ($input->getQuestions() as $question_id => $question) {
        $question_id = (string) $question_id;
        if (!isset($wire_answers[$question_id])) {
          throw new \InvalidArgumentException(sprintf('The "%s" provider returned no answer for question "%s".', $this->getPluginId(), $question_id));
        }
        $answer = AnswerFactory::fromArray($this->normalizeDecisionAnswer($wire_answers[$question_id]));
        AnswerValidation::forQuestion($answer, $question, $allow_refusal);
        $answers[$question_id] = $answer;
      }
    }
    catch (\InvalidArgumentException $e) {
      throw new AiBrokenOutputException($e->getMessage(), 0, $e);
    }

    $model = is_string($response['model'] ?? NULL) && $response['model'] !== '' ? $response['model'] : $model_id;
    $usage = is_array($response['usage'] ?? NULL) ? $response['usage'] : [];
    $input_tokens = is_int($usage['input_tokens'] ?? NULL) ? $usage['input_tokens'] : NULL;
    $output_tokens = is_int($usage['output_tokens'] ?? NULL) ? $usage['output_tokens'] : NULL;
    $total_tokens = is_int($usage['total_tokens'] ?? NULL) ? $usage['total_tokens'] : NULL;
    // Derive a missing total from the input and output tokens.
    if ($total_tokens === NULL && $input_tokens !== NULL && $output_tokens !== NULL) {
      $total_tokens = $input_tokens + $output_tokens;
    }
    $token_usage = new TokenUsageDto(input: $input_tokens, output: $output_tokens, total: $total_tokens);

    return new DecisionOutput(new DecisionResponse($answers, $model, $token_usage), $response, ['model' => $model]);
  }

  /**
   * Converts a Decisions API answer to the normalized answer shape.
   *
   * Predicates become noul answers. The API lists probabilities as
   * value/probability pairs, while normalized answers key them by option or
   * level, with the score level labels as the legend. Malformed values are
   * left for the answer validation to reject.
   *
   * @param array $wire_answer
   *   The answer as returned by the API.
   *
   * @return array
   *   The normalized answer.
   *
   * @throws \InvalidArgumentException
   *   When a probability entry has no option value or an option repeats.
   */
  protected function normalizeDecisionAnswer(array $wire_answer): array {
    $answer = $wire_answer;
    unset($answer['name']);
    if (($answer['type'] ?? NULL) === 'predicate') {
      return ['type' => 'noul', 'noul' => $answer['probability'] ?? NULL];
    }
    if (isset($answer['probabilities']) && is_array($answer['probabilities'])) {
      $probabilities = [];
      foreach ($answer['probabilities'] as $entry) {
        if (!is_array($entry) || !isset($entry['value']) || !is_scalar($entry['value'])) {
          throw new \InvalidArgumentException('Each decision probability needs an option value.');
        }
        $value = (string) $entry['value'];
        if (array_key_exists($value, $probabilities)) {
          throw new \InvalidArgumentException(sprintf('The decision probabilities list option "%s" more than once.', $value));
        }
        $probabilities[$value] = $entry['probability'] ?? NULL;
        // Score levels carry their label, which the answer validation checks
        // against the question.
        if (($answer['type'] ?? NULL) === 'score' && array_key_exists('label', $entry)) {
          $answer['legend'][$value] = $entry['label'];
        }
      }
      $answer['probabilities'] = $probabilities;
    }
    return $answer;
  }

  /**
   * Handle API exceptions consistently.
   *
   * @param \Exception $e
   *   The exception to handle.
   *
   * @throws \Drupal\ai\Exception\AiRateLimitException
   * @throws \Drupal\ai\Exception\AiQuotaException
   * @throws \Exception
   */
  protected function handleApiException(\Exception $e): void {
    // From openai-php/client 0.16, every HTTP 429 response is thrown as a
    // RateLimitException with a fixed message, before the error body is read,
    // so the message checks below never match it. OpenAI also answers with a
    // 429 when the quota is used up, so look at the body to tell them apart.
    if ($e instanceof RateLimitException) {
      $body = (string) $e->response->getBody();
      if (str_contains($body, 'insufficient_quota') || str_contains($body, 'You exceeded your current quota')) {
        $error = json_decode($body, TRUE);
        throw new AiQuotaException($error['error']['message'] ?? $e->getMessage(), $e->getCode(), $e);
      }
      throw new AiRateLimitException($e->getMessage(), $e->getCode(), $e);
    }
    if (strpos($e->getMessage(), 'Request too large') !== FALSE || strpos($e->getMessage(), 'Too Many Requests') !== FALSE) {
      throw new AiRateLimitException($e->getMessage());
    }
    if (strpos($e->getMessage(), 'You exceeded your current quota') !== FALSE) {
      throw new AiQuotaException($e->getMessage());
    }
    throw $e;
  }

  /**
   * Handle any Throwable from the API client.
   *
   * Call sites catching \Throwable should route through this method. PHP
   * errors (e.g. \TypeError from the OpenAI PHP client) are wrapped in an
   * AiResponseErrorException so that all consumers receive a regular
   * exception they can catch. Everything else delegates to
   * handleApiException(), preserving backwards compatibility with
   * subclasses that override handleApiException(\Exception $e).
   *
   * Subclasses that want a single hook covering both exceptions and errors
   * may override this method directly.
   *
   * Two methods exist — handleApiException(\Exception) and
   * handleApiThrowable(\Throwable) — because a previous widening of
   * handleApiException() to \Throwable was an incompatible change
   * that broke subclasses (e.g. the Anthropic provider) overriding it with
   * \Exception. The wider hook was reintroduced here as an opt-in method
   * so contributed providers can keep their existing overrides.
   *
   * @param \Throwable $e
   *   The throwable to handle.
   *
   * @throws \Drupal\ai\Exception\AiRateLimitException
   * @throws \Drupal\ai\Exception\AiQuotaException
   * @throws \Drupal\ai\Exception\AiResponseErrorException
   * @throws \Exception
   */
  protected function handleApiThrowable(\Throwable $e): void {
    // Wrap PHP errors (TypeError, ValueError, etc.) in an
    // AiResponseErrorException so consumers can catch a single exception type.
    if ($e instanceof \Error) {
      throw new AiResponseErrorException($e->getMessage(), $e->getCode(), $e);
    }
    $this->handleApiException($e);
  }

  /**
   * Helper function to set the token usage on chat output.
   *
   * @param \Drupal\ai\OperationType\Chat\ChatOutput $chat_output
   *   The chat output to set the token usage on.
   * @param array $response
   *   The response array containing token usage.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatOutput
   *   The chat output with token usage set.
   */
  protected function setChatTokenUsage(ChatOutput $chat_output, array $response): ChatOutput {
    $chat_output->setTokenUsage(new TokenUsageDto(
      input: $response['usage']['prompt_tokens'] ?? NULL,
      output: $response['usage']['completion_tokens'] ?? NULL,
      total: $response['usage']['total_tokens'] ?? NULL,
      reasoning: $response['usage']['completion_tokens_details']['reasoning_tokens'] ?? NULL,
      cached: $response['usage']['prompt_tokens_details']['cached_tokens'] ?? NULL,
    ));
    return $chat_output;
  }

  /**
   * Maps rate limit headers to a ChatProviderLimitsDto object.
   *
   * @return \Drupal\ai\Dto\ChatProviderLimitsDto|null
   *   The rate limits DTO or NULL if no headers are available.
   */
  protected function mapRateLimits(): ?ChatProviderLimitsDto {
    if (empty($this->rateLimitHeaders)) {
      return NULL;
    }

    $dto = new ChatProviderLimitsDto(
      rateLimitMaxRequests: isset($this->rateLimitHeaders['x-ratelimit-limit-requests']) ? (int) $this->rateLimitHeaders['x-ratelimit-limit-requests'] : NULL,
      rateLimitMaxTokens: isset($this->rateLimitHeaders['x-ratelimit-limit-tokens']) ? (int) $this->rateLimitHeaders['x-ratelimit-limit-tokens'] : NULL,
      rateLimitRemainingRequests: isset($this->rateLimitHeaders['x-ratelimit-remaining-requests']) ? (int) $this->rateLimitHeaders['x-ratelimit-remaining-requests'] : NULL,
      rateLimitRemainingTokens: isset($this->rateLimitHeaders['x-ratelimit-remaining-tokens']) ? (int) $this->rateLimitHeaders['x-ratelimit-remaining-tokens'] : NULL,
      rateLimitResetRequests: isset($this->rateLimitHeaders['x-ratelimit-reset-requests']) ? $this->parseResetTime($this->rateLimitHeaders['x-ratelimit-reset-requests']) : NULL,
      rateLimitResetTokens: isset($this->rateLimitHeaders['x-ratelimit-reset-tokens']) ? $this->parseResetTime($this->rateLimitHeaders['x-ratelimit-reset-tokens']) : NULL,
    );

    if ($dto->empty()) {
      return NULL;
    }
    return $dto;

  }

  /**
   * Detects the mime type of binary data and validates it.
   *
   * @param string $binary
   *   The binary data to check.
   * @param array|string $allowed
   *   Either an array of accepted mime types keyed by mime type, or a
   *   primary mime type such as "image" or "audio" that the detected mime
   *   type has to belong to.
   *
   * @return string|null
   *   The detected mime type, or NULL if it is not allowed.
   */
  protected function detectMimeType(string $binary, array|string $allowed): ?string {
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime_type = $finfo->buffer($binary);
    if (!is_string($mime_type)) {
      return NULL;
    }
    if (is_array($allowed)) {
      return isset($allowed[$mime_type]) ? $mime_type : NULL;
    }
    return str_starts_with($mime_type, $allowed . '/') ? $mime_type : NULL;
  }

  /**
   * Parses reset time to seconds.
   *
   * @param string $resetTime
   *   The reset time string.
   *
   * @return int|null
   *   The time in seconds or NULL.
   */
  protected function parseResetTime(string $resetTime): ?int {
    if (preg_match('/(\d+)m(\d+)s/', $resetTime, $matches)) {
      return ((int) $matches[1] * 60) + (int) $matches[2];
    }
    if (preg_match('/(\d+)s/', $resetTime, $matches)) {
      return (int) $matches[1];
    }
    if (preg_match('/(\d+)ms/', $resetTime, $matches)) {
      return 0;
    }
    if (is_numeric($resetTime)) {
      return max(0, (int) $resetTime - time());
    }
    return NULL;
  }

  /**
   * Captures rate limit headers from the response object.
   *
   * @param \OpenAI\Responses\Meta\MetaInformation|null $metaInformation
   *   Open AI meta information object.
   */
  protected function captureRateLimitHeaders(?MetaInformation $metaInformation): void {
    $this->rateLimitHeaders['x-ratelimit-limit-requests'] = $metaInformation?->requestLimit?->limit;
    $this->rateLimitHeaders['x-ratelimit-remaining-requests'] = $metaInformation?->requestLimit?->remaining;
    $this->rateLimitHeaders['x-ratelimit-reset-requests'] = $metaInformation?->requestLimit?->reset;
    $this->rateLimitHeaders['x-ratelimit-limit-tokens'] = $metaInformation?->tokenLimit?->limit;
    $this->rateLimitHeaders['x-ratelimit-remaining-tokens'] = $metaInformation?->tokenLimit?->remaining;
    $this->rateLimitHeaders['x-ratelimit-reset-tokens'] = $metaInformation?->tokenLimit?->reset;
  }

}
