<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Service\Reasoning;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionInput;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput;
use Drupal\ai\OperationType\Chat\Tools\ToolsInput;
use Drupal\ai\OperationType\Chat\Tools\ToolsPropertyInput;
use Drupal\flowdrop\DTO\Reason\ModelChoices;
use Drupal\flowdrop\DTO\Reason\ReasonRequest;
use Drupal\flowdrop\DTO\Reason\ReasonResult;
use Drupal\flowdrop\Service\Reasoning\ChatReasonerInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;

/**
 * The `drupal/ai`-backed reasoning implementation.
 *
 * The ONLY place `Drupal\ai\*` types appear in the reasoning path: it
 * translates FlowDrop's neutral {@see ReasonRequest} (neutral messages + native
 * ToolBinding tool definitions) into `drupal/ai`'s ChatInput / ChatMessage /
 * ToolsInput graph, calls the provider with function-calling enabled, and maps
 * the response back to a {@see ReasonResult}. Registered as
 * `flowdrop.chat_reasoner`, it overrides core's null reasoner so a Reason node
 * gains a real backend the moment this module is installed.
 *
 * It performs NO buffer repair or loop control — {@see
 * \Drupal\flowdrop\DTO\Reason\ToolPairing} and the Reason node own that; this
 * class only translates and calls.
 */
final class ChatReasoner implements ChatReasonerInterface {

  /**
   * Conversation roles replayed to the model (others are dropped).
   */
  private const ALLOWED_ROLES = ['user', 'assistant', 'tool'];

