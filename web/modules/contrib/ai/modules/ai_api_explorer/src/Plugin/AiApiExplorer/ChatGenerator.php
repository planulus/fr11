<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Xss;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerTrait;
use Drupal\Core\Render\Markup;
use League\CommonMark\CommonMarkConverter;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Dto\HostnameFilterDto;
use Drupal\ai\Dto\StructuredOutputSchema;
use Drupal\ai\Element\AiProviderConfiguration;
use Drupal\ai\Guardrail\AiGuardrailHelper;
use Drupal\ai\Guardrail\AiGuardrailSetInterface;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\StreamedChatMessageIteratorInterface;
use Drupal\ai\OperationType\Chat\Tools\ToolsInput;
use Drupal\ai\OperationType\GenericType\DocumentFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\Response\AiStreamedResponse;
use Drupal\ai\Service\AiProviderFormHelper;
use Drupal\ai\Service\AiValidatorInterface;
use Drupal\ai\Service\FunctionCalling\ExecutableFunctionCallInterface;
use Drupal\ai\Service\FunctionCalling\FunctionCallPluginManager;
use Drupal\ai\Service\FunctionCalling\FunctionGroupPluginManager;
use Drupal\ai\Utility\Textarea;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerHelper;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds a chat history, runs it against a model and shows every turn.
 *
 * A chat is one run: its input holds the messages and the request settings,
 * and it is stored again after every turn. Without run history the chat
 * lives in the form state until the page is left.
 */
#[AiApiExplorer(
  id: 'chat_generator',
  title: new TranslatableMarkup('Chat Explorer'),
  description: new TranslatableMarkup('Build message histories with tools, files and JSON schemas, then inspect every turn.'),
  operation_types: ['chat'],
)]
final class ChatGenerator extends AiApiExplorerPluginBase {

  use MessengerTrait;

  /**
   * The ID of the wrapper the AJAX buttons replace.
   */
  public const WRAPPER = 'aie-chat';

  /**
   * The most rounds of tool calls when results go straight back.
   */
  public const MAX_ROUNDS = 5;

  /**
   * The form state key of the open chat.
   */
  private const CHAT_KEY = 'ai_api_explorer_chat';

  /**
   * The longest raw response kept per message, in bytes.
   */
  private const RAW_LIMIT = 50000;

