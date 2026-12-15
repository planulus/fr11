<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_chat\Service\ChatService;
use Drupal\flowdrop_memory\Service\MemoryBackendPluginManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings form for FlowDrop Chat module configuration.
 *
 * @internal
 */
final class ChatSettingsForm extends ConfigFormBase {

  /**
   * The AI model service.
   *
   * @var \Drupal\flowdrop_ai_provider\Service\AiModelService
   */
  protected AiModelService $aiModelService;

  /**
   * The memory backend plugin manager.
   *
   * @var \Drupal\flowdrop_memory\Service\MemoryBackendPluginManager
   */
  protected MemoryBackendPluginManager $backendPluginManager;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->aiModelService = $container->get('flowdrop_ai_provider.model_service');
    $instance->backendPluginManager = $container->get('flowdrop_memory.backend_plugin_manager');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   The editable config names.
   */
  protected function getEditableConfigNames(): array {
    return ['flowdrop_chat.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_chat_settings_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array<string, mixed>
   *   The form structure.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('flowdrop_chat.settings');

    $form['llm_provider'] = [
      '#type' => 'select',
      '#title' => $this->t('LLM Provider'),
      '#description' => $this->t('The AI provider and model to use for chat completions. Leave empty to use the system default.'),
      '#options' => $this->buildModelOptions(),
      '#default_value' => $config->get('llm_provider') ?? '',
      '#empty_option' => $this->t('- System default -'),
    ];

    $form['system_prompt_template'] = [
      '#type' => 'textarea',
      '#title' => $this->t('System Prompt Template'),
      '#description' => $this->t('Template for the system prompt. Available placeholders: <code>{{AVAILABLE_NODE_TYPES}}</code>, <code>{{WORKFLOW_STATE}}</code>, <code>{{CHAT_HISTORY}}</code>, <code>{{USER_MESSAGE}}</code>. Leave empty to use the built-in DSL system prompt.'),
      '#default_value' => $config->get('system_prompt_template') ?? '',
      '#rows' => 10,
    ];

    $form['max_history_length'] = [
      '#type' => 'number',
      '#title' => $this->t('Max History Length'),
      '#description' => $this->t('Maximum number of messages to retain in chat history.'),
      '#default_value' => $config->get('max_history_length') ?? 50,
      '#min' => 1,
      '#max' => 500,
      '#required' => TRUE,
    ];

    $form['node_type_index_threshold'] = [
      '#type' => 'number',
      '#title' => $this->t('Node type index threshold'),
      '#description' => $this->t('Above this many node types the system prompt lists only a compact index (id, name, category, summary) and tells the assistant to run <code>describe &lt;type&gt;</code> for ports and config. Below it every type ships with its full ports and config schema. Set to 0 to always use the index.'),
      '#default_value' => $config->get('node_type_index_threshold') ?? 30,
      '#min' => 0,
      '#max' => 10000,
      '#required' => TRUE,
    ];

    $form['memory_backend'] = [
      '#type' => 'select',
      '#title' => $this->t('Memory Backend'),
      '#description' => $this->t('The memory backend to use for persisting chat history.'),
      '#options' => $this->buildBackendOptions(),
      '#default_value' => $config->get('memory_backend') ?? 'entity',
      '#required' => TRUE,
    ];

    $form['assistant'] = [
      '#type' => 'details',
      '#title' => $this->t('Assistant mode'),
      '#open' => TRUE,
    ];

    $form['assistant']['chat_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Chat mode'),
      '#description' => $this->t('<em>Tools</em>: the assistant calls the editor tools (describe_type, batch, save, run, …) in a loop inside one message; the editor asks the user before applying a change. <em>Text (legacy)</em>: one reply holding a command block the user applies by hand — deprecated, removed one minor after tools mode ships.'),
      '#options' => [
        ChatService::CHAT_MODE_TOOLS => $this->t('Tools'),
        ChatService::CHAT_MODE_DSL => $this->t('Text (legacy)'),
      ],
      '#default_value' => ChatService::normalizeChatMode($config->get('chat_mode')),
      '#required' => TRUE,
    ];

    $form['assistant']['max_tool_rounds'] = [
      '#type' => 'number',
      '#title' => $this->t('Max tool rounds'),
      '#description' => $this->t('Reasoning rounds (tool call → result → reason again) allowed per user message. On the bound the assistant answers in text and asks how to continue.'),
      '#default_value' => $config->get('max_tool_rounds') ?? ChatService::DEFAULT_MAX_TOOL_ROUNDS,
      '#min' => 1,
      '#max' => 64,
      '#required' => TRUE,
      '#states' => [
        'visible' => [
          ':input[name="chat_mode"]' => ['value' => ChatService::CHAT_MODE_TOOLS],
        ],
      ],
    ];

    $form['assistant']['run_tools'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Run tools'),
      '#description' => $this->t("Let the assistant read test runs of the workflow (<code>get_run</code>, <code>get_node_run</code>): a run's inputs, outputs, failing node and error. <strong>That run data is sent to the model provider.</strong> Only a run the user attaches to a message is named to the model, and the tools check that user's own access to the run. Untick to keep run data away from the provider."),
      '#default_value' => $config->get('run_tools') !== FALSE,
      '#states' => [
        'visible' => [
          ':input[name="chat_mode"]' => ['value' => ChatService::CHAT_MODE_TOOLS],
        ],
      ],
    ];

    $form['assistant']['agent_prompt_template'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Agent prompt template'),
      '#description' => $this->t('System prompt of a tools-mode turn. Placeholder: <code>{{WORKFLOW_SUMMARY}}</code>. Leave empty to use the built-in prompt, which teaches the call order and the rules the tool schemas cannot carry.'),
      '#default_value' => $config->get('agent_prompt_template') ?? '',
      '#rows' => 8,
      '#states' => [
        'visible' => [
          ':input[name="chat_mode"]' => ['value' => ChatService::CHAT_MODE_TOOLS],
        ],
      ],
    ];

    $form['processing'] = [
      '#type' => 'details',
      '#title' => $this->t('Processing Mode (text mode)'),
      '#open' => FALSE,
      '#description' => $this->t('Applies to the legacy text mode only.'),
    ];

    $form['processing']['processing_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Processing Mode'),
      '#description' => $this->t('FlowDrop Builtin uses the built-in PHP pipeline. FlowDrop Workflow delegates message processing to a FlowDrop workflow for customisation.'),
      '#options' => [
        ChatService::MODE_BUILTIN => $this->t('FlowDrop Builtin'),
        ChatService::MODE_WORKFLOW => $this->t('FlowDrop Workflow'),
      ],
      '#default_value' => ChatService::normalizeProcessingMode($config->get('processing_mode')),
      '#required' => TRUE,
    ];