  public function __construct(
    private readonly AiModelService $aiModelService,
    private readonly AiProviderPluginManager $aiProviderManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function reason(ReasonRequest $request): ReasonResult {
    $model_config = $this->resolveModelConfig($request);
    $model_id = (string) ($model_config['id'] ?? '');

    $chat_messages = $this->buildChatMessages($request->getSystemPrompt(), $request->getMessages());
    if ($chat_messages === []) {
      throw new \RuntimeException('Reason request has no messages to reason over');
    }

    $chat_input = new ChatInput($chat_messages);
    // Function-calling: hand the model the tools wired into the node. Each
    // definition is {name, description, input_schema} — the native
    // ToolBinding::toDefinition() contract. The model picks; it does NOT run.
    $definitions = $request->getTools();
    if ($definitions !== []) {
      $chat_input->setChatTools($this->buildToolsInput($definitions));
    }

    $provider = $this->aiProviderManager->createInstance($model_config['provider'], [
      'temperature' => $request->getTemperature(),
      'max_tokens' => $request->getMaxTokens(),
    ]);
    $response = $provider->chat($chat_input, $model_id, []);

    $normalized = $response->getNormalized();
    $text = is_object($normalized) && method_exists($normalized, 'getText') ? (string) $normalized->getText() : '';
    $tool_calls = $this->extractToolCalls($normalized);

    return new ReasonResult($text, $tool_calls);
  }

  /**
   * {@inheritdoc}
   */
  public function getModelChoices(string $operationType = 'chat'): ModelChoices {
    $models = array_keys($this->aiModelService->getAvailableModels($operationType ?: 'chat'));
    $default = $this->aiModelService->getDefaultModelForOperationType($operationType ?: 'chat');
    // The base model service exposes only the chat operation type; role-aware
    // decorators can widen this.
    return new ModelChoices(
      $models,
      $default,
      [['value' => 'chat', 'label' => 'Chat']],
    );
  }

  /**
   * Resolves the model configuration for a request.
   *
   * Explicit model wins; otherwise the operation type's default, then the chat
   * default, then the first available model.
   *
   * @param \Drupal\flowdrop\DTO\Reason\ReasonRequest $request
   *   The request.
   *
   * @return array<string, mixed>
   *   The model config ({id, provider, …}).
   *
   * @throws \RuntimeException
   *   When no model can be resolved.
   */
  private function resolveModelConfig(ReasonRequest $request): array {
    $operation_type = $request->getOperationType() ?: 'chat';
    $model_id = $request->getModel();
    if ($model_id === '') {
      $model_id = (string) ($this->aiModelService->getDefaultModelForOperationType($operation_type) ?? '');
    }
    if ($model_id === '') {
      $model_id = (string) ($this->aiModelService->getDefaultModelForOperationType('chat') ?? '');
    }
    if ($model_id === '') {
      $available = array_keys($this->aiModelService->getAvailableModels('chat'));
      $model_id = (string) ($available[0] ?? '');
    }
    if ($model_id === '') {
      throw new \RuntimeException(sprintf('No AI model available for "%s". Connect an AI provider or bind a model role.', $operation_type));
    }
    $config = $this->aiModelService->getModel($model_id, 'chat') ?? $this->aiModelService->getModel($model_id);
    if (!$config) {
      throw new \RuntimeException(sprintf('Model "%s" not found.', $model_id));
    }
    return $config;
  }

  /**
   * Builds the ChatMessage list to send to the model.
   *
   * Combines the system prompt with the replayed conversation. Tool-result
   * turns carry their tool_call_id; assistant turns that requested tools are
   * rebuilt with those tool calls so the provider sees a well-formed tool-use /
   * tool-result history. The conversation is assumed already healed
   * ({@see \Drupal\flowdrop\DTO\Reason\ToolPairing}).
   *
   * @param string $system_prompt
   *   The system prompt.
   * @param array<int, \Drupal\flowdrop\DTO\Reason\ReasonMessage> $messages
   *   The conversation.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatMessage[]
   *   The chat messages.
   */
  private function buildChatMessages(string $system_prompt, array $messages): array {
    $out = [];
    if ($system_prompt !== '') {
      $out[] = new ChatMessage('system', $system_prompt);
    }

    foreach ($messages as $message) {
      $role = $message->getRole();
      // System prompt is owned by config, not the replayed history.
      if (!in_array($role, self::ALLOWED_ROLES, TRUE)) {
        continue;
      }
      $cm = new ChatMessage($role, $message->getContent());
      if ($role === 'tool' && $message->getToolCallId() !== NULL) {
        $cm->setToolsId($message->getToolCallId());
      }
      if ($role === 'assistant' && $message->getToolCalls() !== []) {
        $cm->setTools($this->rebuildToolOutputs($message->getToolCalls()));
      }
      $out[] = $cm;
    }

    return $out;
  }

  /**
   * Rebuilds ToolsFunctionOutput objects from stored tool-call data.
   *
   * @param array<int, array<string, mixed>> $tool_calls
   *   The stored calls, each {name, args, tool_call_id}.
   *
   * @return \Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput[]
   *   The reconstructed tool calls.
   */
  private function rebuildToolOutputs(array $tool_calls): array {
    $out = [];
    foreach ($tool_calls as $tc) {
      if (!is_array($tc)) {
        continue;
      }
      $fn = new ToolsFunctionOutput(NULL, (string) ($tc['tool_call_id'] ?? ''), []);
      $fn->setName((string) ($tc['name'] ?? ''));
      if (!empty($tc['args']) && is_array($tc['args'])) {
        $fn->addArguments($tc['args']);
      }
      $out[] = $fn;
    }
    return $out;
  }

  /**
   * Builds a `drupal/ai` ToolsInput from native tool definitions.
   *
   * Each definition is the native ToolBinding shape: {name, description,
   * input_schema:{type, properties:{propName:{type, description, ...}},
   * required:[…]}}. The object graph is built explicitly because ToolsInput
   * expects already-built property objects; the JSON-schema top-level
   * `required` array is folded into per-property descriptions (see below).
   *
   * @param array<int, array<string, mixed>> $definitions
   *   The tool definitions.
   *
   * @return \Drupal\ai\OperationType\Chat\Tools\ToolsInput
   *   The tools input.
   */
  private function buildToolsInput(array $definitions): ToolsInput {
    $functions = [];
    foreach ($definitions as $tool) {
      if (!is_array($tool) || empty($tool['name'])) {
        continue;
      }
      $fn = new ToolsFunctionInput((string) $tool['name']);
      if (isset($tool['description'])) {
        $fn->setDescription((string) $tool['description']);
      }
      $schema = is_array($tool['input_schema'] ?? NULL) ? $tool['input_schema'] : [];
      $properties = is_array($schema['properties'] ?? NULL) ? $schema['properties'] : [];
      $required = is_array($schema['required'] ?? NULL) ? $schema['required'] : [];
      foreach ($properties as $prop_name => $prop_def) {
        if (is_array($prop_def)) {
          // Do NOT set a per-property `required` flag. ToolsPropertyInput would
          // then emit `"required": <bool>` INSIDE each property — invalid JSON
          // Schema (draft 2020-12: `required` is an object-level array, not a
          // per-property boolean). OpenAI tolerates it; Anthropic rejects the
          // whole input_schema. Convey required-ness in the description
          // instead; capabilities validate their own args.
          if (in_array($prop_name, $required, TRUE)) {
            $prop_def['description'] = trim(($prop_def['description'] ?? '') . ' (required)');
          }
          $fn->setProperty($this->toPropertyInput((string) $prop_name, $prop_def));
        }
      }
      $functions[] = $fn;
    }
    return new ToolsInput($functions);
  }

  /**
   * Converts a plain property definition into a ToolsPropertyInput.
   *
   * Recurses into nested object properties (which need property objects too).
   *
   * @param string $name
   *   The property name.
   * @param array<string, mixed> $definition
   *   The property definition.
   *
   * @return \Drupal\ai\OperationType\Chat\Tools\ToolsPropertyInput
   *   The property input.
   */
  private function toPropertyInput(string $name, array $definition): ToolsPropertyInput {
    // FlowDrop's parameter-schema dialect marks required-ness as a BOOLEAN on
    // each property (`'required' => FALSE`). Passed through, ToolsPropertyInput
    // renders `"required": <bool>` inside the property — invalid JSON Schema
    // draft 2020-12 (`required` is an object-level array) and Anthropic rejects
    // the whole input_schema. Same trap as the object-level note in
    // buildToolsInput(): fold truthy into the description, then strip.
    if (isset($definition['required']) && is_bool($definition['required'])) {
      if ($definition['required']) {
        $definition['description'] = trim(($definition['description'] ?? '') . ' (required)');
      }
      unset($definition['required']);
    }
    // A nested object schema in JSON Schema proper carries `required` as the
    // LIST of its required child names (the editor's WebMCP tool schemas do).
    // ToolsPropertyInput::setRequired() takes a bool and would fatal on the
    // list, so fold it into the children's descriptions the same way the
    // top level does, then strip it.
    // ToolsPropertyInput needs a `type`; a JSON Schema property may carry only
    // `anyOf` / `oneOf` alternatives instead (a config value that may be a
    // string, a number or a boolean). Derive the type list from the members
    // — drupal/ai accepts a list of type names — and drop the alternatives,
    // whose per-member detail the model does not need to pick a value.
    $type_list = NULL;
    if (!isset($definition['type'])) {
      $alternatives = $definition['anyOf'] ?? $definition['oneOf'] ?? NULL;
      $types = [];
      if (is_array($alternatives)) {
        foreach ($alternatives as $alternative) {
          $member_type = is_array($alternative) ? ($alternative['type'] ?? NULL) : NULL;
          if (is_string($member_type) && !in_array($member_type, $types, TRUE)) {
            $types[] = $member_type;
          }
        }
      }
      // ToolsPropertyInput::setType() turns a list into `{anyOf: [...]}`,
      // which is not a JSON Schema `type`; the list is set below through the
      // custom-value path, which the renderer merges over `type` verbatim.
      $definition['type'] = $types === [] ? 'string' : $types[0];
      $type_list = count($types) > 1 ? $types : NULL;
      unset($definition['anyOf'], $definition['oneOf']);
    }
    $required_children = [];
    if (isset($definition['required']) && is_array($definition['required'])) {
      $required_children = array_values(array_filter($definition['required'], 'is_string'));
      unset($definition['required']);
    }
    $nested = NULL;
    if (isset($definition['properties']) && is_array($definition['properties'])) {
      $nested = [];
      foreach ($definition['properties'] as $child_name => $child_def) {
        if (is_array($child_def)) {
          if (in_array((string) $child_name, $required_children, TRUE)) {
            $child_def['description'] = trim(($child_def['description'] ?? '') . ' (required)');
          }
          $nested[] = $this->toPropertyInput((string) $child_name, $child_def);
        }
      }
      unset($definition['properties']);
    }
    $property = new ToolsPropertyInput($name, $definition);
    if ($type_list !== NULL) {
      $property->setCustomValue('type', $type_list);
    }
    if ($nested !== NULL) {
      $property->setProperties($nested);
    }
    return $property;
  }

  /**
   * Extracts {name, args, tool_call_id} from a normalized response message.
   *
   * @param mixed $normalized
   *   The provider's normalized response.
   *
   * @return array<int, array<string, mixed>>
   *   The tool calls the model requested (empty when it answered directly).
   */
  private function extractToolCalls(mixed $normalized): array {
    if (!is_object($normalized) || !method_exists($normalized, 'getTools')) {
      return [];
    }
    $tools = $normalized->getTools() ?? [];
    $calls = [];
    foreach ($tools as $tool) {
      if (!$tool instanceof ToolsFunctionOutput) {
        continue;
      }
      $args = [];
      foreach ($tool->getArguments() as $argument) {
        $args[$argument->getName()] = $argument->getValue();
      }
      $calls[] = [
        'name' => $tool->getName(),
        'args' => $args,
        'tool_call_id' => $tool->getToolId(),
      ];
    }
    return $calls;
  }

}
