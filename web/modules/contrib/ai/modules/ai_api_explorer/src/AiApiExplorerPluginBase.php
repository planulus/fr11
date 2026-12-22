<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\PluginBase;
use Drupal\Component\Utility\Html;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerTrait;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Service\AiProviderFormHelper;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\Traits\ExplorerImportExportTrait;
use Drupal\ai_api_explorer\Traits\ExplorerProviderSettingsTrait;
use Drupal\ai_api_explorer\Traits\ExplorerRunCardTrait;
use Drupal\ai_api_explorer\Traits\ExplorerSetupPageTrait;
use Drupal\ai_api_explorer\Traits\LegacyExplorerFormTrait;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Base class for ai_api_explorer plugins.
 */
abstract class AiApiExplorerPluginBase extends PluginBase implements AiApiExplorerInterface, ContainerFactoryPluginInterface, TrustedCallbackInterface {

  use MessengerTrait;
  use StringTranslationTrait;
  use ExplorerImportExportTrait;
  use ExplorerProviderSettingsTrait;
  use ExplorerRunCardTrait;
  use ExplorerSetupPageTrait;
  use LegacyExplorerFormTrait;

  /**
   * The run manager, set by the plugin manager.
   */
  protected ?ExplorerRunManager $runManager = NULL;

  /**
   * The date formatter, set by the plugin manager.
   */
  protected ?DateFormatterInterface $dateFormatter = NULL;

  /**
   * The time service, set by the plugin manager.
   */
  protected ?TimeInterface $time = NULL;

  /**
   * Sets the services every explorer shares.
   *
   * The plugin manager calls this after creating an explorer, so explorers
   * that override create() keep working.
   *
   * @param \Drupal\ai_api_explorer\ExplorerRunManager $run_manager
   *   The run manager.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   *
   * @internal
   */
  public function setExplorerServices(ExplorerRunManager $run_manager, DateFormatterInterface $date_formatter, TimeInterface $time): void {
    $this->runManager = $run_manager;
    $this->dateFormatter = $date_formatter;
    $this->time = $time;
  }

  /**
   * Constructs the base plugin.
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
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, protected RequestStack $requestStack, protected AiProviderFormHelper $aiProviderHelper, protected ExplorerHelper $explorerHelper, protected AiProviderPluginManager $providerManager) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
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
    );
    $instance->setMessenger($container->get('messenger'));
    return $instance;
  }

  /**
   * Gets the request object.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The request object.
   */
  protected function getRequest(): Request {
    return $this->requestStack->getCurrentRequest();
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): TranslatableMarkup {
    return $this->pluginDefinition['title'];
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->pluginDefinition['description'];
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    // Cast the label to a string since it is a TranslatableMarkup object.
    return (string) $this->pluginDefinition['title'];
  }