    $form['processing']['processing_workflow'] = [
      '#type' => 'select',
      '#title' => $this->t('Processing Workflow'),
      '#description' => $this->t('The workflow to execute for chat message processing. The workflow must accept <code>message</code>, <code>workflow_state</code>, and <code>history</code> as inputs, and return a <code>content</code> output.'),
      '#options' => $this->buildWorkflowOptions(),
      '#default_value' => $config->get('processing_workflow') ?? '',
      '#empty_option' => $this->t('- Select a workflow -'),
      '#states' => [
        'visible' => [
          ':input[name="processing_mode"]' => ['value' => ChatService::MODE_WORKFLOW],
        ],
        'required' => [
          ':input[name="processing_mode"]' => ['value' => ChatService::MODE_WORKFLOW],
        ],
      ],
    ];

    /** @var array<string, mixed> $complete_form */
    $complete_form = parent::buildForm($form, $form_state);
    return $complete_form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @param-out array<mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $max_history = $form_state->getValue('max_history_length');
    if (!is_numeric($max_history) || (int) $max_history < 1) {
      $form_state->setErrorByName('max_history_length', $this->t('Max history length must be a positive integer.'));
    }

    $threshold = $form_state->getValue('node_type_index_threshold');
    if (!is_numeric($threshold) || (int) $threshold < 0) {
      $form_state->setErrorByName('node_type_index_threshold', $this->t('Node type index threshold must be zero or a positive integer.'));
    }

    $mode = ChatService::normalizeProcessingMode($form_state->getValue('processing_mode'));
    if ($mode === ChatService::MODE_WORKFLOW && empty($form_state->getValue('processing_workflow'))) {
      $form_state->setErrorByName('processing_workflow', $this->t('A processing workflow must be selected when using Workflow mode.'));
    }

