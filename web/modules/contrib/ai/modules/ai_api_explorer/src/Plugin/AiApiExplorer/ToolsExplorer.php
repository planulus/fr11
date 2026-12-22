<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Serialization\Yaml;
use Drupal\Component\Utility\Html;
use Drupal\Core\Access\AccessException;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\ContextDefinitionInterface;
use Drupal\Core\Plugin\ContextAwarePluginInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSession;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Service\AiProviderFormHelper;
use Drupal\ai\Service\FunctionCalling\FunctionCallPluginManager;
use Drupal\ai\Service\FunctionCalling\FunctionGroupPluginManager;
use Drupal\ai\Service\FunctionCalling\OverridableFunctionCallInterface;
use Drupal\ai\Service\FunctionCalling\StructuredExecutableFunctionCallInterface;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerHelper;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\RoleInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Runs a function call tool with arguments, without a model.
 *
 * Tools need no AI provider, so the explorer is always available. A run can
 * use the permissions of another role, to see what an agent working for that
 * role would get back.
 */
#[AiApiExplorer(
  id: 'tools_explorer',
  title: new TranslatableMarkup('Tools Explorer'),
  description: new TranslatableMarkup('Run any function-call tool with your own arguments, without a model, and see exactly what an agent would get back.'),
)]
final class ToolsExplorer extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'tools-results';

  /**
   * The IDs of the parts of the set up panel that change with the tool.
   */
  private const CARD = 'aie-tools-card';
  private const ARGUMENTS = 'aie-tools-arguments';
  private const CONFIRM = 'aie-tools-confirm';
  private const HINT = 'aie-tools-hint';

  /**
   * Tool groups whose tools only read.
   */
  private const READ_GROUPS = ['information_tools', 'context_tools'];

  /**
   * Tool groups whose tools change the site.
   */
  private const WRITE_GROUPS = ['modification_tools', 'drupal_actions'];

  /**
   * The rows of an output table shown before "Show all".
   */
  private const TABLE_ROWS = 8;

  /**
   * The most rows an output table shows; the raw output has all of them.
   */
  private const TABLE_LIMIT = 500;

  /**
   * The most characters of output a run keeps.
   */
  private const OUTPUT_LIMIT = 100000;

  /**
   * The executable tool definitions, keyed by plugin ID.
   */
  private ?array $tools = NULL;

  /**
   * The argument definitions of the tools, keyed by plugin ID.
   */
  private array $arguments = [];

  /**
   * Constructs the explorer.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\ai\Service\AiProviderFormHelper $aiProviderHelper
   *   The AI Provider Helper.
   * @param \Drupal\ai_api_explorer\ExplorerHelper $explorerHelper
   *   The Explorer helper.
   * @param \Drupal\ai\AiProviderPluginManager $providerManager
   *   The Provider Manager.
   * @param \Drupal\ai\Service\FunctionCalling\FunctionCallPluginManager $functionCallPluginManager
   *   The tool plugin manager.
   * @param \Drupal\ai\Service\FunctionCalling\FunctionGroupPluginManager $functionGroupPluginManager
   *   The tool group plugin manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager, for the roles.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accountSwitcher
   *   The account switcher, to run as a role.
   * @param \Drupal\user\PermissionHandlerInterface $permissionHandler
   *   The permission handler, to compare roles with the current user.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    RequestStack $requestStack,
    AiProviderFormHelper $aiProviderHelper,
    ExplorerHelper $explorerHelper,
    AiProviderPluginManager $providerManager,
    protected FunctionCallPluginManager $functionCallPluginManager,
    protected FunctionGroupPluginManager $functionGroupPluginManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountProxyInterface $currentUser,
    protected AccountSwitcherInterface $accountSwitcher,
    protected PermissionHandlerInterface $permissionHandler,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $requestStack, $aiProviderHelper, $explorerHelper, $providerManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('request_stack'),
      $container->get('ai.form_helper'),
      $container->get('ai_api_explorer.helper'),
      $container->get('ai.provider'),
      $container->get('plugin.manager.ai.function_calls'),
      $container->get('plugin.manager.ai.function_groups'),
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get('account_switcher'),
      $container->get('user.permissions'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * Tools run without a model, so no provider is needed.
   */
  public function isActive(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getHubSummary(): ?string {
    return (string) $this->formatPlural(count($this->tools()), '1 tool', '@count tools');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.tools';
    $defaults = $this->getEditedRunInput($form_state);
    $tools = $this->tools();
    $tool_id = $this->selectedTool($form_state, $defaults);
    $tool = $tool_id !== NULL ? $tools[$tool_id] : NULL;
    // Arguments, limits and role of an edited run belong to its tool only.
    if (($defaults['tool'] ?? NULL) !== $tool_id) {
      $defaults = [];
    }

    $form['setup']['tool_title'] = ExplorerUi::sectionTitle($this->t('Tool'));
    $form['setup']['card'] = $this->toolCard($tool);
    if ($tools) {
      $form['setup']['search'] = [
        '#type' => 'html_tag',
        '#tag' => 'label',
        '#value' => Markup::create('<span class="aie-sr">' . Html::escape((string) $this->t('Search tools')) . '</span>'
          . ExplorerUi::icon('search', 16)
          . '<input type="search" data-aie-tools-search placeholder="'
          . Html::escape((string) $this->formatPlural(count($tools), 'Search 1 tool', 'Search @count tools')) . '">'),
        '#attributes' => ['class' => ['aie-tools__search']],
      ];
    }
    $form['setup']['tools'] = $this->toolList($tool_id);
    if ($tools) {
      // The search hides every group that has no match, which can leave the
      // list empty. The script shows this line then and fills in the query.
      $form['setup']['tools_empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        // The script fills the span with the query, so it never carries
        // anything the user typed through the translation.
        '#value' => $this->t('No tools match @query.', [
          '@query' => Markup::create('<span data-aie-tools-empty-query></span>'),
        ]),
        '#attributes' => [
          // The quiet style the explorer uses for "no output", not the big
          // empty state of the hub: this line sits in a narrow panel, and
          // that one lays its children out in a column, which would break
          // the sentence around the query.
          'class' => ['aie-tools__empty'],
          'data-aie-tools-empty' => '',
          'hidden' => 'hidden',
        ],
      ];
    }

    $form['setup']['arguments'] = [
      '#type' => 'container',
      '#attributes' => ['id' => self::ARGUMENTS],
    ];
    if ($tool) {
      $form['setup']['arguments'] += $this->argumentElements($tool_id, $defaults);
    }

    $run_as = $this->runAsOptions();
    $stored_role = (string) ($defaults['run_as'] ?? '');
    $form['setup']['run_as_title'] = ExplorerUi::sectionTitle($this->t('Run as'));
    $form['setup']['run_as'] = [
      '#type' => 'select',
      '#title' => $this->t('Run as'),
      '#title_display' => 'invisible',
      '#options' => $run_as,
      '#default_value' => isset($run_as[$stored_role]) ? $stored_role : '',
      '#wrapper_attributes' => ['class' => ['aie-tools__run-as']],
      '#description' => $this->t('Tools check permissions. Try another role to see what it would get.'),
    ];

    $kind = $tool ? $this->toolKind($tool) : 'none';
    $form['setup']['foot'] = [
      '#type' => 'container',
      '#attributes' => ['id' => self::CONFIRM, 'class' => ['aie-tools__confirm']],
      '#weight' => 999,
      'confirm' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Let this tool change the site'),
        '#required' => TRUE,
        '#required_error' => $this->t('Confirm that the tool may change the site.'),
        '#access' => $kind === 'write' || $kind === 'unknown',
      ],
    ];
    $form['setup']['actions']['run'] = $this->runButton($this->t('Run tool'), self::RESULTS, $this->t('Running the tool'));
    $form['setup']['actions']['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => match ($kind) {
        'read' => $this->t('Its group suggests it only reads, so it runs right away.'),
        'none' => $this->t('Pick a tool to run.'),
        default => $this->t('Tools that can change the site run only after you confirm.'),
      },
      '#attributes' => ['id' => self::HINT, 'class' => ['aie-tools__hint']],
      '#weight' => 10,
    ];

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Tool output shows up here, newest first.'));
    if ($this->runManager()->isEnabled()) {
      $form['results']['note']['#value'] = Markup::create(ExplorerUi::icon('history', 14)
        . Html::escape((string) $this->t('History is on: runs are saved until you clear them or they pass the limits in the history settings. Each one records who it ran as.')));
    }
    return $form;
  }

  /**
   * Rebuilds the form for a newly picked tool and checks the pick on runs.
   *
   * @param array $element
   *   The tool list.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateToolList(array &$element, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement()['#name'] ?? '';
    if ($trigger === 'tool') {
      $form_state->setRebuild();
      return;
    }
    if ($trigger === 'aie_run' && !in_array((string) $form_state->getValue('tool'), $element['#aie_tools'], TRUE)) {
      $form_state->setErrorByName('tool', new TranslatableMarkup('Pick a tool to run.'));
    }
  }

  /**
   * Replaces the parts of the set up panel that depend on the tool.
   *
   * @param array $form
   *   The rebuilt form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   The commands.
   */
  public static function ajaxToolChanged(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#' . self::CARD, $form['setup']['card']));
    $response->addCommand(new ReplaceCommand('#' . self::ARGUMENTS, $form['setup']['arguments']));
    $response->addCommand(new ReplaceCommand('#' . self::CONFIRM, $form['setup']['foot']));
    $response->addCommand(new ReplaceCommand('#' . self::HINT, $form['setup']['actions']['hint']));
    return $response;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    $tool_id = (string) $form_state->getValue('tool');
    $tool = $this->tools()[$tool_id] ?? NULL;
    if (!$tool) {
      return;
    }
    $args = [];
    $limits = [];
    foreach (array_keys($this->arguments($tool_id)) as $name) {
      $key = $this->elementKey((string) $name);
      $args[$name] = $form_state->getValue(['args', $key]) ?? '';
      $limit = $form_state->getValue(['limits', $key]);
      if (is_array($limit) && ($limit['action'] ?? '') !== '') {
        $limits[$name] = [
          'action' => (string) $limit['action'],
          'values' => (string) ($limit['values'] ?? ''),
        ];
      }
    }
    $run_as = (string) $form_state->getValue('run_as');
    if (!isset($this->runAsOptions()[$run_as])) {
      $run_as = '';
    }

    $this->executeRun($form_state, [
      'label' => (string) $tool['name'],
      'input' => [
        'tool' => $tool_id,
        'args' => $args,
        'limits' => $limits,
        'run_as' => $run_as,
      ],
    ], function (ExplorerRunInterface $run) use ($tool_id, $tool, $args, $limits, $run_as): array {
      $meta = [
        'function' => (string) ($tool['function_name'] ?? $tool_id),
        'group' => $this->groupLabel($tool),
        'ran_as' => $this->runAsLabel($run_as),
      ];
      // Kept when the run fails, so its card still says who it ran as.
      $run->set('output', $meta);
      try {
        $constraints = $this->limitConstraints($limits);
      }
      catch (\InvalidArgumentException $exception) {
        $run->set('output', $meta + ['kind' => 'limits']);
        throw $exception;
      }

      $invalid = NULL;
      $text = '';
      $structured = [];
      $account = $this->runAsAccount($run_as);
      if ($account) {
        $this->accountSwitcher->switchTo($account);
      }
      try {
        $function_call = $this->functionCallPluginManager->createInstance($tool_id);
        $this->applyLimits($function_call, $constraints);
        foreach ($this->callValues($tool_id, $args) as $name => $value) {
          $function_call->setContextValue($name, $value);
        }
        $violations = $function_call->validateContexts();
        if ($violations->count()) {
          $messages = [];
          foreach ($violations as $violation) {
            $root = $violation->getRoot();
            $label = is_object($root) && method_exists($root, 'getDataDefinition') ? (string) $root->getDataDefinition()->getLabel() : '';
            $messages[] = ($label !== '' ? $label . ': ' : '') . strip_tags((string) $violation->getMessage());
          }
          $invalid = implode("\n", $messages);
        }
        else {
          $function_call->execute();
          $text = $function_call->getReadableOutput();
          if ($function_call instanceof StructuredExecutableFunctionCallInterface) {
            // Plain arrays only, so the run can be stored.
            $structured = json_decode((string) json_encode($function_call->getStructuredOutput(), JSON_PARTIAL_OUTPUT_ON_ERROR), TRUE);
            $structured = is_array($structured) ? $structured : [];
          }
        }
      }
      catch (\Throwable $exception) {
        if ($this->isAccessError($exception)) {
          $run->set('output', $meta + ['kind' => 'access']);
        }
        throw $exception;
      }
      finally {
        if ($account) {
          $this->accountSwitcher->switchBack();
        }
      }
      if ($invalid !== NULL) {
        $run->set('output', $meta + ['kind' => 'invalid']);
        throw new \InvalidArgumentException($invalid);
      }

      $output = $meta + [
        'text' => mb_substr($text, 0, self::OUTPUT_LIMIT),
        'structured' => $structured,
        'truncated' => mb_strlen($text) > self::OUTPUT_LIMIT,
      ];
      // Drupal action tools report a denied action as their output.
      if (preg_match('/status: access_denied(?:\R(?:Error: )?(.*))?/s', $text, $match)) {
        $run->set('output', $output + ['kind' => 'access']);
        // The run card shows this message to the user, so the fallback is
        // translated. The tool's own message stays as the tool wrote it.
        $message = trim($match[1] ?? '') ?: (string) $this->t('Access denied.');
        throw new \RuntimeException($message);
      }
      return ['label' => (string) $tool['name'], 'output' => $output];
    });
  }

  /**
   * {@inheritdoc}
   */
  public function getResponse(array &$form, FormStateInterface $form_state): array {
    return $this->resultsResponse($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCard(ExplorerRunInterface $run): array {
    $build = parent::buildRunCard($run);
    if ($run->getStatus() !== ExplorerRunStatus::Error) {
      return $build;
    }
    $output = $run->getOutput();
    $ran_as = (string) ($output['ran_as'] ?? '');
    $role = (string) ($run->getInput()['run_as'] ?? '');
    switch ($output['kind'] ?? '') {
      case 'invalid':
        $title = $this->t('Arguments not valid, so the tool did not run');
        $help = $this->t('Fix the arguments and run the tool again.');
        break;

      case 'limits':
        $title = $this->t('Limits not valid, so the tool did not run');
        $help = $this->t('Give each limit at least one value, or allow all.');
        break;

      case 'access':
        $title = $ran_as !== '' ? $this->t('Access denied for @who', ['@who' => $ran_as]) : $this->t('Access denied');
        $help = match ($role) {
          '' => $this->t('An agent running for you would get this message back.'),
          RoleInterface::ANONYMOUS_ID => $this->t('An agent running for an anonymous visitor would get this message back.'),
          default => $this->t('An agent running for a user with this role would get this message back.'),
        };
        break;

      default:
        $title = $this->t('The tool failed');
        $help = NULL;
    }
    $build['#error']['title'] = $title;
    $build['#error']['actions'] = [
      'help' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $help,
        '#attributes' => ['class' => ['aie-tools__help']],
        '#access' => $help !== NULL,
      ],
      'retry' => $build['#error']['actions'],
    ];
    // The code shows how to reproduce the failure too.
    $code = $this->buildRunCode($run);
    $build['#code'] = $code !== NULL ? ExplorerUi::code($code) : NULL;
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    return $run->label() ?: (string) ($run->getInput()['tool'] ?? '');
  }

  /**
   * {@inheritdoc}
   */
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|array|null {
    $input = $run->getInput();
    $tool_id = (string) ($input['tool'] ?? '');
    $function = (string) ($run->getOutput()['function'] ?? $tool_id);
    $parts = [];
    foreach ($this->callValues($tool_id, (array) ($input['args'] ?? [])) as $name => $value) {
      $parts[] = '<span class="aie-tools__key">' . Html::escape($name . ': ') . '</span><span class="aie-tools__arg">'
        . Html::escape($this->shortValue($value)) . '</span>';
    }
    return [
      '#markup' => Markup::create('<span class="aie-tools__call">' . Html::escape($function) . '(' . implode(', ', $parts) . ')</span>'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $meta = [];
    if (!empty($output['group'])) {
      $meta[] = (string) $output['group'];
    }
    if (!empty($output['ran_as'])) {
      $meta[] = $this->t('Ran as @who', ['@who' => $output['ran_as']]);
    }
    $duration = $run->getDuration();
    if ($duration !== NULL && $run->getStatus() !== ExplorerRunStatus::Error) {
      $meta[] = match (TRUE) {
        $duration < 1 => (string) $this->t('under 1 ms'),
        $duration < 1000 => (string) $this->t('@count ms', ['@count' => $duration]),
        default => ExplorerUi::duration($duration),
      };
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $text = (string) ($output['text'] ?? '');
    $structured = is_array($output['structured'] ?? NULL) ? $output['structured'] : [];
    $raw = $text !== '' ? $text : ($structured ? Yaml::encode($structured) : '');
    $build = [];
    if ($raw === '') {
      $build['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The tool returned no output.'),
        '#attributes' => ['class' => ['aie-tools__empty']],
      ];
      return $build;
    }

    $table = $this->outputTable($text, $structured);
    if (!$table) {
      $build['raw'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-tools__text']],
        'copy' => ExplorerUi::copyButton($this->t('Copy the output'), NULL, $raw),
        'pre' => [
          '#type' => 'html_tag',
          '#tag' => 'pre',
          '#value' => Html::escape($raw),
          '#attributes' => ['class' => ['aie-tools__raw'], 'tabindex' => '0'],
        ],
      ];
    }
    else {
      $build['output'] = $this->buildTable($table, $raw);
    }
    if (!empty($output['truncated'])) {
      $build['truncated'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The output was cut to @count characters.', ['@count' => number_format(self::OUTPUT_LIMIT)]),
        '#attributes' => ['class' => ['aie-tools__note']],
      ];
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $tool_id = (string) ($input['tool'] ?? '');
    if ($tool_id === '') {
      return NULL;
    }
    $run_as = (string) ($input['run_as'] ?? '');
    $code = new CodeExample();
    $indent = '';
    if ($run_as !== '') {
      if ($run_as === RoleInterface::ANONYMOUS_ID) {
        $code->use(AnonymousUserSession::class)
          ->comment('Run as an anonymous visitor to check what the tool allows.')
          ->line("\$switcher = \\Drupal::service('account_switcher');")
          ->line('$switcher->switchTo(new AnonymousUserSession());');
      }
      else {
        $code->use(UserSession::class)
          ->comment('Run with the permissions of a role to check what the tool allows.')
          ->line("\$switcher = \\Drupal::service('account_switcher');");
        $uid = $this->runAsUid();
        if ($uid) {
          $code->line("\$switcher->switchTo(new UserSession(['uid' => @0, 'roles' => @1]));", $uid, $this->runAsRoles($run_as));
        }
        else {
          $code->line("\$switcher->switchTo(new UserSession(['roles' => @0]));", $this->runAsRoles($run_as));
        }
      }
      $code->line('try {');
      $indent = '  ';
    }
    $code->line($indent . "\$tools = \\Drupal::service('plugin.manager.ai.function_calls');")
      ->line($indent . '$tool = $tools->createInstance(@0);', $tool_id);
    $limits = $this->limitConstraints((array) ($input['limits'] ?? []), FALSE);
    if ($limits) {
      $code->line($indent . '// Limit what an agent may send.');
    }
    foreach ($limits as $name => $limit) {
      $code->line($indent . '$definition = clone $tool->getContextDefinition(@0);', $name);
      if ($limit['action'] === 'force_value') {
        $code->line($indent . "\$definition->addConstraint('FixedValue', @0);", ['value' => $limit['values'][0]])
          ->line($indent . '$definition->setDefaultValue(@0);', $limit['values'][0])
          ->line($indent . '$definition->setRequired(FALSE);');
      }
      else {
        $code->line($indent . "\$definition->addConstraint('Choice', @0);", ['choices' => $limit['values']]);
      }
      $code->line($indent . '$tool->setContextDefinitionOverride(@0, $definition);', $name);
    }
    foreach ($this->callValues($tool_id, (array) ($input['args'] ?? [])) as $name => $value) {
      $code->line($indent . '$tool->setContextValue(@0, @1);', $name, $value);
    }
    $code->blank()
      ->line($indent . '$violations = $tool->validateContexts();')
      ->line($indent . 'if ($violations->count() === 0) {')
      ->line($indent . '  $tool->execute();')
      ->line($indent . '  $output = $tool->getReadableOutput();');
    if (!empty($run->getOutput()['structured'])) {
      $code->line($indent . '  $data = $tool->getStructuredOutput();');
    }
    $code->line($indent . '}');
    if (($run->getOutput()['kind'] ?? '') === 'invalid') {
      $code->line($indent . 'else {')
        ->line($indent . '  // Required arguments and limits are checked here.')
        ->line($indent . '  foreach ($violations as $violation) {')
        ->line($indent . "    \$errors[] = \$violation->getRoot()->getDataDefinition()->getLabel() . ': ' . \$violation->getMessage();")
        ->line($indent . '  }')
        ->line($indent . '}');
    }
    if ($run_as !== '') {
      $code->line('}')
        ->line('catch (\Exception $e) {')
        ->line('  // Tools throw an exception when the user may not use them.')
        ->line('  $message = $e->getMessage();')
        ->line('}')
        ->line('finally {')
        ->line('  $switcher->switchBack();')
        ->line('}');
    }
    return $code->render();
  }

  /**
   * Returns the tools that can run, sorted by name.
   *
   * @return array
   *   Tool plugin definitions keyed by plugin ID.
   */
  protected function tools(): array {
    if ($this->tools === NULL) {
      $this->tools = $this->functionCallPluginManager->getExecutableDefinitions();
      uasort($this->tools, fn (array $a, array $b) => strnatcasecmp((string) $a['name'], (string) $b['name']));
    }
    return $this->tools;
  }

  /**
   * Returns the arguments of a tool as context definitions.
   *
   * The tool is asked, not its plugin definition: tools from Tool API define
   * their input with their own definitions, which the tool adapts to context
   * definitions.
   *
   * @param string $tool_id
   *   The tool plugin ID.
   *
   * @return \Drupal\Core\Plugin\Context\ContextDefinitionInterface[]
   *   The definitions keyed by argument name.
   */
  protected function arguments(string $tool_id): array {
    if (!isset($this->arguments[$tool_id])) {
      $definitions = $this->tools()[$tool_id]['context_definitions'] ?? [];
      try {
        $tool = $this->functionCallPluginManager->createInstance($tool_id);
        if ($tool instanceof ContextAwarePluginInterface) {
          $definitions = $tool->getContextDefinitions();
        }
      }
      catch (\Throwable) {
        // A tool that cannot be created keeps the definitions it declares.
      }
      $this->arguments[$tool_id] = array_filter($definitions, fn ($definition): bool => $definition instanceof ContextDefinitionInterface);
    }
    return $this->arguments[$tool_id];
  }

  /**
   * Returns the tool to show: picked, from the edited run or from the URL.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $defaults
   *   The input of the edited run.
   *
   * @return string|null
   *   A tool plugin ID, or NULL.
   */
  protected function selectedTool(FormStateInterface $form_state, array $defaults): ?string {
    $candidates = [
      $form_state->getValue('tool'),
      // The first build of a submission has no values yet.
      $form_state->getUserInput()['tool'] ?? NULL,
      $defaults['tool'] ?? NULL,
      $this->getRequest()->query->get('tool'),
    ];
    foreach ($candidates as $candidate) {
      if (is_string($candidate) && isset($this->tools()[$candidate])) {
        return $candidate;
      }
    }
    return NULL;
  }

  /**
   * Builds the card of the picked tool.
   *
   * @param array|null $tool
   *   The tool definition, or NULL when none is picked.
   *
   * @return array
   *   The render array.
   */
  protected function toolCard(?array $tool): array {
    $card = [
      '#type' => 'container',
      '#attributes' => ['id' => self::CARD, 'class' => ['aie-tools__card']],
    ];
    if (!$tool) {
      $card['#attributes']['class'][] = 'aie-tools__card--empty';
      $card['text'] = $this->tag('p', $this->tools()
        ? $this->t('No tool picked yet. Pick one from the list below.')
        : $this->t('No tools are installed. Modules such as AI Agents add them.'), 'aie-tools__card-desc');
      return $card;
    }
    $card['head'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-tools__card-head']],
      'name' => $this->tag('span', (string) $tool['name'], 'aie-tools__card-name'),
      'status' => match ($this->toolKind($tool)) {
        'read' => ExplorerUi::status($this->t('Likely reads only'), 'ok'),
        'write' => ExplorerUi::status($this->t('Likely changes the site'), 'warning'),
        default => ExplorerUi::status($this->t('May change the site'), 'warning'),
      },
    ];
    // Tools do not declare whether they change the site.
    $card['head']['status']['#attributes']['title'] = (string) $this->t('A guess from the tool group.');
    $card['function'] = $this->tag('span', ($tool['function_name'] ?? '') . ' · ' . $tool['id'], 'aie-tools__card-fn');
    if (!empty($tool['description'])) {
      $card['description'] = $this->tag('p', (string) $tool['description'], 'aie-tools__card-desc');
    }
    $card['chips'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-tools__card-head']],
      'group' => $this->tag('span', $this->groupLabel($tool), 'aie-chip'),
      'module' => $this->tag('span', (string) ($tool['provider'] ?? ''), 'aie-chip'),
    ];
    return $card;
  }

  /**
   * Builds an element with escaped text.
   *
   * @param string $tag
   *   The tag name.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $text
   *   The text.
   * @param string $class
   *   The class.
   *
   * @return array
   *   The render array.
   */
  protected function tag(string $tag, string|TranslatableMarkup $text, string $class): array {
    return [
      '#type' => 'html_tag',
      '#tag' => $tag,
      '#value' => $text instanceof TranslatableMarkup ? $text : Html::escape($text),
      '#attributes' => ['class' => [$class]],
    ];
  }

  /**
   * Builds the tools as radios in collapsible groups.
   *
   * @param string|null $selected
   *   The picked tool.
   *
   * @return array
   *   The render array.
   */
  protected function toolList(?string $selected): array {
    $groups = [];
    $definitions = $this->functionGroupPluginManager->getDefinitions();
    foreach ($this->tools() as $id => $tool) {
      $group = (string) ($tool['group'] ?? '');
      $groups[isset($definitions[$group]) ? $group : 'other_fallback'][$id] = $tool;
    }
    uksort($groups, function (string $a, string $b) use ($definitions): int {
      $weight = ($definitions[$a]['weight'] ?? 1000) <=> ($definitions[$b]['weight'] ?? 1000);
      return $weight ?: strnatcasecmp((string) ($definitions[$a]['group_name'] ?? $a), (string) ($definitions[$b]['group_name'] ?? $b));
    });

    $list = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-tools__groups'], 'data-aie-tools-groups' => ''],
      '#element_validate' => [[self::class, 'validateToolList']],
      '#aie_tools' => array_map('strval', array_keys($this->tools())),
    ];
    $first = TRUE;
    foreach ($groups as $group => $tools) {
      $open = $selected !== NULL ? isset($tools[$selected]) : $first;
      $first = FALSE;
      $name = (string) ($definitions[$group]['group_name'] ?? $this->t('Other'));
      $list[$group] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-tools__rows']],
        '#prefix' => Markup::create('<details class="aie-tools__group" data-aie-tools-group' . ($open ? ' open' : '') . '><summary>'
          . ExplorerUi::icon('chevron-right', 14) . '<span class="aie-tools__group-name">' . Html::escape($name) . '</span>'
          . '<span class="aie-count">' . count($tools) . '</span></summary>'),
        '#suffix' => Markup::create('</details>'),
      ];
      $index = 0;
      foreach ($tools as $id => $tool) {
        $chip = $this->toolKind($tool) === 'write' ? ' <span class="aie-chip" title="' . Html::escape((string) $this->t('A guess from the tool group.')) . '">' . Html::escape((string) $this->t('Likely changes the site')) . '</span>' : '';
        $list[$group]['tool_' . $index++] = [
          '#type' => 'radio',
          '#title' => Markup::create('<span class="aie-tools__row-name">' . Html::escape((string) $tool['name']) . $chip . '</span>'
            . '<span class="aie-tools__row-id">' . Html::escape((string) $id) . '</span>'),
          '#return_value' => (string) $id,
          '#default_value' => $selected,
          '#parents' => ['tool'],
          '#wrapper_attributes' => [
            'class' => ['aie-tools__row'],
            'data-aie-tools-row' => mb_strtolower($tool['name'] . ' ' . $id . ' ' . ($tool['function_name'] ?? '') . ' ' . $name),
          ],
          '#ajax' => [
            'callback' => [self::class, 'ajaxToolChanged'],
            'event' => 'change',
            'progress' => ['type' => 'throbber', 'message' => NULL],
          ],
        ];
      }
    }
    return $list;
  }

  /**
   * Builds the argument fields and limits of a tool.
   *
   * @param string $tool_id
   *   The tool plugin ID.
   * @param array $defaults
   *   The input of the edited run of this tool.
   *
   * @return array
   *   Render arrays.
   */
  protected function argumentElements(string $tool_id, array $defaults): array {
    $definitions = $this->arguments($tool_id);
    $build = ['title' => ExplorerUi::sectionTitle($this->t('Arguments'))];
    if (!$definitions) {
      $build['none'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('This tool takes no arguments.'),
        '#attributes' => ['class' => ['aie-tools__none']],
      ];
      return $build;
    }
    $build['args'] = ['#type' => 'container', '#tree' => TRUE];
    $build['limits'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['aie-tools__limits-body']],
      '#prefix' => Markup::create('<details class="aie-tools__limits"' . (!empty($defaults['limits']) ? ' open' : '') . '><summary>'
        . ExplorerUi::icon('chevron-right', 14) . Html::escape((string) $this->t('Limit what an agent may send')) . '</summary>'),
      '#suffix' => Markup::create('</details>'),
      'intro' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Restrict an argument to a list of values, or force one value. Agents that use this tool with limits get the same check.'),
        '#attributes' => ['class' => ['aie-tools__limits-intro']],
      ],
    ];
    foreach ($definitions as $name => $definition) {
      $key = $this->elementKey((string) $name);
      $build['args'][$key] = $this->argumentElement($definition, $defaults['args'][$name] ?? NULL);
      $limit = $defaults['limits'][$name] ?? [];
      $label = (string) ($definition->getLabel() ?: $name);
      $build['limits'][$key] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-tools__limit']],
        'action' => [
          '#type' => 'select',
          // Tools can come from other systems, such as MCP servers.
          '#title' => Html::escape($label),
          '#options' => [
            '' => $this->t('Allow all'),
            'only_allow' => $this->t('Only allow certain values'),
            'force_value' => $this->t('Force a value'),
          ],
          '#default_value' => $limit['action'] ?? '',
        ],
        'values' => [
          '#type' => 'textarea',
          '#title' => $this->t('Values for @name', ['@name' => $label]),
          '#title_display' => 'invisible',
          '#description' => $this->t('One value per line. A forced value uses the first line.'),
          '#rows' => 2,
          '#default_value' => $limit['values'] ?? '',
          '#states' => [
            'invisible' => [':input[name="limits[' . $key . '][action]"]' => ['value' => '']],
          ],
        ],
      ];
    }
    return $build;
  }

  /**
   * Builds the field of one argument.
   *
   * Required arguments are marked but not enforced by the form: the tool
   * checks them, as it would for an agent.
   *
   * @param \Drupal\Core\Plugin\Context\ContextDefinitionInterface $definition
   *   The argument.
   * @param mixed $default
   *   The stored value, from an edited run.
   *
   * @return array
   *   The form element.
   */
  protected function argumentElement(ContextDefinitionInterface $definition, mixed $default): array {
    $type = (string) $definition->getDataType();
    $multiple = $definition->isMultiple();
    $required = $definition->isRequired();
    $label = '<span class="aie-tools__arg-label">' . Html::escape((string) $definition->getLabel()) . '</span>';
    if ($required) {
      $label .= '<span class="aie-tools__req" aria-hidden="true">*</span><span class="aie-sr"> ' . Html::escape((string) $this->t('required')) . '</span>';
    }
    $label .= '<span class="aie-tools__type">' . Html::escape($type . ($multiple ? '[]' : '')) . '</span>';
    $element = [
      '#title' => Markup::create($label),
      '#description' => (string) ($definition->getDescription() ?? ''),
      '#wrapper_attributes' => ['class' => ['aie-tools__field']],
    ];
    $fallback = $definition->getDefaultValue();
    $fallback = is_scalar($fallback) && (string) $fallback !== '' ? (string) $fallback : NULL;
    $choices = $this->choices($definition);

    if ($choices && $multiple) {
      return $element + [
        '#type' => 'checkboxes',
        '#options' => $choices,
        '#default_value' => is_array($default) ? array_values(array_filter($default, fn ($value) => $value !== 0 && $value !== '')) : [],
        '#attributes' => ['class' => ['aie-chips']],
      ];
    }
    if ($choices) {
      return $element + [
        '#type' => 'select',
        '#options' => ['' => $fallback !== NULL ? $this->t('Default (@value)', ['@value' => $fallback]) : $this->t('- Not set -')] + $choices,
        '#default_value' => is_string($default) && isset($choices[$default]) ? $default : '',
      ];
    }
    if ($type === 'boolean') {
      return $element + [
        '#type' => 'radios',
        '#options' => ['' => $this->t('Not set'), '1' => $this->t('True'), '0' => $this->t('False')],
        '#default_value' => is_string($default) ? $default : '',
        '#attributes' => ['class' => ['aie-seg']],
      ];
    }
    $long = $multiple || in_array($type, ['map', 'any', 'list', 'string_long', 'text'], TRUE);
    if ($multiple) {
      $element['#description'] = trim($element['#description'] . ' ' . $this->t('One value per line.'));
    }
    $element += [
      '#type' => $long ? 'textarea' : 'textfield',
      '#default_value' => is_scalar($default) ? (string) $default : '',
      '#attributes' => [],
    ];
    if ($long) {
      $element['#rows'] = $multiple ? 3 : 2;
    }
    else {
      $element['#maxlength'] = NULL;
    }
    if ($fallback !== NULL) {
      // Attributes are escaped when rendered, so they get the plain text.
      $element['#attributes']['placeholder'] = Html::decodeEntities((string) $this->t('Default: @value', ['@value' => $fallback]));
    }
    if (in_array($type, ['integer', 'float', 'decimal'], TRUE)) {
      $element['#attributes']['inputmode'] = $type === 'integer' ? 'numeric' : 'decimal';
    }
    if ($required) {
      $element['#attributes']['aria-required'] = 'true';
    }
    return $element;
  }

  /**
   * Returns the allowed values of an argument, from its constraints.
   *
   * @param \Drupal\Core\Plugin\Context\ContextDefinitionInterface $definition
   *   The argument.
   *
   * @return array
   *   Values keyed by themselves, or an empty array.
   */
  protected function choices(ContextDefinitionInterface $definition): array {
    $constraints = $definition->getConstraints();
    foreach (['Choice', 'AllowedValues'] as $name) {
      $constraint = $constraints[$name] ?? NULL;
      if (!is_array($constraint)) {
        continue;
      }
      $list = is_array($constraint['choices'] ?? NULL) ? $constraint['choices'] : (array_is_list($constraint) ? $constraint : []);
      $list = array_map('strval', array_filter($list, 'is_scalar'));
      if ($list) {
        return array_combine($list, $list);
      }
    }
    return [];
  }

  /**
   * Turns stored argument fields into the values to set on the tool.
   *
   * @param string $tool_id
   *   The tool plugin ID.
   * @param array $args
   *   Field values keyed by argument name.
   *
   * @return array
   *   Values keyed by argument name, without empty ones.
   */
  protected function callValues(string $tool_id, array $args): array {
    $definitions = $this->arguments($tool_id);
    $values = [];
    foreach ($args as $name => $raw) {
      $definition = $definitions[$name] ?? NULL;
      if (is_array($raw)) {
        $list = array_values(array_filter($raw, fn ($value) => $value !== 0 && $value !== NULL && $value !== ''));
        if ($list) {
          $values[$name] = array_map('strval', $list);
        }
        continue;
      }
      $raw = (string) $raw;
      if (trim($raw) === '') {
        continue;
      }
      if ($definition instanceof ContextDefinitionInterface && $definition->getDataType() === 'boolean') {
        $values[$name] = $raw === '1';
      }
      elseif ($definition instanceof ContextDefinitionInterface && $definition->isMultiple()) {
        $values[$name] = array_values(array_filter(array_map('trim', preg_split('/\R/', $raw)), 'strlen'));
      }
      else {
        $values[$name] = $raw;
      }
    }
    return $values;
  }

  /**
   * Returns the limits that apply, with their values as lists.
   *
   * @param array $limits
   *   Stored limits keyed by argument name: action and values.
   * @param bool $strict
   *   Whether a limit without values is an error, or is left out.
   *
   * @return array
   *   Limits keyed by argument name, with values as a list of strings.
   *
   * @throws \InvalidArgumentException
   *   When a limit has no values.
   */
  protected function limitConstraints(array $limits, bool $strict = TRUE): array {
    $constraints = [];
    foreach ($limits as $name => $limit) {
      $action = is_array($limit) ? (string) ($limit['action'] ?? '') : '';
      if (!in_array($action, ['only_allow', 'force_value'], TRUE)) {
        continue;
      }
      $values = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($limit['values'] ?? ''))), 'strlen'));
      if (!$values && !$strict) {
        continue;
      }
      if (!$values) {
        // The run card shows this message to the user, so it is translated.
        // It is plain text and escaped where it is shown, so the escaped
        // placeholder is decoded.
        $message = Html::decodeEntities((string) $this->t('The limit of "@name" needs at least one value.', ['@name' => $name]));
        throw new \InvalidArgumentException($message);
      }
      $constraints[$name] = ['action' => $action, 'values' => $values];
    }
    return $constraints;
  }

  /**
   * Applies limits to a tool, without changing the shared definitions.
   *
   * @param object $function_call
   *   The tool.
   * @param array $limits
   *   Limits from limitConstraints().
   */
  protected function applyLimits(object $function_call, array $limits): void {
    if (!$limits) {
      return;
    }
    if (!$function_call instanceof OverridableFunctionCallInterface) {
      // The run card shows this message to the user, so it is translated.
      $message = (string) $this->t('This tool does not support limits.');
      throw new \RuntimeException($message);
    }
    foreach ($limits as $name => $limit) {
      $definition = clone $function_call->getContextDefinition($name);
      if ($limit['action'] === 'force_value') {
        $definition->addConstraint('FixedValue', ['value' => $limit['values'][0]]);
        $definition->setDefaultValue($limit['values'][0]);
        $definition->setRequired(FALSE);
      }
      else {
        $definition->addConstraint('Choice', ['choices' => $limit['values']]);
      }
      $function_call->setContextDefinitionOverride($name, $definition);
    }
  }

  /**
   * Returns the roles the current user may run tools as.
   *
   * Running as a role must never grant more access. A role is offered when
   * it has no permission the user lacks. Roles can also carry access that is
   * not a permission, such as node grants, so only users who may administer
   * permissions get roles they do not have themselves. The run keeps the ID
   * of the user, see runAsUid().
   *
   * @return array
   *   Labels keyed by role ID, with an empty key for the current user.
   */
  protected function runAsOptions(): array {
    $options = ['' => $this->t('Me (@name)', ['@name' => $this->currentUser->getDisplayName()])];
    $any_role = $this->currentUser->hasPermission('administer permissions');
    $own = array_merge($this->currentUser->getRoles(), [RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID]);
    $all = NULL;
    /** @var \Drupal\user\RoleInterface[] $roles */
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple();
    $authenticated = isset($roles[RoleInterface::AUTHENTICATED_ID]) ? $roles[RoleInterface::AUTHENTICATED_ID]->getPermissions() : [];
    foreach ($roles as $id => $role) {
      if (!$any_role && !in_array($id, $own, TRUE)) {
        continue;
      }
      if ($role->isAdmin()) {
        $all ??= array_keys($this->permissionHandler->getPermissions());
        $permissions = $all;
      }
      else {
        $permissions = $role->getPermissions();
        if ($id !== RoleInterface::ANONYMOUS_ID) {
          $permissions = array_merge($authenticated, $permissions);
        }
      }
      foreach (array_unique($permissions) as $permission) {
        if (!$this->currentUser->hasPermission($permission)) {
          continue 2;
        }
      }
      $options[$id] = $role->label();
    }
    return $options;
  }

  /**
   * Returns the roles of the account a run uses.
   *
   * @param string $role
   *   A role ID.
   *
   * @return string[]
   *   Role IDs.
   */
  protected function runAsRoles(string $role): array {
    if ($role === RoleInterface::ANONYMOUS_ID) {
      return [RoleInterface::ANONYMOUS_ID];
    }
    return array_values(array_unique([RoleInterface::AUTHENTICATED_ID, $role]));
  }

  /**
   * Returns the account to switch to for a run.
   *
   * @param string $role
   *   A role ID, or an empty string for the current user.
   *
   * @return \Drupal\Core\Session\AccountInterface|null
   *   The account, or NULL to run as the current user.
   */
  protected function runAsAccount(string $role): ?AccountInterface {
    if ($role === '') {
      return NULL;
    }
    if (!isset($this->runAsOptions()[$role])) {
      // The run card shows this message to the user, so it is translated.
      $message = (string) $this->t('You cannot run tools as this role.');
      throw new \InvalidArgumentException($message);
    }
    if ($role === RoleInterface::ANONYMOUS_ID) {
      return new AnonymousUserSession();
    }
    // Like Search API's rendered item processor: a session with only the
    // role's permissions.
    return new UserSession(['uid' => $this->runAsUid(), 'roles' => $this->runAsRoles($role)]);
  }

  /**
   * Returns the user ID of the account a run as a role uses.
   *
   * The account keeps the ID of the current user. Without one it would be
   * user 0, the owner of what anonymous visitors made: a role with an "edit
   * own" permission could then change content the current user may not.
   * User 1 passes every permission check whatever its roles, so its runs as
   * a role stay without a user ID.
   *
   * @return int
   *   The user ID.
   */
  protected function runAsUid(): int {
    $uid = (int) $this->currentUser->id();
    return $uid === 1 ? 0 : $uid;
  }

  /**
   * Returns who a run is made as, for people.
   *
   * @param string $role
   *   A role ID, or an empty string for the current user.
   *
   * @return string
   *   The user name or the role label.
   */
  protected function runAsLabel(string $role): string {
    if ($role === '') {
      return (string) $this->currentUser->getDisplayName();
    }
    $entity = $this->entityTypeManager->getStorage('user_role')->load($role);
    return $entity ? (string) $entity->label() : $role;
  }

  /**
   * Whether an exception means the user may not use the tool.
   *
   * Tools mostly throw plain exceptions, so the message decides.
   *
   * @param \Throwable $exception
   *   The exception.
   *
   * @return bool
   *   TRUE for access errors.
   */
  protected function isAccessError(\Throwable $exception): bool {
    return $exception instanceof AccessDeniedHttpException
      || $exception instanceof AccessException
      || (bool) preg_match('/\b(permissions?|access denied|not allowed|not authori[sz]ed)\b/i', $exception->getMessage());
  }

  /**
   * Returns whether a tool only reads, changes the site, or is unknown.
   *
   * @param array $tool
   *   The tool definition.
   *
   * @return string
   *   One of read, write or unknown.
   */
  protected function toolKind(array $tool): string {
    $group = (string) ($tool['group'] ?? '');
    return match (TRUE) {
      in_array($group, self::READ_GROUPS, TRUE) => 'read',
      in_array($group, self::WRITE_GROUPS, TRUE) => 'write',
      default => 'unknown',
    };
  }

  /**
   * Returns the label of the group of a tool.
   *
   * @param array $tool
   *   The tool definition.
   *
   * @return string
   *   The group label.
   */
  protected function groupLabel(array $tool): string {
    $group = (string) ($tool['group'] ?? '');
    $definition = $group !== '' ? $this->functionGroupPluginManager->getDefinition($group, FALSE) : NULL;
    return (string) ($definition['group_name'] ?? $this->t('Other'));
  }

  /**
   * Returns the form key of an argument; colons do not work in names.
   */
  protected function elementKey(string $name): string {
    return str_replace(':', '__colon__', $name);
  }

  /**
   * Returns a value as a short literal for the call line of a run.
   */
  protected function shortValue(mixed $value): string {
    $text = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return mb_strlen($text) > 80 ? mb_substr($text, 0, 79) . '…' : $text;
  }

  /**
   * Builds a table from the output of a tool, if it has the shape of one.
   *
   * @param string $text
   *   The readable output.
   * @param array $structured
   *   The structured output.
   *
   * @return array|null
   *   An array with header (labels, or NULL for none), rows (lists of
   *   strings), path (keys unwrapped to reach the rows), same (values every
   *   row shared) and source (text or structured), or NULL.
   */
  protected function outputTable(string $text, array $structured): ?array {
    // A single line is a message, even when it parses as YAML.
    if (substr_count(trim($text), "\n") > 0) {
      try {
        $data = Yaml::decode($text);
      }
      catch (\Throwable) {
        $data = NULL;
      }
      $table = is_array($data) ? $this->tableFromData($data) : NULL;
      $table ??= $this->tableFromLines($text);
      if ($table) {
        return $table + ['source' => 'text'];
      }
    }
    $table = $structured ? $this->tableFromData($structured) : NULL;
    return $table ? $table + ['source' => 'structured'] : NULL;
  }

  /**
   * Builds a table from nested arrays, such as parsed YAML.
   *
   * Single keys that only wrap the data, such as an entity type and bundle,
   * are unwrapped first.
   *
   * @param array $data
   *   The data.
   *
   * @return array|null
   *   The table, see outputTable(), or NULL.
   */
  protected function tableFromData(array $data): ?array {
    $path = [];
    while (count($data) === 1 && !array_is_list($data) && is_array(reset($data))) {
      $path[] = (string) array_key_first($data);
      $data = reset($data);
    }
    if (!$data) {
      return NULL;
    }
    $nested = array_filter($data, 'is_array');
    if (!$nested) {
      $header = array_is_list($data) ? [$this->t('Value')] : [$this->t('Key'), $this->t('Value')];
      $rows = [];
      foreach ($data as $key => $value) {
        $rows[] = array_is_list($data) ? [$this->cell($value)] : [(string) $key, $this->cell($value)];
      }
      return ['header' => $header, 'rows' => $rows, 'path' => $path, 'same' => []];
    }
    if (count($nested) !== count($data) || array_filter($nested, 'array_is_list')) {
      return NULL;
    }
    $keys = array_map('array_keys', $nested);
    $shared = count($keys) > 1 ? array_intersect(...array_values($keys)) : reset($keys);
    $columns = array_values(array_unique(array_merge(...array_values($keys))));
    $is_list = array_is_list($data);
    if (!$shared || count($shared) * 2 < count($columns)) {
      // Different keys per entry: one row per value, such as bundles of
      // entity types.
      $rows = [];
      foreach ($nested as $key => $values) {
        foreach ($values as $sub => $value) {
          if (is_array($value)) {
            return NULL;
          }
          $rows[] = [(string) $key, (string) $sub, $this->cell($value)];
        }
      }
      return [
        'header' => [$this->t('Key'), $this->t('Name'), $this->t('Value')],
        'rows' => $rows,
        'path' => $path,
        'same' => [],
      ];
    }

    // Records: drop columns that repeat the key or are the same in every row.
    $same = [];
    foreach ($columns as $index => $column) {
      $values = array_map(fn (array $record) => $this->cell($record[$column] ?? NULL), $nested);
      $repeats_key = !$is_list && !array_diff_assoc($values, array_combine(array_keys($values), array_map('strval', array_keys($values))));
      if ($repeats_key) {
        unset($columns[$index]);
      }
      elseif (count($nested) > 2 && count(array_unique($values)) === 1) {
        $same[(string) $column] = reset($values);
        unset($columns[$index]);
      }
    }
    $rows = [];
    foreach ($nested as $key => $record) {
      $row = $is_list ? [] : [(string) $key];
      foreach ($columns as $column) {
        $row[] = $this->cell($record[$column] ?? NULL);
      }
      $rows[] = $row;
    }
    $header = array_merge($is_list ? [] : [$this->t('Key')], array_map('strval', $columns));
    return ['header' => $header, 'rows' => $rows, 'path' => $path, 'same' => $same];
  }

  /**
   * Builds a table from lines of comma separated values.
   *
   * Short cells on three or more lines, so sentences with a comma stay text.
   *
   * @param string $text
   *   The output.
   *
   * @return array|null
   *   The table, see outputTable(), or NULL.
   */
  protected function tableFromLines(string $text): ?array {
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', trim($text))), 'strlen'));
    if (count($lines) < 3) {
      return NULL;
    }
    $rows = array_map(fn (string $line) => array_map('trim', str_getcsv($line, ',', '"', '\\')), $lines);
    $width = count($rows[0]);
    if ($width < 2) {
      return NULL;
    }
    foreach ($rows as $row) {
      if (count($row) !== $width || array_filter($row, fn (?string $cell) => mb_strlen((string) $cell) > 100)) {
        return NULL;
      }
    }
    // A first line of capitalized words over data that is not is a header.
    $words = fn (array $row) => !array_filter($row, fn (string $cell) => !preg_match('/^\p{Lu}[\p{L} ]*$/u', $cell));
    $header = NULL;
    if ($words($rows[0]) && array_filter(array_slice($rows, 1), fn (array $row) => !$words($row))) {
      $header = array_shift($rows);
    }
    return ['header' => $header, 'rows' => $rows, 'path' => [], 'same' => []];
  }

  /**
   * Returns a value as the text of a table cell.
   */
  protected function cell(mixed $value): string {
    return match (TRUE) {
      $value === NULL, $value === [] => '',
      is_bool($value) => (string) ($value ? $this->t('Yes') : $this->t('No')),
      is_array($value), is_object($value) => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      default => (string) $value,
    };
  }

  /**
   * Builds an output table with a switch to the raw output.
   *
   * @param array $table
   *   The table, see outputTable().
   * @param string $raw
   *   The raw output.
   *
   * @return array
   *   The render array.
   */
  protected function buildTable(array $table, string $raw): array {
    $total = count($table['rows']);
    $rows = array_slice($table['rows'], 0, self::TABLE_LIMIT);
    $summary = (string) $this->formatPlural($total, '1 row', '@count rows');
    if ($table['path']) {
      $summary = (string) $this->t('@rows in @path', ['@rows' => $summary, '@path' => implode(' › ', $table['path'])]);
    }
    $html = '<table class="aie-tools__table">';
    if ($table['header']) {
      $html .= '<thead><tr>';
      foreach ($table['header'] as $label) {
        $html .= '<th scope="col">' . Html::escape((string) $label) . '</th>';
      }
      $html .= '</tr></thead>';
    }
    $html .= '<tbody>';
    foreach ($rows as $index => $row) {
      $html .= $index >= self::TABLE_ROWS ? '<tr data-aie-tools-extra hidden>' : '<tr>';
      foreach (array_values($row) as $column => $cell) {
        $html .= '<td' . ($column === 0 && count($row) > 1 ? ' class="aie-tools__mono"' : '') . '>' . Html::escape((string) $cell) . '</td>';
      }
      $html .= '</tr>';
    }
    $html .= '</tbody></table>';

    $notes = [];
    if (count($rows) > self::TABLE_ROWS) {
      $more = $total > count($rows)
        ? $this->t('Show @shown of @count rows', ['@shown' => count($rows), '@count' => $total])
        : $this->t('Show all @count rows', ['@count' => $total]);
      $notes['more'] = [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => $more,
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-tools__link'],
          'aria-expanded' => 'false',
          'data-aie-tools-more' => '',
          'data-aie-tools-label' => (string) $more,
          'data-aie-tools-less' => (string) $this->t('Show fewer rows'),
        ],
      ];
    }
    if ($table['same']) {
      $same = [];
      foreach ($table['same'] as $column => $value) {
        $same[] = $column . ' ' . $value;
      }
      $notes['same'] = $this->tag('span', $this->t('Same in every row: @values.', ['@values' => implode(', ', $same)]), 'aie-tools__same');
    }
    $notes['source'] = $this->tag('span', $table['source'] === 'structured'
      ? $this->t('The table shows the structured output of the tool.')
      : $this->t('The table is built from the raw output.'), 'aie-tools__source');

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-tools__output'], 'data-aie-tools-output' => ''],
      'views' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-tools__views']],
        // Each run switches its own output.
        'switch' => ExplorerUi::viewSwitch('tools-output', $this->t('Output view'), [
          'table' => $this->t('Table'),
          'raw' => $this->t('Raw output'),
        ], ['scope' => '[data-aie-tools-output]', 'remember' => 'none', 'class' => ['aie-tools__seg']]),
        'summary' => $this->tag('span', $summary, 'aie-tools__summary'),
        'copy' => ExplorerUi::copyButton($this->t('Copy the raw output'), NULL, $raw),
      ],
      'table' => [
        '#type' => 'container',
        '#attributes' => ExplorerUi::viewPane('tools-output', 'table'),
        'wrap' => [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#value' => Markup::create($html),
          '#attributes' => [
            'class' => ['aie-tools__table-wrap'],
            'tabindex' => '0',
            'role' => 'region',
            'aria-label' => (string) $this->t('Tool output'),
          ],
        ],
        'notes' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['aie-tools__notes']],
        ] + $notes,
      ],
      'raw' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#value' => Html::escape($raw),
        '#attributes' => [
          'class' => ['aie-tools__raw'],
          'tabindex' => '0',
          'hidden' => 'hidden',
        ] + ExplorerUi::viewPane('tools-output', 'raw'),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function supportsJsonExport(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  protected function importIntro(): string|TranslatableMarkup|null {
    return $this->t('Open a tool run from a file made with Export JSON, or paste JSON with the tool and its arguments.');
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    $tool = self::importText($input['tool'] ?? '');
    if ($tool === '') {
      return [];
    }
    $imported = ['tool' => $tool];
    // Each argument is text, or the list of a checkboxes field. The argument
    // elements drop a value of the wrong kind for their field, but a list
    // that holds lists would break the page, so it is left out here.
    $args = [];
    foreach (is_array($input['args'] ?? NULL) ? $input['args'] : [] as $name => $value) {
      if (is_bool($value)) {
        $args[$name] = $value ? '1' : '0';
      }
      elseif (is_scalar($value)) {
        $args[$name] = (string) $value;
      }
      elseif (is_array($value)) {
        $args[$name] = array_filter($value, static fn (mixed $item): bool => is_string($item) || is_int($item));
      }
    }
    // A limit is shown as an action and its values one per line. The values
    // may also be written as a list.
    $limits = [];
    foreach (is_array($input['limits'] ?? NULL) ? $input['limits'] : [] as $name => $limit) {
      $action = is_array($limit) ? self::importText($limit['action'] ?? '') : '';
      if (!in_array($action, ['only_allow', 'force_value'], TRUE)) {
        continue;
      }
      $values = $limit['values'] ?? '';
      $limits[$name] = [
        'action' => $action,
        'values' => is_array($values) ? implode("\n", self::importTextList($values)) : self::importText($values),
      ];
    }
    // Both always go in, so what was typed before the import is replaced.
    $imported['args'] = $args;
    $imported['limits'] = $limits;
    $run_as = self::importText($input['run_as'] ?? '');
    if ($run_as !== '') {
      $imported['run_as'] = $run_as;
    }
    return $imported;
  }

}