  /**
   * {@inheritDoc}
   */
  public function isActive(): bool {
    // Active when every declared operation type has a usable provider.
    foreach ($this->getOperationTypes() as $operation_type) {
      if (!$this->providerManager->hasProvidersForOperationType($operation_type)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Returns the AI operation types the explorer calls.
   *
   * @return string[]
   *   Operation type IDs, from the plugin attribute.
   */
  public function getOperationTypes(): array {
    return $this->pluginDefinition['operation_types'] ?? [];
  }

  /**
   * Returns what the explorers list says is behind this explorer.
   *
   * @return string|null
   *   A short text, or NULL to list the providers of its operation types.
   */
  public function getHubSummary(): ?string {
    return NULL;
  }

  /**
   * {@inheritDoc}
   */
  public function hasAccess(AccountInterface $account): bool {
    if ($account->hasPermission('access ai prompt')) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * {@inheritDoc}
   */
  public function getAjaxResponseId(): string {
    return '::ajaxResponse';
  }

  /**
   * Builds the shared explorer layout.
   *
   * Explorers put their inputs in $form['setup'], the run button in
   * $form['setup']['actions'] and page actions in $form['intro']['actions'].
   * The results region gets the given ID, so the run button can replace it.
   * Form values stay flat: none of these containers set #tree.
   *
   * @param array $form
   *   The form.
   * @param string $results_id
   *   The HTML ID of the results region.
   *
   * @return array
   *   The form with the intro, setup and results regions.
   */
  protected function buildLayout(array $form, string $results_id): array {
    $form['#theme'] = 'ai_api_explorer_form';
    $form['#aie_explorer'] = $this->getPluginId();
    $form['#attached']['library'][] = 'ai_api_explorer/explorer_ui';
    // The explorer's own styles and scripts: the library named after the
    // plugin ID without its _generator or _explorer suffix. An explorer
    // without one loses nothing: the asset resolver skips unknown libraries.
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.' . preg_replace('/_(generator|explorer)$/', '', $this->getPluginId());
    $form['intro'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-intro']],
      'text' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->getDescription(),
        '#attributes' => ['class' => ['aie-intro__text']],
      ],
      'actions' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-intro__actions']],
        'copy_php' => [
          '#type' => 'html_tag',
          '#tag' => 'button',
          '#value' => Markup::create(ExplorerUi::icon('code', 16) . Html::escape((string) $this->t('Copy PHP'))),
          '#attributes' => [
            'type' => 'button',
            'class' => ['aie-btn'],
            'data-aie-copy-latest' => '',
            'title' => (string) $this->t('Copy the PHP of the newest run'),
          ],
          '#weight' => 100,
        ],
      ],
    ];
    if ($this->supportsImportExport()) {
      $form['intro']['actions']['import'] = $this->importButton() + ['#weight' => 10];
      $form['aie_import_dialog'] = $this->buildImportDialog($this->importIntro());
    }
    $form['setup'] = [
      '#theme' => 'ai_api_explorer_panel',
      '#attributes' => ['aria-label' => (string) $this->t('Set up')],
      'actions' => [
        '#type' => 'actions',
        '#weight' => 1000,
      ],
    ];
    $form['results'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => $results_id,
        'class' => ['aie-results'],
      ],
    ];
    return $form;
  }

  /**
   * Builds the button that runs the explorer.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The button label.
   * @param string $results_id
   *   The HTML ID of the results region the response replaces.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $running_label
   *   What the running card says while the request is in flight.
   *
   * @return array
   *   The submit button.
   */
  protected function runButton(string|TranslatableMarkup $label, string $results_id, string|TranslatableMarkup|null $running_label = NULL): array {
    return [
      '#type' => 'submit',
      '#value' => $label,
      '#button_type' => 'primary',
      '#name' => 'aie_run',
      '#ajax' => [
        'callback' => $this->getAjaxResponseId(),
        'wrapper' => $results_id,
        'progress' => ['type' => 'none'],
      ],
      '#attributes' => [
        'data-aie-run-submit' => '',
        'data-aie-run-label' => (string) ($running_label ?? $this->t('Running…')),
      ],
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->isClearRequest($form_state)) {
      $this->runManager()->clear($this->getPluginId(), $form_state);
      $form_state->setRebuild();
    }
    if ($this->supportsImportExport() && $this->isImportRequest($form_state)) {
      $this->importRun($form_state);
    }
    $uuid = $this->supportsArchiveExport() ? $this->archiveExportRequest($form_state) : NULL;
    if ($uuid !== NULL) {
      $this->exportArchiveResponse($form_state, $uuid);
    }
  }

  /**
   * Returns the run manager.
   */
  protected function runManager(): ExplorerRunManager {
    if (!$this->runManager) {
      throw new \LogicException('Create explorers with the plugin.manager.ai_api_explorer service.');
    }
    return $this->runManager;
  }

  /**
   * Whether the run button was pressed.
   *
   * An Export is never a run, even when the form took the run button for it
   * because it could not find the Export that was pressed.
   */
  protected function isRunRequest(FormStateInterface $form_state): bool {
    if (($form_state->getTriggeringElement()['#name'] ?? '') !== 'aie_run') {
      return FALSE;
    }
    return !$this->supportsArchiveExport() || $this->archiveExportRequest($form_state) === NULL;
  }

  /**
   * Whether the Clear button of the results was pressed.
   */
  protected function isClearRequest(FormStateInterface $form_state): bool {
    return ($form_state->getTriggeringElement()['#name'] ?? '') === 'aie_clear';
  }

  /**
   * Runs an operation and keeps the result as a run.
   *
   * Call it from submitForm(), not from the AJAX callback, so a run kept in
   * the form state while history is off survives the rebuild.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $values
   *   Run field values known before the call: label, provider, model, input,
   *   source and files. Input files go in files here, so a failed run keeps
   *   them for Edit and Retry too.
   * @param callable $operation
   *   Gets the run and returns an array with any of output, usage, files
   *   (file entities), provider, model and label. Exceptions mark the run
   *   as failed with their message.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface
   *   The finished run.
   */
  protected function executeRun(FormStateInterface $form_state, array $values, callable $operation): ExplorerRunInterface {
    $run = $this->runManager()->create($this->getPluginId(), $values);
    $start = hrtime(TRUE);
    try {
      $result = $operation($run) ?? [];
      foreach (['output', 'usage', 'provider', 'model', 'label'] as $key) {
        if (isset($result[$key])) {
          $run->set($key, $result[$key]);
        }
      }
      // Results come first, so recent files list them before the inputs.
      if (!empty($result['files'])) {
        $files = array_map(fn ($file) => ['target_id' => $file->id()], array_values($result['files']));
        $run->set('files', array_merge($files, $run->get('files')->getValue()));
      }
      $run->setStatus(ExplorerRunStatus::Success);
    }
    catch (\Throwable $exception) {
      $run->setStatus(ExplorerRunStatus::Error);
      $run->set('error', $exception->getMessage() ?: get_class($exception));
    }
    $run->set('duration', (int) round((hrtime(TRUE) - $start) / 1000000));
    $form_state->setRebuild();
    $this->runManager()->record($run, $form_state);
    return $run;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['moveRunFormActions'];
  }

  /**
   * Returns the input to fill the form with.
   *
   * An imported file wins over the ?run= query parameter, as the import
   * happens while the form is open and rebuilds it.
   *
   * @param \Drupal\Core\Form\FormStateInterface|null $form_state
   *   The form state, to pick up an imported run. Explorers without an
   *   import leave it out.
   *
   * @return array
   *   The stored input, or an empty array.
   */
  protected function getEditedRunInput(?FormStateInterface $form_state = NULL): array {
    $imported = $form_state?->get(self::IMPORT_KEY);
    if (is_array($imported) && $imported) {
      return $imported;
    }
    $uuid = (string) $this->getRequest()->query->get('run', '');
    $run = $uuid !== '' ? $this->runManager()->loadOwnRun($uuid, $this->getPluginId()) : NULL;
    return $run ? $run->getInput() : [];
  }

  /**
   * Returns the run and file picked with "Use as source", if valid.
   *
   * Reads the ?source= run UUID and ?file= file ID query parameters. The
   * run must be the current user's and the file one of its files.
   *
   * @return array|null
   *   An array with the run and the file, or NULL.
   */
  protected function getSourceFromRequest(): ?array {
    $query = $this->getRequest()->query;
    $uuid = (string) $query->get('source', '');
    $fid = (int) $query->get('file', 0);
    $run = $uuid !== '' ? $this->runManager()->loadOwnRun($uuid) : NULL;
    if (!$run || !$fid) {
      return NULL;
    }
    foreach ($run->getFiles() as $file) {
      if ((int) $file->id() === $fid) {
        return ['run' => $run, 'file' => $file];
      }
    }
    return NULL;
  }

  /**
   * Builds a "Use as source" link that opens a file in another explorer.
   *
   * @param string $explorer
   *   The plugin ID of the explorer to open.
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run the file belongs to. An unsaved run, kept in the form state
   *   while history is off, passes only the file, and the runs stay apart.
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   The link text.
   *
   * @return array
   *   The render array.
   */
  protected function useAsSourceLink(string $explorer, ExplorerRunInterface $run, FileInterface $file, string|TranslatableMarkup|null $label = NULL): array {
    $query = $run->isNew() ? ['file' => $file->id()] : ['source' => $run->uuid(), 'file' => $file->id()];
    return [
      '#type' => 'link',
      '#title' => Markup::create(ExplorerUi::icon('link', 14) . '<span class="aie-btn__label">' . Html::escape((string) ($label ?? $this->t('Use as source'))) . '</span>'),
      '#url' => Url::fromRoute('ai_api_explorer.form.' . $explorer, [], [
        'query' => $query,
      ]),
      '#attributes' => ['class' => ['aie-btn', 'aie-btn--sm']],
    ];
  }

  /**
   * Returns a file of a run by its ID.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   * @param int $fid
   *   The file ID.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file, or NULL when the run does not have it.
   */
  protected function runFile(ExplorerRunInterface $run, int $fid): ?FileInterface {
    if (!$fid) {
      return NULL;
    }
    foreach ($run->getFiles() as $file) {
      if ((int) $file->id() === $fid) {
        return $file;
      }
    }
    return NULL;
  }

  /**
   * Returns the file storage.
   *
   * The base class does not declare $entityTypeManager: explorers declare it
   * themselves, typed or not, and PHP does not allow a subclass to redeclare
   * a typed property with another type. So the storage comes from the run
   * manager, which the plugin manager sets on every explorer.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The storage.
   */
  protected function fileStorage(): EntityStorageInterface {
    return $this->runManager()->fileStorage();
  }

  /**
   * Returns the results region for the AJAX response, with any errors.
   *
   * @param array $form
   *   The rebuilt form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The results region.
   */
  protected function resultsResponse(array &$form, FormStateInterface $form_state): array {
    $results = $form['results'];
    if ($form_state->hasAnyErrors() && !isset($results['messages'])) {
      $results['messages'] = [
        '#type' => 'status_messages',
        '#weight' => -100,
      ];
    }
    return $results;
  }

}