    $this->validateTemplatePlaceholders(
      $form_state,
      'system_prompt_template',
      ['{{AVAILABLE_NODE_TYPES}}', '{{WORKFLOW_STATE}}', '{{CHAT_HISTORY}}', '{{USER_MESSAGE}}']
    );
    $this->validateTemplatePlaceholders(
      $form_state,
      'agent_prompt_template',
      ['{{WORKFLOW_SUMMARY}}']
    );
  }

  /**
   * Validates that a prompt template only uses known placeholders.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   * @param string $element_name
   *   The form element name holding the template.
   * @param array<int, string> $allowed
   *   The placeholders allowed in the template.
   */
  private function validateTemplatePlaceholders(FormStateInterface $form_state, string $element_name, array $allowed): void {
    $template = $form_state->getValue($element_name);
    $template = is_string($template) ? $template : '';
    if (empty($template)) {
      return;
    }
    preg_match_all('/\{\{[A-Z_]+\}\}/', $template, $matches);
    $unknown = array_diff($matches[0], $allowed);
    if (!empty($unknown)) {
      $form_state->setErrorByName($element_name, $this->t(
        'Unknown placeholder(s) in template: @placeholders. Allowed: @allowed.',
        [
          '@placeholders' => implode(', ', $unknown),
          '@allowed' => implode(', ', $allowed),
        ]
      ));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @param-out array<mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $max_history = $form_state->getValue('max_history_length');
    $threshold = $form_state->getValue('node_type_index_threshold');
    $max_rounds = $form_state->getValue('max_tool_rounds');
    $this->config('flowdrop_chat.settings')
      ->set('chat_mode', ChatService::normalizeChatMode($form_state->getValue('chat_mode')))
      ->set('max_tool_rounds', is_numeric($max_rounds) ? (int) $max_rounds : ChatService::DEFAULT_MAX_TOOL_ROUNDS)
      ->set('run_tools', (bool) $form_state->getValue('run_tools'))
      ->set('agent_prompt_template', $form_state->getValue('agent_prompt_template') ?? '')
      ->set('llm_provider', $form_state->getValue('llm_provider') ?? '')
      ->set('system_prompt_template', $form_state->getValue('system_prompt_template') ?? '')
      ->set('max_history_length', is_numeric($max_history) ? (int) $max_history : 0)
      ->set('node_type_index_threshold', is_numeric($threshold) ? (int) $threshold : 30)
      ->set('memory_backend', $form_state->getValue('memory_backend'))
      ->set('processing_mode', ChatService::normalizeProcessingMode($form_state->getValue('processing_mode')))
      ->set('processing_workflow', $form_state->getValue('processing_workflow') ?? '')
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Builds select options from available FlowDrop workflows.
   *
   * @return array<string, string>
   *   Options keyed by workflow ID with workflow labels.
   */
  private function buildWorkflowOptions(): array {
    $options = [];
    $workflows = $this->entityTypeManager->getStorage('flowdrop_workflow')->loadMultiple();
    foreach ($workflows as $id => $workflow) {
      $options[(string) $id] = (string) $workflow->label();
    }
    return $options;
  }

  /**
   * Builds select options from registered memory backend plugins.
   *
   * @return array<string, string>
   *   Options keyed by plugin ID with human-readable labels.
   */
  private function buildBackendOptions(): array {
    $options = [];
    foreach ($this->backendPluginManager->getDefinitions() as $id => $definition) {
      $label = is_array($definition) ? ($definition['label'] ?? $id) : $id;
      $options[(string) $id] = is_scalar($label) || $label instanceof \Stringable ? (string) $label : (string) $id;
    }
    return $options;
  }

  /**
   * Builds select options from available chat models.
   *
   * @return array<string, string>
   *   Options keyed by "provider:model_id" with human-readable labels.
   */
  private function buildModelOptions(): array {
    $options = [];
    // AiModelService lives in flowdrop_ai_provider, which cannot be a composer
    // dependency (see the note in phpstan.neon), so its return type is mixed
    // under standalone analysis and the collection itself needs narrowing.
    $models = $this->aiModelService->getAvailableModels('chat');
    if (!is_array($models)) {
      return $options;
    }

    foreach ($models as $model_id => $model) {
      if (!is_array($model)) {
        continue;
      }
      $provider = $model['provider'] ?? NULL;
      $name = $model['name'] ?? NULL;
      if (!is_string($provider) || !is_string($name)) {
        continue;
      }
      $options[$provider . ':' . $model_id] = $name . ' (' . $provider . ')';
    }

    return $options;
  }

}