  /**
   * The settings a chat keeps besides its messages.
   */
  private const SETTINGS = [
    'provider',
    'tools',
    'tool_mode',
    'stream',
    'structured',
    'schema',
    'guardrail_set',
    'markdown',
  ];

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    RequestStack $requestStack,
    AiProviderFormHelper $aiProviderHelper,
    ExplorerHelper $explorerHelper,
    AiProviderPluginManager $providerManager,
    protected FunctionCallPluginManager $functionCallPluginManager,
    protected AiGuardrailHelper $aiGuardrailHelper,
    protected AiValidatorInterface $aiValidator,
    protected FunctionGroupPluginManager $functionGroupPluginManager,
    protected CommonMarkConverter $markdownConverter,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $requestStack, $aiProviderHelper, $explorerHelper, $providerManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('request_stack'),
      $container->get('ai.form_helper'),
      $container->get('ai_api_explorer.helper'),
      $container->get('ai.provider'),
      $container->get('plugin.manager.ai.function_calls'),
      $container->get('ai.guardrail_helper'),
      $container->get('ai.validator'),
      $container->get('plugin.manager.ai.function_groups'),
      $container->get('ai_api_explorer.chat_markdown_converter'),
    );
    $instance->setMessenger($container->get('messenger'));
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $chat = $this->getChat($form_state);
    $input = $chat->getInput() + $this->defaultInput();

    $form['#theme'] = 'ai_api_explorer_chat';
    $form['#aie_explorer'] = $this->getPluginId();
    // The address of the open chat, so a reload opens it again.
    $form['#aie_chat_url'] = Url::fromRoute('<current>', [], [
      'query' => $chat->isNew() ? [] : ['chat' => $chat->uuid()],
    ])->toString();
    $form['#prefix'] = '<div id="' . self::WRAPPER . '">';
    $form['#suffix'] = '</div>';
    $form['#attached']['library'][] = 'ai_api_explorer/explorer_ui';
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.chat';

    $form['chats'] = $this->buildChats($chat);
    $form['thread'] = $this->buildThread($chat, $input, $form_state);
    $form['settings'] = $this->buildSettings($input);
    $form['import'] = $this->buildImport();
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement()['#name'] ?? '';
    $chat = $this->getChat($form_state);
    $input = $this->readSettings($chat->getInput() + $this->defaultInput(), $form_state);
    $messages = $input['messages'];
    $call = FALSE;

    switch ($trigger) {
      case 'aie_chat_send':
      case 'aie_chat_add':
        $messages = $this->addComposed($messages, $input, $form_state);
        $call = $trigger === 'aie_chat_send' && $messages && $this->lastRole($messages) !== 'assistant';
        break;

      case 'aie_chat_continue':
        $call = (bool) $messages;
        break;

      case 'aie_chat_stream':
        // The browser shows the answer while it streams, then sends it back
        // with "aie_chat_stream_done" to add it to the history. Tools run
        // then, not twice.
        $input['messages'] = $this->addComposed($messages, $input, $form_state, FALSE);
        // Drupal deletes a cached form once it is submitted, unless it is
        // rebuilt. This request only streams, so keep the cached form for the
        // request that adds the answer.
        $form_state->disableCache();
        $token = (string) ($form_state->getUserInput()['aie_stream_token'] ?? '');
        $form_state->setResponse($this->streamAnswer($input, preg_match('/^[a-z0-9]{16,64}$/', $token) ? $token : 'aie-stream-end'));
        return;

      case 'aie_chat_stream_done':
        $messages = $this->addComposed($messages, $input, $form_state);
        $answer = $this->streamedAnswer((string) $form_state->getValue('streamed_answer'));
        $user_input = $form_state->getUserInput();
        unset($user_input['streamed_answer']);
        $form_state->setUserInput($user_input);
        if ($answer !== NULL) {
          $messages[] = $answer;
          if (!empty($answer['tool_calls']) && $input['tool_mode'] !== 'show') {
            $messages = array_merge($messages, $this->runToolCalls($answer['tool_calls']));
            $call = $input['tool_mode'] === 'continue';
          }
        }
        break;

      case 'aie_chat_rerun_all':
        $first = $this->firstPromptIndex($messages);
        if ($first !== NULL) {
          $messages = array_slice($messages, 0, $first + 1);
          $call = TRUE;
        }
        break;

      case 'aie_chat_clear':
        $messages = [];
        $this->endEdit($form_state);
        break;

      case 'aie_chat_action':
        $action = (string) $form_state->getValue('chat_action');
        if (str_starts_with($action, 'delete-chat:')) {
          $this->deleteChat(substr($action, 12), $form_state);
          return;
        }
        [$messages, $call] = $this->applyAction($messages, $action, $form_state);
        $user_input = $form_state->getUserInput();
        unset($user_input['chat_action']);
        $form_state->setUserInput($user_input);
        break;

      case 'aie_chat_cancel_edit':
        $this->endEdit($form_state);
        break;

      case 'aie_chat_import':
        $this->importChat($chat, $input, $form_state);
        $form_state->setRebuild();
        return;

      default:
        $form_state->setRebuild();
        return;
    }

    $input['messages'] = array_values($messages);
    // An edit of a message that is gone ends.
    $editing = $form_state->get('aie_chat_editing');
    if ($editing !== NULL && !isset($input['messages'][$editing])) {
      $this->endEdit($form_state);
    }
    if ($call) {
      $input = $this->callModel($input);
    }
    $this->saveChat($chat, $input, $form_state);
    $form_state->setRebuild();
  }

  /**
   * Adds the composer message to the history, or saves the edited message.
   *
   * @param array $messages
   *   The history.
   * @param array $input
   *   The chat input, for the tool mode.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param bool $run_tools
   *   Whether changed tool calls of an edited message run again.
   *
   * @return array
   *   The history with the message.
   */
  protected function addComposed(array $messages, array $input, FormStateInterface $form_state, bool $run_tools = TRUE): array {
    $message = $this->readComposer($form_state);
    $editing = $form_state->get('aie_chat_editing');
    if ($message !== NULL) {
      if ($editing !== NULL && isset($messages[$editing])) {
        $old_calls = $messages[$editing]['tool_calls'] ?? [];
        $messages[$editing] = $message + $messages[$editing];
        // Changed arguments make the old results stale: run those calls
        // again, unless calls are only shown.
        if ($run_tools && $old_calls && $input['tool_mode'] !== 'show') {
          $messages = $this->rerunChangedCalls($messages, $editing, $old_calls);
        }
      }
      else {
        $messages[] = $message;
      }
    }
    $this->endEdit($form_state, $message !== NULL);
    return $messages;
  }

  /**
   * Ends editing a message.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param bool $clear
   *   Whether to empty the composer too.
   */
  protected function endEdit(FormStateInterface $form_state, bool $clear = TRUE): void {
    $form_state->set('aie_chat_editing', NULL);
    if ($clear) {
      $this->clearComposer($form_state);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getResponse(array &$form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * Deletes one of the user's chats; deleting the open one starts a new chat.
   *
   * @param string $uuid
   *   The UUID of the chat.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function deleteChat(string $uuid, FormStateInterface $form_state): void {
    $form_state->setRebuild();
    $user_input = $form_state->getUserInput();
    unset($user_input['chat_action']);
    $form_state->setUserInput($user_input);
    // Only the user's own chats of this explorer, and only with access.
    $chat = $this->runManager()->loadOwnRun($uuid, $this->getPluginId());
    if (!$chat || !$chat->access('delete')) {
      $this->messenger()->addError($this->t('That chat no longer exists.'));
      return;
    }
    $open = $this->getChat($form_state)->uuid() === $chat->uuid();
    $chat->delete();
    if ($open) {
      $form_state->set(self::CHAT_KEY, $this->newChat());
      $this->endEdit($form_state);
    }
    $this->messenger()->addStatus($this->t('The chat was deleted.'));
  }

  /**
   * Applies a message action: delete, edit, run again, retry or move.
   *
   * @param array $messages
   *   The history.
   * @param string $action
   *   The action and the message index, as "delete:3", or "move:3:1" to move
   *   message 3 to position 1.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state, for editing.
   *
   * @return array
   *   The changed history, and whether to call the model.
   */
  protected function applyAction(array $messages, string $action, FormStateInterface $form_state): array {
    [$name, $index, $target] = array_pad(explode(':', $action, 3), 3, '');
    $index = (int) $index;
    if (!isset($messages[$index])) {
      return [$messages, FALSE];
    }
    // The old positions in their new order, so an open edit follows its
    // message.
    $order = array_keys($messages);
    $call = FALSE;
    switch ($name) {
      case 'delete':
        array_splice($order, $index, 1);
        break;

      case 'edit':
      case 'args':
        $form_state->set('aie_chat_editing', $index);
        $form_state->set('aie_chat_composer', $messages[$index]);
        $form_state->set('aie_chat_focus', $name === 'args' ? 'tool_calls' : 'message');
        $user_input = $form_state->getUserInput();
        unset($user_input['message'], $user_input['role'], $user_input['tool_call_id'], $user_input['tool_calls']);
        $form_state->setUserInput($user_input);
        break;

      case 'retry':
        // Drop the failed answer and ask again.
        if (!empty($messages[$index]['error'])) {
          array_splice($order, $index, 1);
          $call = count($order) > 0;
        }
        break;

      case 'continue':
        // Send tool results the model has not seen yet.
        $call = $this->pendingToolResults($messages);
        break;

      case 'move':
        $target = (int) $target;
        if ($target !== $index && isset($messages[$target])) {
          $moved = array_splice($order, $index, 1);
          array_splice($order, $target, 0, $moved);
        }
        break;

      case 'rerun':
        // Run again from the prompt this message answers, or from itself.
        if (!$this->canRerun($messages, $index)) {
          $this->messenger()->addWarning($this->t('There is no user message before this one to run again from.'));
          break;
        }
        $order = array_slice($order, 0, $messages[$index]['role'] === 'assistant' ? $index : $index + 1);
        $call = TRUE;
        break;

      case 'up':
        if ($index > 0) {
          [$order[$index - 1], $order[$index]] = [$order[$index], $order[$index - 1]];
        }
        break;
    }
    $editing = $form_state->get('aie_chat_editing');
    if ($editing !== NULL) {
      $position = array_search($editing, $order, TRUE);
      if ($position === FALSE) {
        $this->endEdit($form_state);
      }
      else {
        $form_state->set('aie_chat_editing', $position);
      }
    }
    return [array_map(fn (int $old) => $messages[$old], $order), $call];
  }

  /**
   * Whether "Run again" from a message has a user message to send.
   *
   * @param array $messages
   *   The history.
   * @param int $index
   *   The message index.
   *
   * @return bool
   *   TRUE when a user message comes before an answer, or is the message.
   */
  protected function canRerun(array $messages, int $index): bool {
    $first = $this->firstPromptIndex($messages);
    return $first !== NULL && $first <= $index;
  }

  /**
   * Returns the open chat, creating an empty one when there is none.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface
   *   The chat, stored or not.
   */
  protected function getChat(FormStateInterface $form_state): ExplorerRunInterface {
    $chat = $form_state->get(self::CHAT_KEY);
    if ($chat instanceof ExplorerRunInterface) {
      return $chat;
    }
    $query = $this->getRequest()->query;
    $uuid = (string) $query->get('chat', $query->get('run', ''));
    $chat = $uuid !== '' ? $this->runManager()->loadOwnRun($uuid, $this->getPluginId()) : NULL;
    $chat ??= $this->newChat();
    $form_state->set(self::CHAT_KEY, $chat);
    return $chat;
  }

  /**
   * Creates an empty, unsaved chat.
   */
  protected function newChat(): ExplorerRunInterface {
    return $this->runManager()->create($this->getPluginId(), [
      'label' => '',
      'status' => ExplorerRunStatus::Success->value,
      'input' => $this->defaultInput(),
    ]);
  }

  /**
   * Returns the input of a new chat.
   */
  protected function defaultInput(): array {
    return [
      'messages' => [],
      'system' => '',
      'provider' => NULL,
      'tools' => [],
      'tool_mode' => 'run',
      'stream' => FALSE,
      'structured' => FALSE,
      'schema' => '',
      'guardrail_set' => '',
      'markdown' => FALSE,
    ];
  }

  /**
   * Stores the chat after a change.
   */
  protected function saveChat(ExplorerRunInterface $chat, array $input, FormStateInterface $form_state): void {
    $chat->set('input', $input);
    $chat->set('label', $this->chatTitle($input['messages']));
    $last = $this->lastAssistant($input['messages']);
    $failed = $this->lastFailure($input['messages']);
    if ($last) {
      $chat->set('provider', (string) ($last['meta']['provider'] ?? ''));
      $chat->set('model', (string) ($last['meta']['model'] ?? ''));
      $chat->set('usage', (array) ($last['meta']['usage'] ?? []));
      $chat->set('duration', $last['meta']['duration'] ?? NULL);
    }
    $chat->setStatus($failed === NULL ? ExplorerRunStatus::Success : ExplorerRunStatus::Error);
    $chat->set('error', (string) $failed);
    // Keep the files of the messages with the chat, so they stay while the
    // chat does.
    $fids = [];
    foreach ($input['messages'] as $message) {
      foreach ($message['files'] ?? [] as $fid) {
        $fids[(int) $fid] = ['target_id' => (int) $fid];
      }
    }
    $chat->set('files', array_values($fids));
    // A new chat is stored once it has a message; a stored one also when it
    // is emptied, so the cleared messages do not come back.
    if ($this->runManager()->isEnabled() && ($input['messages'] || !$chat->isNew())) {
      $chat->save();
      $this->runManager()->enforceLimit((int) $chat->getOwnerId(), $this->getPluginId());
    }
    $form_state->set(self::CHAT_KEY, $chat);
  }

  /**
   * Reads the request settings into the chat input.
   */
  protected function readSettings(array $input, FormStateInterface $form_state): array {
    $values = $form_state->getUserInput();
    if (isset($values['provider']) && is_array($form_state->getValue('provider'))) {
      $input['provider'] = $form_state->getValue('provider');
    }
    foreach (['system', 'tool_mode', 'schema', 'guardrail_set'] as $key) {
      if (array_key_exists($key, $values)) {
        $input[$key] = (string) $form_state->getValue($key, $values[$key]);
      }
    }
    // Checkboxes leave no input when unchecked, so look at the form build.
    if (array_key_exists('system', $values)) {
      foreach (['stream', 'structured', 'markdown'] as $key) {
        $input[$key] = !empty($values[$key]);
      }
    }
    // Each picked tool posts its plugin ID; none picked posts nothing.
    if (array_key_exists('system', $values)) {
      $picked = array_filter((array) ($values['tools'] ?? []), 'is_string');
      $input['tools'] = array_values(array_unique(array_filter($picked, fn (string $id) => $this->functionCallPluginManager->hasDefinition($id))));
    }
    return $input;
  }

  /**
   * Reads the composer into a message, or NULL when it is empty.
   */
  protected function readComposer(FormStateInterface $form_state): ?array {
    $text = trim((string) $form_state->getValue('message'));
    $attachment = $form_state->getValue('attachment');
    $fids = is_array($attachment) ? ($attachment['fids'] ?? $attachment) : [];
    $fids = array_values(array_filter(array_map('intval', (array) $fids)));
    $role = (string) $form_state->getValue('role') ?: 'user';
    $role = in_array($role, ['user', 'assistant', 'tool'], TRUE) ? $role : 'user';
    // Only an assistant message calls tools.
    $tool_calls = NULL;
    $calls_json = trim((string) $form_state->getValue('tool_calls'));
    if ($role === 'assistant' && $calls_json !== '') {
      $decoded = Json::decode($calls_json);
      if (is_array($decoded)) {
        $tool_calls = array_values(array_filter($this->importToolCalls($decoded), fn (array $call) => $call['name'] !== ''));
      }
      else {
        $this->messenger()->addError($this->t('The tool calls are not valid JSON, so they were kept as they were.'));
      }
    }
    if ($text === '' && !$fids && !$tool_calls) {
      return NULL;
    }
    $message = [
      'role' => $role,
      'text' => $text,
      'files' => $fids,
    ];
    if ($tool_calls !== NULL) {
      $message['tool_calls'] = $tool_calls;
    }
    if ($message['role'] === 'tool') {
      $message['tool_call_id'] = trim((string) $form_state->getValue('tool_call_id'));
    }
    return $message;
  }

  /**
   * Runs the tool calls of an edited message again when their input changed.
   *
   * The new result takes the place of the old one, or follows the message
   * and its other results.
   *
   * @param array $messages
   *   The history, with the edited message.
   * @param int $index
   *   The index of the edited message.
   * @param array $old_calls
   *   The tool calls before the edit.
   *
   * @return array
   *   The history with the new results.
   */
  protected function rerunChangedCalls(array $messages, int $index, array $old_calls): array {
    $before = [];
    foreach ($old_calls as $call) {
      $before[(string) ($call['id'] ?? '')] = $call;
    }
    $changed = array_values(array_filter($messages[$index]['tool_calls'] ?? [], fn (array $call) => ($before[$call['id']] ?? NULL) !== $call));
    if (!$changed) {
      return $messages;
    }
    $new_results = $this->runToolCalls($changed);
    if (count($new_results) < count($changed)) {
      $this->messenger()->addWarning($this->t('Tools that are not available on this site did not run again. Their old results are kept.'));
    }
    foreach ($new_results as $result) {
      // The results of a message follow it as tool messages.
      $insert = $index + 1;
      $replaced = FALSE;
      for ($i = $index + 1; isset($messages[$i]) && $messages[$i]['role'] === 'tool'; $i++) {
        if (($messages[$i]['tool_call_id'] ?? '') === $result['tool_call_id']) {
          $messages[$i] = $result;
          $replaced = TRUE;
          break;
        }
        $insert = $i + 1;
      }
      if (!$replaced) {
        array_splice($messages, $insert, 0, [$result]);
      }
    }
    return $messages;
  }

  /**
   * Empties the composer after a message was added.
   */
  protected function clearComposer(FormStateInterface $form_state): void {
    $form_state->set('aie_chat_composer', NULL);
    $form_state->set('aie_chat_focus', NULL);
    $user_input = $form_state->getUserInput();
    unset($user_input['message'], $user_input['tool_call_id'], $user_input['tool_calls'], $user_input['attachment'], $user_input['files']['attachment']);
    $user_input['role'] = 'user';
    $form_state->setUserInput($user_input);
    $form_state->setValue('attachment', []);
  }

  /**
   * Calls the model with the history and adds its answers.
   *
   * Tool calls run, or not, as the tool mode says. When results go straight
   * back, the model gets them until it answers, at most MAX_ROUNDS times.
   *
   * @param array $input
   *   The chat input.
   *
   * @return array
   *   The input with the new messages.
   */
  protected function callModel(array $input): array {
    $rounds = $input['tool_mode'] === 'continue' ? self::MAX_ROUNDS : 1;
    for ($round = 0; $round < $rounds; $round++) {
      $start = hrtime(TRUE);
      try {
        [$provider, $provider_id, $model_id] = $this->createProviderFromValue((array) $input['provider'], 'chat');
        $chat_input = $this->buildChatInput($input);
        $output = $provider->chat($chat_input, $model_id, ['chat_generation', 'ai_api_explorer']);
        $answer = $this->answerMessage($output, $provider_id, $model_id, $start);
        $answer['meta']['limit'] = $this->tokenLimit((array) $input['provider']);
        $answer['meta']['request'] = $this->requestSummary($input, $chat_input, $model_id);
        $input['messages'][] = $this->checkSchema($answer, $input);
      }
      catch (\Throwable $exception) {
        $input['messages'][] = [
          'role' => 'assistant',
          'text' => '',
          'error' => $exception->getMessage() ?: get_class($exception),
          'meta' => ['duration' => (int) round((hrtime(TRUE) - $start) / 1000000)],
        ];
        break;
      }
      if (empty($answer['tool_calls']) || $input['tool_mode'] === 'show') {
        break;
      }
      $input['messages'] = array_merge($input['messages'], $this->runToolCalls($answer['tool_calls']));
      if ($input['tool_mode'] !== 'continue') {
        break;
      }
    }
    return $input;
  }

  /**
   * Streams the answer to the history as plain text.
   *
   * The text comes first, then the end marker and the answer as a message of
   * the history in JSON, which the browser sends back to be stored.
   *
   * @param array $input
   *   The chat input, with the new user message.
   * @param string $marker
   *   The end marker the browser asked for.
   *
   * @return \Drupal\ai\Response\AiStreamedResponse
   *   The response.
   */
  protected function streamAnswer(array $input, string $marker): AiStreamedResponse {
    $start = hrtime(TRUE);
    $failed = fn (\Throwable $exception): array => [
      'role' => 'assistant',
      'text' => '',
      'error' => $exception->getMessage() ?: get_class($exception),
      'meta' => ['duration' => (int) round((hrtime(TRUE) - $start) / 1000000)],
    ];
    try {
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue((array) $input['provider'], 'chat');
      $chat_input = $this->buildChatInput(['stream' => TRUE] + $input);
      $output = $provider->chat($chat_input, $model_id, ['chat_generation', 'ai_api_explorer']);
    }
    catch (\Throwable $exception) {
      $answer = $failed($exception);
      return new AiStreamedResponse(function () use ($answer, $marker) {
        echo "\n" . $marker . Json::encode($answer);
      });
    }
    return new AiStreamedResponse(function () use ($output, $provider_id, $model_id, $start, $input, $chat_input, $marker, $failed) {
      try {
        $normalized = $output->getNormalized();
        if ($normalized instanceof StreamedChatMessageIteratorInterface) {
          foreach ($normalized as $chunk) {
            echo $chunk->getText();
            flush();
          }
          $output = $normalized->reconstructChatOutput();
        }
        else {
          echo $normalized->getText();
        }
        $answer = $this->answerMessage($output, $provider_id, $model_id, $start);
        $answer['meta']['limit'] = $this->tokenLimit((array) $input['provider']);
        $answer['meta']['request'] = $this->requestSummary(['stream' => TRUE] + $input, $chat_input, $model_id);
        $answer = $this->checkSchema($answer, $input);
      }
      catch (\Throwable $exception) {
        $answer = $failed($exception);
      }
      echo "\n" . $marker . Json::encode($answer);
      flush();
    });
  }

  /**
   * Reads a streamed answer the browser sends back into a history message.
   *
   * It is the user's own chat, so this only keeps the known keys and types.
   */
  protected function streamedAnswer(string $json): ?array {
    $data = Json::decode($json);
    if (!is_array($data)) {
      return NULL;
    }
    $meta = is_array($data['meta'] ?? NULL) ? $data['meta'] : [];
    $scalars = fn (mixed $value): array => is_array($value) ? array_filter($value, fn ($item) => is_scalar($item)) : [];
    $answer = [
      'role' => 'assistant',
      'text' => is_string($data['text'] ?? NULL) ? $data['text'] : '',
      'tool_calls' => $this->importToolCalls($data['tool_calls'] ?? []),
      'meta' => array_filter([
        'provider' => is_string($meta['provider'] ?? NULL) ? $meta['provider'] : NULL,
        'model' => is_string($meta['model'] ?? NULL) ? $meta['model'] : NULL,
        'usage' => $scalars($meta['usage'] ?? NULL),
        'rate_limits' => $scalars($meta['rate_limits'] ?? NULL),
        'metadata' => $scalars($meta['metadata'] ?? NULL),
        'finish' => is_string($meta['finish'] ?? NULL) ? $meta['finish'] : NULL,
        'duration' => is_numeric($meta['duration'] ?? NULL) ? (int) $meta['duration'] : NULL,
        'limit' => is_numeric($meta['limit'] ?? NULL) ? (int) $meta['limit'] : NULL,
        'raw' => is_string($meta['raw'] ?? NULL) ? mb_strcut($meta['raw'], 0, self::RAW_LIMIT) : NULL,
        'request' => is_array($meta['request'] ?? NULL) ? $meta['request'] : NULL,
      ], fn ($value) => $value !== NULL),
    ];
    if (is_string($data['error'] ?? NULL) && $data['error'] !== '') {
      $answer['error'] = $data['error'];
    }
    if (is_array($data['schema_errors'] ?? NULL)) {
      $answer['schema_errors'] = array_values(array_filter($data['schema_errors'], 'is_string'));
    }
    if (($data['schema_missing'] ?? NULL) === TRUE) {
      $answer['schema_missing'] = TRUE;
    }
    return $answer;
  }

  /**
   * Turns a chat output into a message of the history.
   */
  protected function answerMessage(ChatOutput $output, string $provider_id, string $model_id, int $start): array {
    $normalized = $output->getNormalized();
    $text = '';
    $tool_calls = [];
    if ($normalized instanceof ChatMessage) {
      $text = $normalized->getText();
      foreach ($normalized->getTools() ?? [] as $tool) {
        $arguments = [];
        foreach ($tool->getArguments() as $argument) {
          $arguments[$argument->getName()] = $argument->getValue();
        }
        $tool_calls[] = [
          'id' => $tool->getToolId(),
          'name' => $tool->getName(),
          'arguments' => $arguments,
        ];
      }
    }
    else {
      // A stream: read it to the end.
      foreach ($normalized as $chunk) {
        $text .= $chunk->getText();
      }
      $output = $normalized->reconstructChatOutput();
    }
    $usage = array_filter($output->getTokenUsage()->toArray(), fn ($value) => $value !== NULL);
    $rate_limits = array_filter($output->getRateLimits()->toArray(), fn ($value) => $value !== NULL);
    $metadata = $output->getMetadata();
    $raw = (string) Json::encode($output->getRawOutput());
    // Some providers pass an object that encodes to nothing, such as a stream.
    if (in_array($raw, ['{}', '[]', 'null'], TRUE)) {
      $raw = '';
    }
    return [
      'role' => 'assistant',
      'text' => $text,
      'tool_calls' => $tool_calls,
      'meta' => [
        'provider' => $provider_id,
        'model' => $model_id,
        'usage' => $usage,
        'rate_limits' => $rate_limits,
        'metadata' => is_array($metadata) ? array_filter($metadata, 'is_scalar') : [],
        'finish' => is_array($metadata) ? (string) ($metadata['finish_reason'] ?? '') : '',
        'duration' => (int) round((hrtime(TRUE) - $start) / 1000000),
        'raw' => strlen($raw) > self::RAW_LIMIT ? substr($raw, 0, self::RAW_LIMIT) . '…' : $raw,
      ],
    ];
  }

  /**
   * Runs the tool calls of an answer and returns the tool messages.
   *
   * @param array $tool_calls
   *   The tool calls, each with id, name and arguments.
   *
   * @return array
   *   One tool message per call.
   */
  protected function runToolCalls(array $tool_calls): array {
    $messages = [];
    $message = $this->historyMessage(['role' => 'assistant', 'text' => '', 'tool_calls' => $tool_calls]);
    // Calls of tools that no longer exist are left out, so read the ID and
    // name from each tool rather than by position.
    foreach ($message->getTools() ?? [] as $tool) {
      $call = ['id' => $tool->getToolId(), 'name' => $tool->getName()];
      $start = hrtime(TRUE);
      $result = [
        'role' => 'tool',
        'tool_call_id' => (string) $call['id'],
        'tool_name' => (string) $call['name'],
        'status' => 'ok',
        'text' => '',
      ];
      try {
        $function = $this->functionCallPluginManager->convertToolResponseToObject($tool);
        $violations = $function->validateContexts();
        if ($violations->count()) {
          $errors = [];
          foreach ($violations as $violation) {
            $errors[] = $violation->getRoot()->getDataDefinition()->getLabel() . ': ' . $violation->getMessage();
          }
          $result['status'] = 'invalid';
          $result['text'] = implode("\n", $errors);
        }
        elseif ($function instanceof ExecutableFunctionCallInterface) {
          $function->execute();
          $result['text'] = (string) $function->getReadableOutput();
        }
        else {
          $result['status'] = 'invalid';
          $result['text'] = 'This tool cannot run here.';
        }
      }
      catch (\Throwable $exception) {
        $result['status'] = 'error';
        $result['text'] = $exception->getMessage() ?: get_class($exception);
      }
      $result['duration'] = (int) round((hrtime(TRUE) - $start) / 1000000);
      $messages[] = $result;
    }
    return $messages;
  }

  /**
   * Builds the chat input of the AI module from the history and settings.
   */
  protected function buildChatInput(array $input): ChatInput {
    $messages = [];
    foreach ($input['messages'] as $message) {
      if (empty($message['error'])) {
        $messages[] = $this->historyMessage($message);
      }
    }
    $chat_input = new ChatInput($messages);
    if (trim((string) $input['system']) !== '') {
      $chat_input->setSystemPrompt((string) $input['system']);
    }
    $functions = [];
    foreach ($input['tools'] as $tool_id) {
      if ($this->functionCallPluginManager->hasDefinition($tool_id)) {
        $functions[] = $this->functionCallPluginManager->createInstance($tool_id)->normalize();
      }
    }
    if ($functions) {
      $chat_input->setChatTools(new ToolsInput($functions));
    }
    if (!empty($input['structured']) && ($schema = $this->schema((string) $input['schema']))) {
      $chat_input->setChatStructuredJsonSchema(new StructuredOutputSchema(
        json_schema: $schema['schema'],
        name: $schema['name'],
        description: $schema['description'],
        strict: $schema['strict'],
      ));
    }
    if (!empty($input['stream'])) {
      $chat_input->setStreamedOutput(TRUE);
    }
    if (!empty($input['guardrail_set'])) {
      $chat_input = $this->aiGuardrailHelper->applyGuardrailSetToChatInput($input['guardrail_set'], $chat_input);
    }
    if (!empty($input['markdown'])) {
      $chat_input->setHostnameFilter(new HostnameFilterDto(markdownMode: TRUE));
    }
    return $chat_input;
  }

  /**
   * Builds one message of the AI module from a message of the history.
   */
  protected function historyMessage(array $message): ChatMessage {
    $data = [
      'role' => $message['role'],
      'text' => (string) ($message['text'] ?? ''),
    ];
    if (!empty($message['tool_calls'])) {
      $data['tools'] = [];
      foreach ($message['tool_calls'] as $call) {
        try {
          $this->functionCallPluginManager->getFunctionCallFromFunctionName((string) $call['name']);
        }
        catch (\Throwable $exception) {
          // A tool that no longer exists cannot be replayed.
          continue;
        }
        $data['tools'][] = $this->renderedToolCall($call);
      }
    }
    if ($message['role'] === 'tool' && !empty($message['tool_call_id'])) {
      $data['tool_id'] = (string) $message['tool_call_id'];
    }
    $chat_message = ChatMessage::fromArray($data);
    foreach ($this->messageFiles($message) as $file) {
      $mime = (string) $file->getMimeType();
      $binary = (string) file_get_contents($file->getFileUri());
      if (str_starts_with($mime, 'image/')) {
        $chat_message->setImage(new ImageFile($binary, $mime, $file->getFilename()));
      }
      else {
        $chat_message->setFile(new DocumentFile($binary, $mime, $file->getFilename()));
      }
    }
    return $chat_message;
  }

  /**
   * Returns a tool call in the shape ChatMessage::fromArray() reads.
   */
  protected function renderedToolCall(array $call): array {
    return [
      'id' => (string) ($call['id'] ?? ''),
      'function' => [
        'name' => (string) ($call['name'] ?? ''),
        'arguments' => Json::encode((object) ($call['arguments'] ?? [])),
      ],
    ];
  }

  /**
   * Loads the files of a message that the user may use.
   *
   * @return \Drupal\file\FileInterface[]
   *   The files.
   */
  protected function messageFiles(array $message): array {
    $files = [];
    foreach ($message['files'] ?? [] as $fid) {
      $file = File::load((int) $fid);
      if ($file instanceof FileInterface && $file->access('download')) {
        $files[] = $file;
      }
    }
    return $files;
  }

  /**
   * Parses the JSON schema setting.
   *
   * @return array|null
   *   The schema, name, description and strict flag, or NULL.
   */
  protected function schema(string $json): ?array {
    $schema = Json::decode($json);
    if (!is_array($schema) || (!isset($schema['schema']) && !isset($schema['properties'])) || self::hasExternalReference($schema)) {
      return NULL;
    }
    // A full schema with name and strict keys needs a schema in it.
    if (isset($schema['schema']) && (!is_array($schema['schema']) || !$schema['schema'])) {
      return NULL;
    }
    return [
      'schema' => $schema['schema'] ?? $schema,
      'name' => (string) ($schema['name'] ?? 'json_schema'),
      'description' => (string) ($schema['description'] ?? ''),
      'strict' => !empty($schema['strict']),
    ];
  }

  /**
   * Checks an answer against the schema its request sent.
   *
   * With structured output on but no usable schema, the request went out
   * without one. The answer is marked instead, so the thread can say so.
   *
   * @param array $answer
   *   The answer, as a message of the history.
   * @param array $input
   *   The chat input the request was built from.
   *
   * @return array
   *   The answer, with its schema errors or the mark.
   */
  protected function checkSchema(array $answer, array $input): array {
    if (empty($input['structured'])) {
      return $answer;
    }
    $schema = $this->schema((string) $input['schema']);
    if ($schema === NULL) {
      $answer['schema_missing'] = TRUE;
    }
    elseif ($answer['text'] !== '') {
      $answer['schema_errors'] = $this->aiValidator->validateJsonSchema($answer['text'], $schema['schema']);
    }
    return $answer;
  }

  /**
   * Refuses a schema that references another document.
   *
   * @param array $element
   *   The schema element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateSchema(array &$element, FormStateInterface $form_state): void {
    $schema = Json::decode((string) ($element['#value'] ?? ''));
    if (is_array($schema) && self::hasExternalReference($schema)) {
      $form_state->setError($element, new TranslatableMarkup('The schema has a $ref to another document, which is not supported. Reference parts of the schema itself, such as "#/definitions/name".'));
    }
  }

  /**
   * Whether a schema has a $ref that points outside itself.
   *
   * Such a reference would be fetched from a URL or a file when the answer
   * is checked, so it is refused.
   *
   * @param array $schema
   *   The schema, or a part of it.
   *
   * @return bool
   *   TRUE when a $ref does not start with "#".
   */
  protected static function hasExternalReference(array $schema): bool {
    foreach ($schema as $key => $value) {
      if ($key === '$ref' && is_string($value) && !str_starts_with(trim($value), '#')) {
        return TRUE;
      }
      if (is_array($value) && self::hasExternalReference($value)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Summarizes the request a turn sent, for the Request view.
   */
  protected function requestSummary(array $input, ChatInput $chat_input, string $model_id): array {
    $messages = [];
    foreach ($chat_input->getMessages() as $message) {
      $item = ['role' => $message->getRole(), 'text' => $message->getText()];
      if ($message->getFiles()) {
        $item['files'] = array_map(fn ($file) => $file->getFilename() . ' (' . $file->getMimeType() . ')', $message->getFiles());
      }
      if ($message->getTools()) {
        $item['tools'] = $message->getRenderedTools();
      }
      if ($message->getToolsId()) {
        $item['tool_id'] = $message->getToolsId();
      }
      $messages[] = $item;
    }
    return array_filter([
      'model' => $model_id,
      'system_prompt' => $chat_input->getSystemPrompt() ?: NULL,
      'messages' => $messages,
      'tools' => $input['tools'] ?: NULL,
      'structured_output' => !empty($input['structured']) ? $this->schema((string) $input['schema']) : NULL,
      'stream' => !empty($input['stream']) ?: NULL,
      'guardrail_set' => $input['guardrail_set'] ?: NULL,
    ], fn ($value) => $value !== NULL);
  }

  /**
   * Imports a chat from JSON, as a new chat or into the open one.
   */
  protected function importChat(ExplorerRunInterface $chat, array $input, FormStateInterface $form_state): void {
    $data = Json::decode((string) $form_state->getValue('import_json'));
    $messages = is_array($data) ? ($data['messages'] ?? (array_is_list($data) ? $data : NULL)) : NULL;
    if (!is_array($messages)) {
      $this->messenger()->addError($this->t('The JSON has no list of messages. Use a file from Export JSON, or a list of messages with role and text.'));
      return;
    }
    // The JSON can come from anyone: keep only the known keys and types.
    $text_of = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
    $system = $text_of($data['system'] ?? '');
    $imported = [];
    foreach ($messages as $message) {
      if (!is_array($message) || !in_array($message['role'] ?? '', ['user', 'assistant', 'tool', 'system'], TRUE)) {
        continue;
      }
      $text = $text_of($message['text'] ?? $message['content'] ?? '');
      if ($message['role'] === 'system') {
        $system = $system !== '' ? $system : $text;
        continue;
      }
      $meta = is_array($message['meta'] ?? NULL) ? $message['meta'] : [];
      $imported[] = array_filter([
        'role' => $message['role'],
        'text' => $text,
        'tool_calls' => $this->importToolCalls($message['tool_calls'] ?? []),
        'tool_call_id' => $text_of($message['tool_call_id'] ?? ''),
        'tool_name' => $text_of($message['tool_name'] ?? ''),
        'status' => is_string($message['status'] ?? NULL) ? $message['status'] : NULL,
        'meta' => array_filter([
          'provider' => is_scalar($meta['provider'] ?? NULL) ? (string) $meta['provider'] : NULL,
          'model' => is_scalar($meta['model'] ?? NULL) ? (string) $meta['model'] : NULL,
          'usage' => is_array($meta['usage'] ?? NULL) ? array_filter($meta['usage'], 'is_scalar') : NULL,
          'finish' => is_string($meta['finish'] ?? NULL) ? $meta['finish'] : NULL,
          'duration' => is_numeric($meta['duration'] ?? NULL) ? (int) $meta['duration'] : NULL,
        ], fn ($value) => $value !== NULL),
      ], fn ($value, $key) => $key === 'text' || ($value !== NULL && $value !== [] && $value !== ''), ARRAY_FILTER_USE_BOTH);
    }
    if ($form_state->getValue('import_mode') !== 'replace') {
      $chat = $this->newChat();
      $input = $this->defaultInput();
    }
    $input['messages'] = $imported;
    if ($form_state->getValue('import_settings')) {
      $settings = is_array($data['settings'] ?? NULL) ? $data['settings'] : [];
      $input['system'] = $system;
      foreach (self::SETTINGS as $key) {
        $value = $settings[$key] ?? NULL;
        $valid = match ($key) {
          'provider' => is_array($value),
          'tools' => is_array($value),
          'stream', 'structured', 'markdown' => is_bool($value),
          default => is_string($value),
        };
        if ($valid) {
          $input[$key] = $key === 'tools' ? array_values(array_filter($value, 'is_string')) : $value;
        }
      }
    }
    // The settings and the composer show the stored values, not the submitted
    // ones. Only these keys go: the form ID and build ID must stay, or the
    // AJAX request is answered with a whole page.
    $user_input = $form_state->getUserInput();
    $keys = array_merge(self::SETTINGS, [
      'system',
      'message',
      'role',
      'tool_call_id',
      'import_json',
      'import_mode',
      'import_settings',
    ]);
    $form_state->setUserInput(array_diff_key($user_input, array_flip($keys)));
    $form_state->set('aie_chat_editing', NULL);
    $form_state->set('aie_chat_composer', NULL);
    $this->saveChat($chat, $input, $form_state);
    $this->messenger()->addStatus($this->formatPlural(count($imported), 'Imported 1 message.', 'Imported @count messages.'));
  }

  /**
   * Reads tool calls from imported JSON, in either shape.
   */
  protected function importToolCalls(mixed $calls): array {
    $result = [];
    foreach (is_array($calls) ? $calls : [] as $call) {
      if (!is_array($call)) {
        continue;
      }
      $arguments = $call['arguments'] ?? $call['function']['arguments'] ?? [];
      $id = $call['id'] ?? '';
      $name = $call['name'] ?? $call['function']['name'] ?? '';
      $result[] = [
        'id' => is_scalar($id) ? (string) $id : '',
        'name' => is_scalar($name) ? (string) $name : '',
        'arguments' => is_string($arguments) ? (array) Json::decode($arguments) : (array) $arguments,
      ];
    }
    return $result;
  }

  /**
   * Builds the export of a chat, which Import JSON reads back.
   */
  protected function exportData(array $input): array {
    $messages = [];
    foreach ($input['messages'] as $message) {
      $message['files'] = array_map(fn (FileInterface $file) => $file->getFilename(), $this->messageFiles($message));
      unset($message['meta']['raw'], $message['meta']['request']);
      $messages[] = array_filter($message, fn ($value) => $value !== [] && $value !== NULL);
    }
    return [
      'format' => 'ai_api_explorer_chat',
      'version' => 1,
      'title' => $this->chatTitle($input['messages']),
      'system' => $input['system'],
      'messages' => $messages,
      'settings' => array_intersect_key($input, array_flip(self::SETTINGS)),
    ];
  }

  /**
   * Builds the list of chats.
   */
  protected function buildChats(ExplorerRunInterface $current): array {
    $history = $this->runManager()->isEnabled();
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'aie-chat-chats',
        // Without history only the open chat is listed, so the column is
        // narrow and has no search.
        'class' => $history ? ['aie-chat__chats'] : ['aie-chat__chats', 'aie-chat__chats--compact'],
        'role' => 'complementary',
        'aria-labelledby' => 'aie-chat-chats-title',
      ],
    ];
    // Quiet actions: icons in the head instead of boxed buttons.
    $build['head'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__chats-head']],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $this->t('Chats'),
        '#attributes' => ['id' => 'aie-chat-chats-title', 'class' => ['aie-chat__chats-title']],
      ],
      'import' => [
        '#markup' => Markup::create($this->iconButton('upload', $this->t('Import JSON'), [], [
          'data-aie-dialog-open' => 'aie-chat-import',
          'aria-haspopup' => 'dialog',
        ])),
      ],
      'new' => [
        '#type' => 'link',
        '#title' => Markup::create(ExplorerUi::icon('plus', 16) . '<span class="aie-sr">' . $this->t('New chat') . '</span>'),
        '#url' => Url::fromRoute('ai_api_explorer.form.' . $this->getPluginId()),
        '#attributes' => [
          'class' => ['aie-icon-btn', 'aie-chat__new'],
          'title' => (string) $this->t('New chat'),
        ],
      ],
      'close' => [
        '#markup' => Markup::create($this->iconButton('close', $this->t('Close chats'), ['aie-chat__drawer-close'], ['data-aie-chat-panel' => 'none'])),
      ],
    ];
    if ($history) {
      $build['search'] = [
        '#type' => 'html_tag',
        '#tag' => 'label',
        '#value' => Markup::create('<span class="aie-sr">' . $this->t('Search chats') . '</span>' . ExplorerUi::icon('search', 15) . '<input type="search" data-aie-chat-search placeholder="' . $this->t('Search') . '">'),
        '#attributes' => ['class' => ['aie-chat__search']],
      ];
    }
    // A chat goes on, so the last change orders the chats, as their times.
    $chats = $history ? $this->runManager()->getRuns($this->getPluginId(), NULL, 50, 'changed') : [];
    $uuids = array_map(fn (ExplorerRunInterface $run) => $run->uuid(), $chats);
    if (($current->getInput()['messages'] ?? []) && !in_array($current->uuid(), $uuids, TRUE)) {
      array_unshift($chats, $current);
    }
    $build['list'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__list']],
    ];
    $group = NULL;
    foreach ($chats as $delta => $chat) {
      $label = $this->dayGroup($chat);
      if ($label !== $group) {
        $group = $label;
        $build['list']['group_' . $delta] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $label,
          '#attributes' => ['class' => ['aie-chat__group']],
        ];
      }
      $link = $this->chatLink($chat, $chat->uuid() === $current->uuid());
      $build['list']['chat_' . $delta] = $chat->isNew() ? $link : [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-chat__row']],
        'link' => $link,
        'delete' => [
          '#markup' => Markup::create($this->iconButton('trash', $this->t('Delete chat'), ['aie-chat__item-delete'], [
            'data-aie-chat-action' => 'delete-chat:' . $chat->uuid(),
            'data-aie-chat-confirm' => (string) $this->t('Delete this chat? This cannot be undone.'),
          ])),
        ],
      ];
    }
    if (!$chats) {
      $build['list']['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Your chats show up here.'),
        '#attributes' => ['class' => ['aie-chat__empty']],
      ];
    }
    $build['foot'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => Markup::create(ExplorerUi::icon('lock', 14) . '<span>' . ($history
        ? $this->t('Only visible to you')
        : $this->t('History is off: the chat is cleared when you leave this page.')) . '</span>'),
      '#attributes' => ['class' => ['aie-chat__chats-foot']],
    ];
    return $build;
  }

  /**
   * Builds the link to one chat in the list.
   */
  protected function chatLink(ExplorerRunInterface $chat, bool $current): array {
    $input = $chat->getInput() + $this->defaultInput();
    $meta = $this->chatSummary($input);
    $changed = (int) $chat->get('changed')->value;
    $time = $this->dateFormatter && $changed ? $this->dateFormatter->format($changed, 'custom', 'H:i') : '';
    $title = $chat->label() ?: (string) $this->t('New chat');
    $error = $chat->getStatus() === ExplorerRunStatus::Error ? '<span class="aie-chat__err" title="' . $this->t('Failed') . '"></span><span class="aie-sr">' . $this->t('Failed') . '</span>' : '';
    $markup = '<span class="aie-chat__item-title">' . Html::escape($title) . '</span><span class="aie-chat__item-meta">'
      . $error . '<span>' . Html::escape($meta) . '</span>' . ($time !== '' ? '<span aria-hidden="true">·</span><span>' . $time . '</span>' : '') . '</span>';
    $attributes = [
      'class' => ['aie-chat__item'],
      'data-aie-chat-item' => mb_strtolower($title . ' ' . $meta),
    ];
    if ($current) {
      $attributes['class'][] = 'is-current';
      $attributes['aria-current'] = 'page';
    }
    if ($chat->isNew()) {
      return [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => Markup::create($markup),
        '#attributes' => $attributes,
      ];
    }
    return [
      '#type' => 'link',
      '#title' => Markup::create($markup),
      '#url' => Url::fromRoute('ai_api_explorer.form.' . $this->getPluginId(), [], ['query' => ['chat' => $chat->uuid()]]),
      '#attributes' => $attributes,
    ];
  }

  /**
   * Returns a short summary of a chat, such as "2 tool calls".
   */
  protected function chatSummary(array $input): string {
    $messages = $input['messages'];
    $calls = 0;
    $failed = 0;
    $files = 0;
    $schema_sent = FALSE;
    foreach ($messages as $message) {
      $calls += count($message['tool_calls'] ?? []);
      $failed += ($message['role'] === 'tool' && ($message['status'] ?? 'ok') !== 'ok') ? 1 : 0;
      $files += count($message['files'] ?? []);
      // The request of a turn only has a schema when one was sent.
      $schema_sent = $schema_sent || !empty($message['meta']['request']['structured_output']);
    }
    return match (TRUE) {
      $failed > 0 => (string) $this->formatPlural($failed, '1 failed call', '@count failed calls'),
      $calls > 0 => (string) $this->formatPlural($calls, '1 tool call', '@count tool calls'),
      $schema_sent => (string) $this->t('JSON schema'),
      $files > 0 => (string) $this->formatPlural($files, '1 file', '@count files'),
      default => (string) $this->formatPlural(count($messages), '1 message', '@count messages'),
    };
  }

  /**
   * Returns the day group of a chat: Today, Yesterday or a date.
   */
  protected function dayGroup(ExplorerRunInterface $chat): string {
    if (!$this->dateFormatter || !$this->time) {
      return '';
    }
    $now = $this->time->getRequestTime();
    $changed = (int) ($chat->get('changed')->value ?: $now);
    $day = $this->dateFormatter->format($changed, 'custom', 'Y-m-d');
    if ($day === $this->dateFormatter->format($now, 'custom', 'Y-m-d')) {
      return (string) $this->t('Today');
    }
    if ($day === $this->dateFormatter->format($now - 86400, 'custom', 'Y-m-d')) {
      return (string) $this->t('Yesterday');
    }
    return $this->dateFormatter->format($changed, 'custom', 'F j');
  }

  /**
   * Builds the thread: header, messages and composer.
   */
  protected function buildThread(ExplorerRunInterface $chat, array $input, FormStateInterface $form_state): array {
    $messages = $input['messages'];
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-chat__thread'],
        'role' => 'region',
        'aria-labelledby' => 'aie-chat-title',
      ],
    ];
    $last = $this->lastAssistant($messages);
    $chips = '';
    $chip_texts = [
      $last ? $this->modelLabel((string) ($last['meta']['provider'] ?? ''), (string) ($last['meta']['model'] ?? '')) : '',
      (string) $this->formatPlural(count($messages), '1 message', '@count messages'),
    ];
    foreach (array_filter($chip_texts) as $chip) {
      $chips .= '<span class="aie-chip">' . Html::escape($chip) . '</span>';
    }
    $build['head'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__head']],
      'chats' => [
        '#markup' => Markup::create($this->iconButton('history', $this->t('Show chats'), ['aie-chat__show-chats'], [
          'data-aie-chat-panel' => 'chats',
          'aria-controls' => 'aie-chat-chats',
          'aria-expanded' => 'false',
        ])),
      ],
      'titles' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create('<h2 id="aie-chat-title" class="aie-chat__title">' . Html::escape($chat->label() ?: (string) $this->t('New chat')) . '</h2><div class="aie-chat__chips">' . $chips . '</div>'),
        '#attributes' => ['class' => ['aie-chat__titles']],
      ],
      'spacer' => ['#markup' => Markup::create('<span class="aie-grow"></span>')],
      'rerun' => $this->submit('aie_chat_rerun_all', $this->t('Re-run all'), ['button--small', 'aie-chat__rerun-all'], $this->firstPromptIndex($messages) === NULL),
      'export' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => Markup::create(ExplorerUi::icon('download', 18) . '<span class="aie-sr">' . $this->t('Export JSON') . '</span>'),
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-icon-btn'],
          'data-aie-export' => Json::encode($this->exportData($input)),
          'data-aie-export-name' => (preg_replace('/[^a-z0-9]+/', '-', strtolower($chat->label() ?: 'chat')) ?: 'chat') . '.json',
          'title' => (string) $this->t('Export JSON'),
        ],
        '#access' => (bool) $messages,
      ],
      'clear' => $this->submit('aie_chat_clear', $this->t('Clear messages'), ['button--small', 'aie-chat__clear'], !$messages),
      'delete' => [
        '#markup' => Markup::create($this->iconButton('trash', $this->t('Delete chat'), ['aie-chat__delete'], [
          'data-aie-chat-action' => 'delete-chat:' . $chat->uuid(),
          'data-aie-chat-confirm' => (string) $this->t('Delete this chat? This cannot be undone.'),
        ])),
        '#access' => !$chat->isNew(),
      ],
      'settings' => [
        '#markup' => Markup::create($this->iconButton('settings', $this->t('Request settings'), ['aie-chat__show-settings'], [
          'data-aie-chat-panel' => 'settings',
          'aria-controls' => 'aie-chat-settings',
          'aria-expanded' => 'false',
        ])),
      ],
    ];

    $build['messages'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__messages'], 'data-aie-chat-messages' => ''],
      'inner' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-chat__inner']],
      ],
    ];
    // The messages of an AJAX update show in the chat. A full page shows
    // them at its top already, so they would show twice.
    if ($this->getRequest()->query->get('_wrapper_format') === 'drupal_ajax') {
      $build['messages']['inner']['status'] = ['#type' => 'status_messages'];
    }
    if (trim((string) $input['system']) !== '') {
      $build['messages']['inner']['system'] = $this->buildMessage(['role' => 'system', 'text' => $input['system']], NULL, '');
    }
    // Tool results show inside the turn that called the tools.
    [$results, $folded] = $this->foldToolResults($messages);
    $pending = $this->pendingToolResults($messages);
    foreach ($messages as $index => $message) {
      if (!isset($folded[$index])) {
        $build['messages']['inner']['m' . $index] = $this->buildMessage($message, $index, '#' . ($index + 1), $results[$index] ?? [], $pending, $this->canRerun($messages, $index), !empty($input['markdown']));
      }
    }
    if (!$messages && trim((string) $input['system']) === '') {
      $build['messages']['inner']['empty'] = ExplorerUi::emptyState($this->t('Start a conversation'), $this->t('Write a message below. Add assistant or tool messages by hand to shape the history, then send it to the model.'), 'chat');
    }
    if ($pending) {
      // The button is a child of the form, not a notice action, so the form
      // knows it was pressed.
      $build['messages']['inner']['pending'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-chat__pending']],
        'notice' => ExplorerUi::notice(
          $this->t('The model has not seen these tool results yet.'),
          $this->t('Send them to the model to continue, or change the history first.'),
        ),
        'continue' => $this->submit('aie_chat_continue', $this->t('Send results to model'), [
          'button--primary',
          'button--small',
        ]),
      ];
    }
    // One button runs the message actions; the icon buttons say which.
    $build['messages']['chat_action'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Message action'),
      '#default_value' => '',
      '#attributes' => ['data-aie-chat-action-value' => '', 'tabindex' => '-1', 'autocomplete' => 'off'],
      '#wrapper_attributes' => ['class' => ['aie-sr'], 'aria-hidden' => 'true'],
    ];
    $build['messages']['apply'] = $this->submit('aie_chat_action', $this->t('Apply message action'), ['aie-sr'], FALSE, ['data-aie-chat-action-submit' => '']);
    // Live streaming: the browser posts to "Stream answer" itself, shows the
    // text as it comes, and adds the answer with "Add streamed answer".
    $build['messages']['streamed_answer'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Streamed answer'),
      '#default_value' => '',
      '#attributes' => ['data-aie-chat-streamed' => '', 'tabindex' => '-1'],
      '#wrapper_attributes' => ['class' => ['aie-sr'], 'aria-hidden' => 'true'],
    ];
    $hidden = ['tabindex' => '-1'];
    $build['messages']['stream'] = $this->submit('aie_chat_stream', $this->t('Stream answer'), ['aie-sr'], FALSE, [
      'data-aie-chat-stream' => '',
    ] + $hidden);
    $build['messages']['stream_done'] = $this->submit('aie_chat_stream_done', $this->t('Add streamed answer'), ['aie-sr'], FALSE, [
      'data-aie-chat-stream-done' => '',
    ] + $hidden);

    $build['composer'] = $this->buildComposer($form_state);
    return $build;
  }

  /**
   * Builds one message of the thread.
   *
   * @param array $message
   *   The message.
   * @param int|null $index
   *   Its position in the history, or NULL for the system prompt.
   * @param string $number
   *   Its number, such as "#3".
   * @param array $results
   *   The tool results of its tool calls: index and message, by call ID.
   * @param bool $pending
   *   Whether the history ends in tool results the model has not seen.
   * @param bool $rerun
   *   Whether "Run again" can start from this message.
   * @param bool $markdown
   *   Whether an assistant answer is rendered as Markdown.
   *
   * @return array
   *   The render array.
   */
  protected function buildMessage(array $message, ?int $index, string $number, array $results = [], bool $pending = FALSE, bool $rerun = FALSE, bool $markdown = FALSE): array {
    $role = $message['role'];
    $labels = [
      'system' => $this->t('System'),
      'user' => $this->t('User'),
      'assistant' => $this->t('Assistant'),
      'tool' => $this->t('Tool'),
    ];
    // Translated text: its placeholders are escaped already.
    $note = '';
    if ($role === 'system') {
      $note = $this->t('Sent before the history');
    }
    elseif (!empty($message['tool_calls'])) {
      $note = $this->formatPlural(count($message['tool_calls']), 'called 1 tool', 'called @count tools');
    }
    elseif ($role === 'tool' && !empty($message['tool_call_id'])) {
      $note = $this->t('result of @id', ['@id' => $message['tool_call_id']]);
    }
    $actions = '';
    $drag = '';
    if ($index !== NULL) {
      // Dragging needs a pointer; Move up does the same from the keyboard.
      $drag_title = $this->t('Drag to reorder');
      $drag = '<span class="aie-chat__drag" data-aie-chat-drag title="' . $drag_title . '" aria-hidden="true">' . ExplorerUi::icon('drag', 16) . '</span>';
      $actions .= $this->iconButton('chevron-up', $this->t('Move up'), [], ['data-aie-chat-action' => 'up:' . $index]);
      $actions .= $this->iconButton('edit', $this->t('Edit message'), [], ['data-aie-chat-action' => 'edit:' . $index]);
      if ($rerun) {
        $actions .= $this->iconButton('retry', $this->t('Run again from this message'), [], ['data-aie-chat-action' => 'rerun:' . $index]);
      }
      $actions .= $this->iconButton('trash', $this->t('Delete message'), [], ['data-aie-chat-action' => 'delete:' . $index]);
    }
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-msg', 'aie-msg--' . $role],
        'data-aie-msg' => (string) $index,
      ],
      'role' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create($drag . '<span class="aie-chat__dot aie-chat__dot--' . $role . '"></span><span>' . $labels[$role] . '</span><span class="aie-chat__idx">' . $number . '</span><span class="aie-chat__note">' . $note . '</span><span class="aie-chat__msg-actions">' . $actions . '</span>'),
        '#attributes' => ['class' => ['aie-chat__role']],
      ],
    ];

    if (!empty($message['error'])) {
      $retry = $index !== NULL ? '<button type="button" class="aie-btn aie-btn--sm" data-aie-chat-action="retry:' . $index . '">' . ExplorerUi::icon('retry', 14) . '<span>' . $this->t('Retry') . '</span></button>' : '';
      $build['error'] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create(ExplorerUi::icon('warning', 18) . '<div class="aie-grow"><strong>' . $this->t('The request failed.') . '</strong><code>' . Html::escape((string) $message['error']) . '</code></div>' . $retry),
        '#attributes' => ['class' => ['aie-run-error', 'aie-chat__error'], 'role' => 'alert'],
      ];
      return $build;
    }

    switch ($role) {
      case 'system':
        $build['text'] = $this->textBlock((string) $message['text'], 'aie-chat__system');
        break;

      case 'user':
        if ((string) $message['text'] !== '') {
          $build['text'] = $this->textBlock((string) $message['text'], 'aie-chat__bubble');
        }
        foreach ($this->messageFiles($message) as $delta => $file) {
          $build['file_' . $delta] = $this->attachment($file);
        }
        break;

      case 'assistant':
        if ((string) $message['text'] !== '') {
          $json = Json::decode((string) $message['text']);
          if (is_array($json) && str_starts_with(ltrim((string) $message['text']), '{')) {
            $build['json'] = ExplorerUi::code((string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'JSON');
          }
          if (isset($message['schema_errors'])) {
            $build['schema'] = $this->schemaCheck((array) $message['schema_errors']);
          }
          elseif ($markdown) {
            $build['text'] = $this->markdownBlock((string) $message['text'], 'aie-chat__answer');
          }
          else {
            $build['text'] = $this->textBlock((string) $message['text'], 'aie-chat__answer');
          }
        }
        if (!empty($message['schema_missing'])) {
          $build['schema'] = [
            '#type' => 'container',
            '#attributes' => ['class' => ['aie-chat__schema']],
            'notice' => ExplorerUi::notice(
              $this->t('Sent without a schema'),
              $this->t('Structured output was on, but the JSON schema was empty, not valid JSON, or had no schema or properties key.'),
            ),
          ];
        }
        if (!empty($message['tool_calls'])) {
          $build['calls'] = [
            '#type' => 'container',
            '#attributes' => ['class' => ['aie-chat__calls']],
          ];
          foreach ($message['tool_calls'] as $delta => $call) {
            [$result_index, $result] = $results[(string) ($call['id'] ?? '')] ?? [NULL, NULL];
            $build['calls']['call_' . $delta] = $this->toolCallRow($call, $index, $result, $result_index, $pending);
          }
        }
        break;

      case 'tool':
        // A result without its call in the history, such as one added by
        // hand.
        $build['result'] = $this->toolCallRow([
          'id' => (string) ($message['tool_call_id'] ?? ''),
          'name' => (string) ($message['tool_name'] ?? ''),
        ], NULL, $message, $index, $pending);
        break;
    }

    if (!empty($message['meta']['model'])) {
      $build['meta'] = $this->messageMeta($message);
    }
    foreach ($this->messageFiles($message) as $delta => $file) {
      if ($role !== 'user') {
        $build['file_' . $delta] = $this->attachment($file);
      }
    }
    return $build;
  }

  /**
   * Finds the tool results that belong to the turn that called the tools.
   *
   * A result belongs to a turn when it follows it, among the tool messages
   * right after it, and answers one of its calls.
   *
   * @param array $messages
   *   The history.
   *
   * @return array
   *   The results by message index and call ID, each its index and message,
   *   and the indexes of the results that show inside a turn.
   */
  protected function foldToolResults(array $messages): array {
    $results = [];
    $folded = [];
    foreach ($messages as $index => $message) {
      if ($message['role'] !== 'assistant' || empty($message['tool_calls'])) {
        continue;
      }
      $ids = array_map(fn (array $call) => (string) ($call['id'] ?? ''), $message['tool_calls']);
      for ($i = $index + 1; isset($messages[$i]) && $messages[$i]['role'] === 'tool'; $i++) {
        $id = (string) ($messages[$i]['tool_call_id'] ?? '');
        if ($id !== '' && in_array($id, $ids, TRUE) && !isset($results[$index][$id])) {
          $results[$index][$id] = [$i, $messages[$i]];
          $folded[$i] = TRUE;
        }
      }
    }
    return [$results, $folded];
  }

  /**
   * Builds the result of checking a structured answer against its schema.
   *
   * @param string[] $errors
   *   The schema errors, none when the answer matches.
   */
  protected function schemaCheck(array $errors): array {
    if (!$errors) {
      return [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create('<span class="aie-status aie-status--ok">' . ExplorerUi::icon('check', 13) . $this->t('Matches the schema') . '</span>'),
        '#attributes' => ['class' => ['aie-chat__schema']],
      ];
    }
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__schema']],
      'notice' => ExplorerUi::notice($this->t('Does not match the schema'), [
        '#theme' => 'item_list',
        '#items' => array_map('strval', $errors),
      ], 'error'),
    ];
  }

  /**
   * Builds a block of Markdown rendered as HTML.
   */
  protected function markdownBlock(string $text, string $class): array {
    // The answer is whatever the model returned, so the converted HTML is
    // filtered before it reaches the page.
    $html = (string) $this->markdownConverter->convert($text);
    return [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create(Xss::filterAdmin($html)),
      '#attributes' => ['class' => [$class, $class . '--markdown']],
    ];
  }

  /**
   * Builds a block of text that keeps its line breaks.
   */
  protected function textBlock(string $text, string $class): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Html::escape($text),
      '#attributes' => ['class' => [$class]],
    ];
  }

  /**
   * Builds the card of a file attached to a message.
   */
  protected function attachment(FileInterface $file): array {
    $url = $this->runManager()->fileUrl($file);
    $is_image = str_starts_with((string) $file->getMimeType(), 'image/');
    $thumb = $is_image ? '<img src="' . Html::escape($url) . '" alt="">' : ExplorerUi::icon('file', 20);
    $meta = $file->getMimeType() . ' · ' . ByteSizeMarkup::create((int) $file->getSize());
    return [
      '#type' => 'html_tag',
      '#tag' => 'a',
      '#value' => Markup::create('<span class="aie-chat__thumb">' . $thumb . '</span><span><span class="aie-chat__file-name">' . Html::escape($file->getFilename()) . '</span><span class="aie-chat__file-meta">' . Html::escape($meta) . '</span></span>'),
      '#attributes' => ['class' => ['aie-chat__file'], 'href' => $url, 'target' => '_blank'],
    ];
  }

  /**
   * Builds the row of a tool call: name, arguments and result.
   *
   * The row is a compact line in the turn that opens to the arguments and
   * the result. A failed call opens at once and offers to edit its
   * arguments or to send the error to the model.
   *
   * @param array $call
   *   The call: id, name and arguments.
   * @param int|null $call_index
   *   The index of the message that made the call, NULL for a lone result.
   * @param array|null $result
   *   The tool message with the result, if any.
   * @param int|null $result_index
   *   The index of the tool message.
   * @param bool $pending
   *   Whether the history ends in tool results the model has not seen.
   *
   * @return array
   *   The render array.
   */
  protected function toolCallRow(array $call, ?int $call_index, ?array $result, ?int $result_index, bool $pending): array {
    $name = (string) ($call['name'] ?? '');
    $label = '';
    if ($name !== '') {
      try {
        $function = $this->functionCallPluginManager->getFunctionCallFromFunctionName($name);
        $label = (string) ($function->getPluginDefinition()['name'] ?? '');
      }
      catch (\Throwable $exception) {
        $label = (string) $this->t('Tool not available on this site');
      }
    }
    $status = $result ? (string) ($result['status'] ?? 'ok') : 'none';
    $failed = !in_array($status, ['ok', 'none'], TRUE);
    $status_label = match (TRUE) {
      $status === 'none' => $this->t('Not run'),
      $status === 'ok' => isset($result['duration']) ? ExplorerUi::duration($result['duration']) : $this->t('Added by hand'),
      $status === 'invalid' => $this->t('Validation failed'),
      default => $this->t('Failed'),
    };
    $pill = '<span class="aie-status aie-status--' . ($failed ? 'error' : ($status === 'ok' ? 'ok' : 'idle')) . '">'
      . ($status === 'none' ? '' : ExplorerUi::icon($failed ? 'warning' : 'check', 13)) . Html::escape((string) $status_label) . '</span>';

    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $arguments = (array) ($call['arguments'] ?? []);
    $preview = [];
    foreach ($arguments as $key => $value) {
      $preview[] = $key . ': ' . (is_scalar($value) ? json_encode($value, $flags) : (is_array($value) ? '{…}' : 'null'));
    }
    $summary = '<summary class="aie-chat__call-head">'
      . '<span class="aie-chat__call-icon">' . ExplorerUi::icon('tool', 14) . '</span>'
      . '<span class="aie-chat__fn-name">' . Html::escape($name !== '' ? $name : (string) $this->t('Tool result')) . '</span>'
      . '<span class="aie-chat__call-args">' . Html::escape(Unicode::truncate(implode(', ', $preview), 120, FALSE, TRUE)) . '</span>'
      . $pill . '<span class="aie-chat__chev">' . ExplorerUi::icon('chevron-right', 14) . '</span></summary>';

    $body = '<div class="aie-chat__call-facts">';
    if ($label !== '') {
      $body .= '<span class="aie-chat__fn-label">' . Html::escape($label) . '</span>';
    }
    if ((string) ($call['id'] ?? '') !== '') {
      $body .= '<span class="aie-chat__call-id">' . Html::escape((string) $call['id']) . '</span>';
    }
    $body .= '</div>';
    if ($call_index !== NULL) {
      $body .= '<div class="aie-chat__call-label"><span>' . $this->t('Arguments') . '</span>'
        . $this->iconButton('edit', $this->t('Edit arguments'), [], ['data-aie-chat-action' => 'args:' . $call_index]) . '</div>'
        . '<pre class="aie-chat__args">' . Html::escape((string) json_encode((object) $arguments, JSON_PRETTY_PRINT | $flags)) . '</pre>';
    }
    if ($result !== NULL) {
      $result_actions = $result_index !== NULL
        ? $this->iconButton('edit', $this->t('Edit result'), [], ['data-aie-chat-action' => 'edit:' . $result_index])
          . $this->iconButton('trash', $this->t('Delete result'), [], ['data-aie-chat-action' => 'delete:' . $result_index])
        : '';
      $body .= '<div class="aie-chat__call-label"><span>' . $this->t('Result') . '</span>' . $result_actions . '</div>'
        . '<pre class="aie-chat__out">' . Html::escape((string) ($result['text'] ?? '')) . '</pre>';
    }
    if ($failed && $call_index !== NULL) {
      $body .= '<div class="aie-chat__call-fail"><span>' . $this->t('Fix the arguments and run the tool again, or let the model handle the error.') . '</span><span class="aie-chat__call-fail-actions">'
        . '<button type="button" class="aie-btn aie-btn--sm" data-aie-chat-action="args:' . $call_index . '">' . ExplorerUi::icon('edit', 14) . '<span>' . $this->t('Edit arguments') . '</span></button>'
        . ($pending ? '<button type="button" class="aie-btn aie-btn--sm aie-btn--primary" data-aie-chat-action="continue:' . $result_index . '">' . ExplorerUi::icon('send', 14) . '<span>' . $this->t('Send result to model') . '</span></button>' : '')
        . '</span></div>';
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'details',
      '#value' => Markup::create($summary . '<div class="aie-chat__call-body">' . $body . '</div>'),
      '#attributes' => [
        'class' => $failed ? ['aie-chat__call', 'is-error'] : ['aie-chat__call'],
        'data-aie-chat-call' => (string) ($call['id'] ?? ''),
      ] + ($failed ? ['open' => 'open'] : []),
    ];
  }

  /**
   * Builds the line under an answer: model, tokens and finish reason.
   */
  protected function messageMeta(array $message): array {
    $meta = $message['meta'];
    // Escaped markup: plain text is escaped here, translations escape their
    // placeholders.
    $parts = [Html::escape($this->modelLabel((string) ($meta['provider'] ?? ''), (string) ($meta['model'] ?? '')))];
    if (isset($meta['usage']['input'], $meta['usage']['output'])) {
      $parts[] = (string) $this->t('@in in · @out out', [
        '@in' => $meta['usage']['input'],
        '@out' => $meta['usage']['output'],
      ]);
    }
    if (!empty($meta['finish'])) {
      $parts[] = (string) $this->t('finish: @reason', ['@reason' => $meta['finish']]);
    }
    if (isset($meta['duration'])) {
      $parts[] = Html::escape(ExplorerUi::duration($meta['duration']));
    }
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__meta']],
      'text' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => Markup::create(implode(' · ', $parts)),
      ],
      'copy' => ExplorerUi::copyButton($this->t('Copy message'), NULL, (string) $message['text']),
    ];
    // An answer that hit the token limit ends mid-sentence; say why.
    $output_tokens = (int) ($meta['usage']['output'] ?? 0);
    $limit = (int) ($meta['limit'] ?? 0);
    if (in_array(strtolower((string) ($meta['finish'] ?? '')), ['length', 'max_tokens'], TRUE) || ($limit > 0 && $output_tokens >= $limit)) {
      $build['cutoff'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => Markup::create(ExplorerUi::icon('warning', 13) . Html::escape((string) ($limit > 0
          ? $this->t('The answer stopped at the limit of @limit tokens. Raise it under Model › All model settings and run it again.', ['@limit' => $limit])
          : $this->t('The answer stopped at the token limit. Raise it under Model › All model settings and run it again.')))),
        '#attributes' => ['class' => ['aie-chat__cutoff']],
      ];
    }
    $details = $this->metadataRows($meta);
    if ($details) {
      $id = Html::getUniqueId('aie-chat-details');
      $build['details_toggle'] = ExplorerUi::toggleButton($this->t('Details'), $id, 'info');
      $build['details'] = [
        '#type' => 'container',
        '#attributes' => ['id' => $id, 'class' => ['aie-chat__details', 'ai-response-metadata'], 'hidden' => 'hidden'],
        'table' => ExplorerUi::keyValue($details),
      ];
    }
    if (!empty($meta['raw'])) {
      $id = Html::getUniqueId('aie-chat-raw');
      $build['raw_toggle'] = ExplorerUi::toggleButton($this->t('Raw response'), $id, 'code');
      $build['raw'] = [
        '#type' => 'container',
        '#attributes' => ['id' => $id, 'class' => ['aie-chat__raw'], 'hidden' => 'hidden'],
        'code' => ExplorerUi::code($this->prettyJson((string) $meta['raw']), 'JSON'),
      ];
    }
    return $build;
  }

  /**
   * Returns the most tokens an answer may have, when the request set it.
   *
   * @param array $provider_value
   *   The value of the provider element.
   *
   * @return int|null
   *   The limit, or NULL when the provider's own default applies.
   */
  protected function tokenLimit(array $provider_value): ?int {
    if (!empty($provider_value['use_default'])) {
      return NULL;
    }
    $config = (array) ($provider_value['config'] ?? []);
    foreach (['max_tokens', 'max_completion_tokens', 'max_output_tokens'] as $key) {
      if (is_numeric($config[$key] ?? NULL) && (int) $config[$key] > 0) {
        return (int) $config[$key];
      }
    }
    return NULL;
  }

  /**
   * Returns the token usage, rate limits and metadata of an answer.
   *
   * @return array
   *   Values keyed by label.
   */
  protected function metadataRows(array $meta): array {
    $labels = [
      'input' => $this->t('Input tokens'),
      'output' => $this->t('Output tokens'),
      'total' => $this->t('Total tokens'),
      'reasoning' => $this->t('Reasoning tokens'),
      'cached' => $this->t('Cached tokens'),
      'rateLimitMaxRequests' => $this->t('Request limit'),
      'rateLimitMaxTokens' => $this->t('Token limit'),
      'rateLimitRemainingRequests' => $this->t('Requests remaining'),
      'rateLimitRemainingTokens' => $this->t('Tokens remaining'),
      'rateLimitResetRequests' => $this->t('Requests reset in (seconds)'),
      'rateLimitResetTokens' => $this->t('Tokens reset in (seconds)'),
    ];
    $rows = [];
    $values = (array) ($meta['usage'] ?? []) + (array) ($meta['rate_limits'] ?? []);
    foreach ($values as $key => $value) {
      if (is_scalar($value)) {
        $rows[(string) ($labels[$key] ?? $key)] = (string) $value;
      }
    }
    foreach ((array) ($meta['metadata'] ?? []) as $key => $value) {
      if (is_scalar($value) && !isset($rows[(string) $key])) {
        $rows[ucfirst(str_replace('_', ' ', (string) $key))] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
      }
    }
    return $rows;
  }

  /**
   * Builds the composer.
   */
  protected function buildComposer(FormStateInterface $form_state): array {
    $editing = $form_state->get('aie_chat_editing');
    $preset = (array) ($form_state->get('aie_chat_composer') ?? []);
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__composer']],
    ];
    if ($editing !== NULL) {
      $build['editing'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-chat__editing'], 'data-aie-chat-editing' => ''],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $this->t('Editing message #@number', ['@number' => $editing + 1]),
        ],
        'cancel' => $this->submit('aie_chat_cancel_edit', $this->t('Cancel'), ['button--small']),
      ];
    }
    $build['box'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__box']],
    ];
    $build['box']['top'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__composer-top']],
      'role' => [
        '#type' => 'select',
        '#title' => $this->t('Role'),
        '#title_display' => 'invisible',
        '#options' => [
          'user' => $this->t('User'),
          'assistant' => $this->t('Assistant'),
          'tool' => $this->t('Tool'),
        ],
        '#default_value' => $preset['role'] ?? 'user',
        '#attributes' => ['class' => ['aie-chat__role-select'], 'data-aie-chat-role' => ''],
      ],
      'tool_call_id' => [
        '#type' => 'textfield',
        '#title' => $this->t('Tool call ID'),
        '#title_display' => 'invisible',
        '#placeholder' => $this->t('Tool call ID'),
        '#default_value' => $preset['tool_call_id'] ?? '',
        '#size' => 18,
        '#states' => ['visible' => [':input[name="role"]' => ['value' => 'tool']]],
      ],
      'hint' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $this->t('Ctrl + Enter to send'),
        '#attributes' => ['class' => ['aie-chat__kbd']],
      ],
    ];
    $build['box']['message'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Message'),
      '#title_display' => 'invisible',
      '#rows' => 2,
      '#resizable' => 'none',
      '#default_value' => $preset['text'] ?? '',
      '#placeholder' => $this->t('Write a user message…'),
      '#attributes' => ['class' => ['aie-chat__input'], 'data-aie-chat-input' => ''],
    ];
    // An assistant message that calls tools: its calls can change too.
    if (!empty($preset['tool_calls'])) {
      $build['box']['tool_calls'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Tool calls'),
        '#description' => $this->t('JSON: a list of calls with id, name and arguments. Changed calls run again when you save.'),
        '#rows' => min(8, 3 + 3 * count($preset['tool_calls'])),
        '#default_value' => (string) json_encode(array_map(fn (array $call) => [
          'id' => (string) ($call['id'] ?? ''),
          'name' => (string) ($call['name'] ?? ''),
          'arguments' => (object) ($call['arguments'] ?? []),
        ], $preset['tool_calls']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        '#attributes' => ['class' => ['aie-chat__calls-input'], 'spellcheck' => 'false'],
        '#states' => ['visible' => [':input[name="role"]' => ['value' => 'assistant']]],
      ];
    }
    $focus = $editing !== NULL ? (string) $form_state->get('aie_chat_focus') : '';
    $field = $focus === 'tool_calls' && isset($build['box']['tool_calls']) ? 'tool_calls' : 'message';
    if ($editing !== NULL) {
      // The script moves focus here after the form is rebuilt.
      $build['box'][$field]['#attributes']['data-aie-chat-focus'] = '';
    }
    $build['box']['bottom'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__composer-bottom']],
      'attachment' => [
        '#type' => 'managed_file',
        '#title' => $this->t('Attach a file'),
        '#title_display' => 'invisible',
        '#upload_location' => $this->runManager()->getDirectory() . '/uploads',
        '#upload_validators' => ['FileExtension' => ['extensions' => 'png jpg jpeg webp gif pdf']],
        '#default_value' => $preset['files'] ?? [],
        '#attributes' => ['class' => ['aie-chat__attach']],
      ],
      'spacer' => ['#markup' => Markup::create('<span class="aie-grow"></span>')],
      'add' => $this->submit('aie_chat_add', $editing !== NULL ? $this->t('Save message') : $this->t('Add to history'), [
        'button--small',
        'aie-chat__add',
      ]),
      'send' => $this->submit('aie_chat_send', $this->t('Send'), ['button--primary', 'aie-chat__send'], FALSE, ['data-aie-chat-send' => '']),
    ];
    return $build;
  }

  /**
   * Builds the request settings in tabs.
   */
  protected function buildSettings(array $input): array {
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'aie-chat-settings',
        'class' => ['aie-chat__settings'],
        'role' => 'region',
        'aria-labelledby' => 'aie-chat-settings-title',
      ],
    ];
    $tabs = [
      'model' => $this->t('Model'),
      'tools' => $this->t('Tools'),
      'output' => $this->t('Output'),
      'code' => $this->t('Code'),
    ];
    $buttons = '';
    foreach ($tabs as $key => $label) {
      $count = $key === 'tools' && $input['tools'] ? '<span class="aie-count">' . count($input['tools']) . '</span>' : '';
      $selected = $key === 'model';
      $buttons .= '<button type="button" class="aie-subtab" role="tab" id="aie-chat-tab-' . $key . '" aria-controls="aie-chat-panel-' . $key . '" aria-selected="' . ($selected ? 'true' : 'false') . '" tabindex="' . ($selected ? '0' : '-1') . '" data-aie-chat-tab="' . $key . '">' . $label . $count . '</button>';
    }
    $build['head'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create('<h2 id="aie-chat-settings-title" class="aie-chat__settings-title">' . $this->t('Request settings') . '</h2>' . $this->iconButton('close', $this->t('Close settings'), ['aie-chat__drawer-close'], ['data-aie-chat-panel' => 'none'])),
      '#attributes' => ['class' => ['aie-chat__settings-head']],
    ];
    $build['tabs'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create($buttons),
      '#attributes' => [
        'class' => ['aie-subtabs'],
        'role' => 'tablist',
        'aria-labelledby' => 'aie-chat-settings-title',
      ],
    ];

    $build['model'] = $this->panel('model');
    // The panel shows a preview; the prompt is edited in a dialog.
    $system = trim((string) $input['system']);
    $placeholder = $this->t('Describe desired model behavior (tone, tool usage, response style)');
    $build['model']['prompt_title'] = ExplorerUi::sectionTitle($this->t('System instructions'), [
      'edit' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => Markup::create(ExplorerUi::icon('edit', 14) . '<span>' . $this->t('Edit') . '</span>'),
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-btn', 'aie-btn--sm', 'aie-btn--ghost'],
          'data-aie-dialog-open' => 'aie-chat-system',
          'aria-haspopup' => 'dialog',
          'aria-label' => (string) $this->t('Edit system instructions'),
        ],
      ],
    ], ['class' => ['aie-chat__prompt-head']]);
    $build['model']['prompt'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create('<button type="button" class="aie-chat__system-preview' . ($system === '' ? ' is-empty' : '') . '" data-aie-dialog-open="aie-chat-system" aria-haspopup="dialog" data-aie-chat-system-preview data-aie-chat-placeholder="' . Html::escape((string) $placeholder) . '">'
        . '<span class="aie-sr">' . $this->t('Edit system instructions') . '</span> <span data-aie-chat-system-text>' . Html::escape($system !== '' ? Unicode::truncate($system, 280, TRUE, TRUE) : (string) $placeholder) . '</span></button>'),
      '#attributes' => ['class' => ['aie-chat__prompt']],
    ];
    $build['model']['system_dialog'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__system-dialog']],
      // Filtered markup would drop the dialog element.
      '#prefix' => Markup::create('<dialog id="aie-chat-system" class="aie-dialog aie-dialog--wide" aria-labelledby="aie-chat-system-title">'),
      '#suffix' => Markup::create('</dialog>'),
      'head' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create('<h2 id="aie-chat-system-title">' . $this->t('Edit system instructions') . '</h2>' . $this->iconButton('close', $this->t('Cancel'), [], ['data-aie-chat-system-cancel' => ''])),
        '#attributes' => ['class' => ['aie-dialog__head']],
      ],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-dialog__body']],
        'system' => [
          '#type' => 'textarea',
          '#title' => $this->t('System instructions'),
          '#title_display' => 'invisible',
          '#description' => $this->t('Sent before the history in every turn.'),
          '#default_value' => $input['system'],
          '#rows' => 14,
          '#placeholder' => $placeholder,
          // The Markdown editor of the AI module, as for AI prompts.
          '#attributes' => ['data-mdxeditor' => 'aie-chat-system', 'data-aie-chat-system' => ''],
          // The editor writes "\n" line breaks; keep them as written instead
          // of the "\r\n" browsers submit.
          '#normalize_newlines' => TRUE,
          '#value_callback' => [Textarea::class, 'valueCallback'],
        ],
      ],
      'foot' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create('<button type="button" class="aie-btn" data-aie-chat-system-cancel>' . $this->t('Cancel') . '</button>'
          . '<button type="button" class="aie-btn aie-btn--primary" data-aie-chat-system-save>' . $this->t('Save') . '</button>'),
        '#attributes' => ['class' => ['aie-dialog__foot']],
      ],
    ];
    // The model and its key settings stay in the panel; the full
    // configuration opens in a dialog.
    $build['model']['provider'] = $this->providerElement('chat', is_array($input['provider']) ? $input['provider'] : NULL, [
      '#required' => FALSE,
      '#process' => [
        [AiProviderConfiguration::class, 'processElement'],
        [static::class, 'processProvider'],
      ],
    ]);
    $build['model']['config_summary'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create('<label class="aie-chat__reasoning" data-aie-chat-reasoning hidden><span>' . $this->t('Reasoning effort') . '</span><select class="form-select form-element form-element--type-select"></select></label>'
        . '<dl class="aie-chat__config-rows" data-aie-chat-config-rows></dl>'
        . '<button type="button" class="aie-btn aie-btn--sm aie-btn--ghost" data-aie-dialog-open="aie-chat-config" aria-haspopup="dialog">' . ExplorerUi::icon('settings', 14) . '<span>' . $this->t('All model settings') . '</span></button>'),
      '#attributes' => [
        'class' => ['aie-chat__config-summary'],
        'data-aie-chat-config-summary' => '',
        'hidden' => 'hidden',
      ],
    ];
    $guardrails = array_map(fn (AiGuardrailSetInterface $set) => $set->label(), $this->aiGuardrailHelper->getRepository()->getAllGuardrailSets());
    $build['model']['guardrail_set'] = [
      '#type' => 'select',
      '#title' => $this->t('Guardrail set'),
      '#options' => ['' => $this->t('- None -')] + $guardrails,
      '#default_value' => $input['guardrail_set'],
      '#access' => (bool) $guardrails,
    ];

    $build['tools'] = $this->panel('tools');
    $build['tools']['tools'] = $this->toolPicker($input['tools']);
    $build['tools']['tool_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('When the model calls a tool'),
      '#options' => [
        'show' => $this->t('Only show the call'),
        'run' => $this->t('Run it and show the result'),
        'continue' => $this->t('Run it and continue'),
      ],
      'show' => ['#description' => $this->t('See the arguments without running anything.')],
      'run' => ['#description' => $this->t('The result is added to the history as a tool message. You decide when to continue.')],
      'continue' => ['#description' => $this->t('Results go straight back to the model until it answers. Stops after @max rounds.', ['@max' => self::MAX_ROUNDS])],
      '#default_value' => $input['tool_mode'],
    ];

    $build['output'] = $this->panel('output');
    $build['output']['stream'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Stream the response'),
      '#description' => $this->t('The answer shows in the thread while the provider streams it.'),
      '#default_value' => $input['stream'],
    ];
    $build['output']['markdown'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Render Markdown'),
      '#description' => $this->t('Show the answer as formatted HTML. Copy, export and the history sent to the model keep the raw text.'),
      '#default_value' => $input['markdown'],
    ];
    $build['output']['structured'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Structured output'),
      '#description' => $this->t('Ask for JSON that matches a schema. Only for models that support it.'),
      '#default_value' => $input['structured'],
    ];
    // The schema element does not print attributes of its own, so a
    // container around it carries the state that shows and hides it.
    $build['output']['schema_wrapper'] = [
      '#type' => 'container',
      '#states' => ['visible' => [':input[name="structured"]' => ['checked' => TRUE]]],
    ];
    $build['output']['schema_wrapper']['schema'] = [
      '#type' => 'ai_json_schema',
      '#title' => $this->t('JSON schema'),
      '#description' => $this->t('Paste a full schema with name, strict and schema keys, or only the properties.'),
      '#default_value' => $input['schema'],
      '#ai_generate' => TRUE,
      // "Create with AI" can start from the last answer.
      '#ai_generate_answer' => (string) ($this->lastAssistant($input['messages'])['text'] ?? ''),
      '#element_validate' => [[self::class, 'validateSchema']],
    ];

    $build['code'] = $this->panel('code');
    $last = $this->lastAssistant($input['messages']);
    $request = $last['meta']['request'] ?? NULL;
    $views = [
      'php' => $this->t('PHP'),
      'normalized' => $this->t('Normalized'),
      'raw' => $this->t('Raw'),
      'request' => $this->t('Request'),
    ];
    $build['code']['views'] = ExplorerUi::viewSwitch('chat-code', $this->t('Code view'), $views, [
      'scope' => '.aie-chat__settings',
      'class' => ['aie-chat__code-views'],
    ]);
    $empty = ExplorerUi::emptyState($this->t('No answer yet'), $this->t('Send the chat to see what the model answered.'), 'code');
    $pretty = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $code_views = [
      'php' => ExplorerUi::code($this->buildChatCode($input), 'PHP', 'aie-chat-php', $this->t('Sends the whole chat as it is, with the answers included. Works with any chat provider. Change the provider ID and model to switch.')),
      'normalized' => $last
        ? ExplorerUi::code((string) json_encode($this->normalizedAnswer($last), $pretty), 'JSON', NULL, $this->t('The last answer as the AI module returns it, the same for every provider.'))
        : $empty,
      'raw' => match (TRUE) {
        !empty($last['meta']['raw']) => ExplorerUi::code($this->prettyJson((string) $last['meta']['raw']), 'JSON', NULL, $this->t('The last answer as the provider sent it.')),
        (bool) $last => ExplorerUi::emptyState($this->t('No raw response'), $this->t('The provider returned no raw response.'), 'code'),
        default => $empty,
      },
      'request' => $request
        ? ExplorerUi::code((string) json_encode($request, $pretty), 'JSON', NULL, $this->t('The normalized request of the last turn.'))
        : ExplorerUi::emptyState($this->t('No request yet'), $this->t('Send the chat to see what the explorer sent.'), 'code'),
    ];
    foreach ($code_views as $key => $view) {
      $build['code'][$key] = [
        '#type' => 'container',
        '#attributes' => ['data-aie-chat-code-panel' => $key] + ExplorerUi::viewPane('chat-code', $key) + ($key === 'php' ? [] : ['hidden' => 'hidden']),
        'code' => $view,
      ];
    }
    return $build;
  }

  /**
   * Puts the model configuration of the provider element in a dialog.
   *
   * The fields stay in the form, so they are sent with every request. The
   * provider element replaces them when the model changes, inside the
   * dialog.
   *
   * @param array $element
   *   The provider element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The provider element.
   */
  public static function processProvider(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    if (!isset($element['config'])) {
      return $element;
    }
    if (isset($element['provider_model']['#ajax'])) {
      $element['provider_model']['#ajax']['callback'] = [static::class, 'ajaxModelChanged'];
    }
    $close = new TranslatableMarkup('Close');
    $element['config']['#prefix'] = Markup::create('<dialog id="aie-chat-config" class="aie-dialog aie-chat__config-dialog" aria-labelledby="aie-chat-config-title">'
      . '<div class="aie-dialog__head"><h2 id="aie-chat-config-title">' . new TranslatableMarkup('Model settings') . '</h2>'
      . '<button type="button" class="aie-icon-btn" data-aie-dialog-close aria-label="' . $close . '" title="' . $close . '">' . ExplorerUi::icon('close', 16) . '</button></div>'
      . '<div class="aie-dialog__body">');
    $element['config']['#suffix'] = Markup::create('</div><div class="aie-dialog__foot"><button type="button" class="aie-btn aie-btn--primary" data-aie-dialog-close>' . new TranslatableMarkup('Done') . '</button></div></dialog>');
    return $element;
  }

  /**
   * Replaces the model settings in the dialog when the model changes.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   The command that replaces the settings, without a second dialog.
   */
  public static function ajaxModelChanged(array &$form, FormStateInterface $form_state): AjaxResponse {
    $config = AiProviderConfiguration::ajaxCallback($form, $form_state);
    unset($config['#prefix'], $config['#suffix']);
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#' . $config['#id'], $config));
    return $response;
  }

  /**
   * Returns an answer as the normalized chat message of the AI module.
   */
  protected function normalizedAnswer(array $message): array {
    return array_filter([
      'role' => 'assistant',
      'text' => (string) ($message['text'] ?? ''),
      'tools' => array_map([$this, 'renderedToolCall'], $message['tool_calls'] ?? []) ?: NULL,
      'token_usage' => ($message['meta']['usage'] ?? []) ?: NULL,
      'metadata' => ($message['meta']['metadata'] ?? []) ?: NULL,
    ], fn ($value) => $value !== NULL);
  }

  /**
   * Builds a settings tab panel.
   */
  protected function panel(string $key): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'aie-chat-panel-' . $key,
        'class' => ['aie-chat__panel'],
        'role' => 'tabpanel',
        'aria-labelledby' => 'aie-chat-tab-' . $key,
        'tabindex' => '0',
        'data-aie-chat-panel-id' => $key,
      ],
    ];
  }

  /**
   * Builds the tool picker: the tools sent to the model and every tool.
   *
   * Tools sit in their groups as checkboxes, so the form works without
   * JavaScript; the script adds search, the chips of the picked tools and
   * "Show more" in long groups.
   *
   * @param string[] $picked
   *   The plugin IDs of the picked tools.
   *
   * @return array
   *   The render array.
   */
  protected function toolPicker(array $picked): array {
    $tools = $this->functionCallPluginManager->getDefinitions();
    uasort($tools, fn (array $a, array $b) => strnatcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
    $definitions = $this->functionGroupPluginManager->getDefinitions();
    $groups = [];
    foreach ($tools as $id => $tool) {
      $group = (string) ($tool['group'] ?? '');
      $groups[isset($definitions[$group]) ? $group : 'other'][$id] = $tool;
    }
    uksort($groups, function (string $a, string $b) use ($definitions): int {
      $weight = ($definitions[$a]['weight'] ?? 1000) <=> ($definitions[$b]['weight'] ?? 1000);
      return $weight ?: strnatcasecmp((string) ($definitions[$a]['group_name'] ?? $a), (string) ($definitions[$b]['group_name'] ?? $b));
    });

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__tools'], 'data-aie-chat-tools' => ''],
      'search' => [
        '#type' => 'html_tag',
        '#tag' => 'input',
        '#attributes' => [
          'type' => 'search',
          'class' => ['aie-chat__tools-search'],
          'placeholder' => (string) $this->formatPlural(count($tools), 'Search 1 tool', 'Search @count tools'),
          'aria-label' => (string) $this->t('Search tools'),
          'data-aie-chat-tools-search' => '',
          'hidden' => 'hidden',
        ],
      ],
      'picked' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create('<div class="aie-chat__block-title"><span>' . Html::escape((string) $this->t('Sent to the model')) . '</span>'
          . '<button type="button" class="aie-chat__link" data-aie-chat-tools-clear>' . Html::escape((string) $this->t('Clear')) . '</button></div>'
          . '<div class="aie-chat__tchips" data-aie-chat-tools-picked aria-live="polite"></div>'),
        '#attributes' => [
          'class' => ['aie-chat__tools-picked'],
          'data-aie-chat-tools-none' => (string) $this->t('No tools. The model answers without them.'),
          'hidden' => 'hidden',
        ],
      ],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => $this->t('Available tools'),
        '#attributes' => ['class' => ['aie-chat__block-title']],
      ],
    ];
    if (!$tools) {
      $build['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('No tools are available on this site.'),
        '#attributes' => ['class' => ['aie-chat__hint']],
      ];
      return $build;
    }
    $index = 0;
    $open_first = !array_intersect($picked, array_keys($tools));
    foreach ($groups as $group => $group_tools) {
      $name = (string) ($definitions[$group]['group_name'] ?? $this->t('Other'));
      $open = $open_first || array_intersect($picked, array_keys($group_tools));
      $open_first = FALSE;
      $build['group_' . $group] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-chat__tool-rows']],
        '#prefix' => Markup::create('<details class="aie-chat__tool-group" data-aie-chat-tool-group' . ($open ? ' open' : '') . '><summary>'
          . ExplorerUi::icon('chevron-right', 14) . '<span class="aie-chat__tool-group-name">' . Html::escape($name) . '</span>'
          . '<span class="aie-count">' . count($group_tools) . '</span></summary>'),
        '#suffix' => Markup::create('</details>'),
      ];
      foreach ($group_tools as $id => $tool) {
        $label = (string) ($tool['name'] ?? $id);
        $function = (string) ($tool['function_name'] ?? $id);
        $key = 't' . $index++;
        $build['group_' . $group][$key] = [
          '#type' => 'checkbox',
          '#title' => Markup::create('<span class="aie-chat__tool-name">' . Html::escape($label) . '</span><span class="aie-chat__tool-id">' . Html::escape((string) $id) . '</span>'),
          '#return_value' => (string) $id,
          '#default_value' => in_array($id, $picked, TRUE) ? (string) $id : 0,
          '#parents' => ['tools', $key],
          '#wrapper_attributes' => [
            'class' => ['aie-chat__tool-row'],
            'data-aie-chat-tool-row' => mb_strtolower($label . ' ' . $id . ' ' . $function . ' ' . $name),
            'data-aie-chat-tool-fn' => $function,
          ],
        ];
      }
    }
    return $build;
  }

  /**
   * Builds the import dialog.
   */
  protected function buildImport(): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-chat__import']],
      // Filtered markup would drop the dialog element.
      '#prefix' => Markup::create('<dialog id="aie-chat-import" class="aie-dialog" aria-labelledby="aie-chat-import-title">'),
      '#suffix' => Markup::create('</dialog>'),
      'head' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create('<h2 id="aie-chat-import-title">' . $this->t('Import chat') . '</h2>' . $this->iconButton('close', $this->t('Close'), [], ['data-aie-dialog-close' => ''])),
        '#attributes' => ['class' => ['aie-dialog__head']],
      ],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-dialog__body']],
        'intro' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Open a chat from a file made with Export JSON, or paste JSON in the same format.'),
        ],
        'file' => [
          '#type' => 'html_tag',
          '#tag' => 'label',
          '#value' => Markup::create('<span>' . $this->t('Choose a JSON file') . '</span> <input type="file" accept=".json,application/json" data-aie-chat-import-file>'),
          '#attributes' => ['class' => ['aie-chat__import-file']],
        ],
        'import_json' => [
          '#type' => 'textarea',
          '#title' => $this->t('JSON'),
          '#rows' => 8,
          '#attributes' => [
            'data-aie-chat-import-json' => '',
            'spellcheck' => 'false',
            'class' => ['aie-chat__import-json'],
          ],
        ],
        'preview' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => '',
          '#attributes' => [
            'class' => ['aie-chat__import-preview'],
            'data-aie-chat-import-preview' => '',
            'aria-live' => 'polite',
          ],
        ],
        'import_mode' => [
          '#type' => 'radios',
          '#title' => $this->t('Open it'),
          '#options' => [
            'new' => $this->t('As a new chat'),
            'replace' => $this->t('Replace the messages in this chat'),
          ],
          '#default_value' => 'new',
        ],
        'import_settings' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Also import request settings'),
          '#description' => $this->t('Model, system prompt, tools and output settings saved in the file.'),
          '#default_value' => TRUE,
        ],
      ],
      'foot' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-dialog__foot']],
        'submit' => $this->submit('aie_chat_import', $this->t('Import'), ['button--primary']),
      ],
    ];
  }

  /**
   * Builds the PHP that sends the chat as it is now.
   */
  protected function buildChatCode(array $input): string {
    $last = $this->lastAssistant($input['messages']);
    $provider_id = (string) ($last['meta']['provider'] ?? ($input['provider']['provider'] ?? '')) ?: 'openai';
    $model_id = (string) ($last['meta']['model'] ?? ($input['provider']['model'] ?? '')) ?: 'gpt-4o';
    $code = (new CodeExample())->use(ChatInput::class, ChatMessage::class);
    // The settings that were sent: none with the site default, and no
    // empty optional ones.
    $configuration = empty($input['provider']['use_default']) ? static::filledConfiguration((array) ($input['provider']['config'] ?? [])) : [];
    $code->provider($provider_id, $configuration);
    $file_count = 0;
    $lines = [];
    foreach ($input['messages'] as $message) {
      if (!empty($message['error'])) {
        continue;
      }
      $files = $this->messageFiles($message);
      if ($files) {
        $variables = [];
        foreach ($files as $file) {
          $file_count++;
          $class = str_starts_with((string) $file->getMimeType(), 'image/') ? ImageFile::class : DocumentFile::class;
          $code->file($class, $file->getFilename(), (string) $file->getMimeType(), 'file_' . $file_count);
          $variables[] = '$file_' . $file_count;
        }
        $line = '  new ChatMessage(@0, @1, [' . implode(', ', $variables) . ']),';
        $lines[] = [$line, [$message['role'], (string) $message['text']]];
      }
      elseif (!empty($message['tool_calls']) || $message['role'] === 'tool') {
        $data = ['role' => $message['role'], 'text' => (string) $message['text']];
        if (!empty($message['tool_calls'])) {
          $data['tools'] = array_map([$this, 'renderedToolCall'], $message['tool_calls']);
        }
        if ($message['role'] === 'tool') {
          $data['tool_id'] = (string) ($message['tool_call_id'] ?? '');
        }
        $lines[] = ['  ChatMessage::fromArray(@0),', [$data]];
      }
      else {
        $lines[] = ['  new ChatMessage(@0, @1),', [$message['role'], (string) $message['text']]];
      }
    }
    if (!$lines) {
      $lines[] = ['  new ChatMessage(@0, @1),', ['user', 'Hello']];
    }
    $code->line('$input = new ChatInput([');
    foreach ($lines as [$template, $arguments]) {
      $code->line($template, ...$arguments);
    }
    $code->line(']);');
    if (trim((string) $input['system']) !== '') {
      $code->line('$input->setSystemPrompt(@0);', (string) $input['system']);
    }
    if ($input['tools']) {
      $code->use(ToolsInput::class)
        ->line('$functions = [];')
        ->line('foreach (@0 as $tool_id) {', array_values($input['tools']))
        ->line("  \$functions[] = \\Drupal::service('plugin.manager.ai.function_calls')->createInstance(\$tool_id)->normalize();")
        ->line('}')
        ->line('$input->setChatTools(new ToolsInput($functions));');
    }
    if (!empty($input['structured']) && ($schema = $this->schema((string) $input['schema']))) {
      $code->use(StructuredOutputSchema::class)
        ->line('$input->setChatStructuredJsonSchema(new StructuredOutputSchema(@0, @1, @2, @3));', $schema['name'], $schema['description'] !== '' ? $schema['description'] : NULL, $schema['strict'], $schema['schema']);
    }
    if (!empty($input['guardrail_set'])) {
      $code->line("\$input = \\Drupal::service('ai.guardrail_helper')->applyGuardrailSetToChatInput(@0, \$input);", (string) $input['guardrail_set']);
    }
    if (!empty($input['stream'])) {
      $code->line('$input->setStreamedOutput(TRUE);');
    }
    $code->blank()->line('$output = $provider->chat($input, @0, @1);', $model_id, ['my_module']);
    if (!empty($input['stream'])) {
      $code->comment('A streamed answer is read chunk by chunk.')
        ->line('$stream = $output->getNormalized();')
        ->line("\$text = '';")
        ->line('foreach ($stream as $chunk) {')
        ->line('  $text .= $chunk->getText();')
        ->line('}')
        ->comment('The token usage is known once the stream has ended.')
        ->line('$usage = $stream->reconstructChatOutput()->getTokenUsage()->toArray();');
    }
    else {
      $code->line('$message = $output->getNormalized();')
        ->line('$text = $message->getText();');
      if ($input['tools']) {
        $code->use(ExecutableFunctionCallInterface::class)
          ->blank()
          ->comment('Run the tools the model asked for.')
          ->line('foreach ($message->getTools() ?? [] as $tool_call) {')
          ->line("  \$function = \\Drupal::service('plugin.manager.ai.function_calls')->convertToolResponseToObject(\$tool_call);")
          ->line('  if ($function instanceof ExecutableFunctionCallInterface) {')
          ->line('    $function->execute();')
          ->line('    $result = $function->getReadableOutput();')
          ->line('  }')
          ->line('}');
      }
      $code->line('$usage = $output->getTokenUsage()->toArray();');
    }
    return $code->render();
  }

  /**
   * Builds a submit button of the chat.
   *
   * @param string $name
   *   The button name, which tells submitForm() what to do.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The label.
   * @param array $classes
   *   Extra classes.
   * @param bool $disabled
   *   Whether the button is disabled.
   * @param array $attributes
   *   Extra attributes.
   *
   * @return array
   *   The button.
   */
  protected function submit(string $name, string|TranslatableMarkup $label, array $classes = [], bool $disabled = FALSE, array $attributes = []): array {
    $hidden = in_array('aie-sr', $classes, TRUE);
    return [
      '#type' => 'submit',
      // The throbber shows over the pressed button, not next to it, so the
      // other controls keep their place.
      '#prefix' => $hidden ? '' : '<span class="aie-chat__busy">',
      '#suffix' => $hidden ? '' : '</span>',
      '#value' => $label,
      '#name' => $name,
      '#disabled' => $disabled,
      '#submit' => ['::submitForm'],
      '#ajax' => [
        'callback' => $this->getAjaxResponseId(),
        'wrapper' => self::WRAPPER,
        'progress' => ['type' => 'throbber', 'message' => NULL],
        // Drupal focuses the new copy of the pressed button after the
        // response. The hidden buttons that scripts press must not take focus:
        // the browser would scroll to them.
        'disable-refocus' => $hidden,
      ],
      '#attributes' => ['class' => $classes] + $attributes,
    ];
  }

  /**
   * Returns the markup of an icon button that only JavaScript uses.
   */
  protected function iconButton(string $icon, string|TranslatableMarkup $label, array $classes = [], array $attributes = []): string {
    $svg = (string) ExplorerUi::icon($icon, $icon === 'chevron-up' ? 15 : 16);
    $extra = '';
    foreach ($attributes as $name => $value) {
      $extra .= ' ' . $name . '="' . Html::escape((string) $value) . '"';
    }
    return '<button type="button" class="' . Html::escape(implode(' ', array_merge(['aie-icon-btn'], $classes))) . '" aria-label="' . Html::escape((string) $label) . '" title="' . Html::escape((string) $label) . '"' . $extra . '>' . $svg . '</button>';
  }

  /**
   * Returns the title of a chat: its first user message, shortened.
   */
  protected function chatTitle(array $messages): string {
    foreach ($messages as $message) {
      if ($message['role'] === 'user' && trim((string) $message['text']) !== '') {
        return Unicode::truncate(trim((string) preg_replace('/\s+/', ' ', (string) $message['text'])), 80, TRUE, TRUE);
      }
    }
    return '';
  }

  /**
   * Returns the last answer of the model, if any.
   */
  protected function lastAssistant(array $messages): ?array {
    foreach (array_reverse($messages) as $message) {
      if ($message['role'] === 'assistant' && !empty($message['meta']['model'])) {
        return $message;
      }
    }
    return NULL;
  }

  /**
   * Returns the error of the last message when it failed, or NULL.
   */
  protected function lastFailure(array $messages): ?string {
    $last = end($messages);
    return $last && !empty($last['error']) ? (string) $last['error'] : NULL;
  }

  /**
   * Returns the role of the last message.
   */
  protected function lastRole(array $messages): string {
    $last = end($messages);
    return $last ? (string) $last['role'] : '';
  }

  /**
   * Returns the index of the first user message.
   */
  protected function firstPromptIndex(array $messages): ?int {
    foreach ($messages as $index => $message) {
      if ($message['role'] === 'user') {
        return $index;
      }
    }
    return NULL;
  }

  /**
   * Whether the history ends in tool results the model has not seen.
   */
  protected function pendingToolResults(array $messages): bool {
    return $messages && $this->lastRole($messages) === 'tool';
  }

  /**
   * Pretty prints JSON text, or returns it as it is.
   */
  protected function prettyJson(string $json): string {
    $data = Json::decode($json);
    return $data === NULL ? $json : (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

}
