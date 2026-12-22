<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\ai_api_explorer\ExplorerRunManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings of the AI API Explorers: the run history.
 */
final class ExplorerSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected ExplorerRunManager $runManager,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('ai_api_explorer.run_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_api_explorer_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['ai_api_explorer.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['history'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Run history'),
      '#tree' => TRUE,
    ];
    $form['history']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Keep a history of explorer runs'),
      '#description' => $this->t('Each user sees only their own runs: the input, the settings, the output and its files. When this is off, explorers keep runs until the page is left, and runs already stored stay until they are deleted.'),
      '#config_target' => 'ai_api_explorer.settings:history.enabled',
    ];
    $form['history']['max_runs'] = [
      '#type' => 'number',
      '#title' => $this->t('Runs kept per explorer per user'),
      '#description' => $this->t('Older runs are deleted when a new one is stored. 0 keeps them all.'),
      '#min' => 0,
      '#config_target' => 'ai_api_explorer.settings:history.max_runs',
      '#states' => ['visible' => [':input[name="history[enabled]"]' => ['checked' => TRUE]]],
    ];
    $form['history']['max_age'] = [
      '#type' => 'number',
      '#title' => $this->t('Delete runs older than'),
      '#field_suffix' => $this->t('days'),
      '#description' => $this->t('Cron deletes older runs and their files. 0 keeps them until they are deleted.'),
      '#min' => 0,
      '#config_target' => 'ai_api_explorer.settings:history.max_age',
      '#states' => ['visible' => [':input[name="history[enabled]"]' => ['checked' => TRUE]]],
    ];
    if (!$this->runManager->usesPrivateFiles()) {
      $form['history']['files_warning'] = [
        '#theme' => 'status_messages',
        '#message_list' => [
          'warning' => [
            $this->t('The private file system is not set up, so files of explorer runs are stored in the temporary directory. The server may empty it, and runs then lose their files. <a href=":url">Set up the private file system</a> to keep them.', [
              ':url' => 'https://www.drupal.org/docs/8/core/modules/file/overview#private-file-system',
            ]),
          ],
        ],
        '#status_headings' => ['warning' => $this->t('Warning message')],
      ];
    }

    $count = $this->runManager->countAll();
    $form['stored'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Stored runs'),
    ];
    $form['stored']['count'] = [
      '#type' => 'item',
      '#markup' => $this->formatPlural($count, 'There is 1 stored run.', 'There are @count stored runs.'),
    ];
    $form['stored']['delete_all'] = [
      '#type' => 'link',
      '#title' => $this->t('Delete all stored runs'),
      '#url' => Url::fromRoute('ai_api_explorer.runs_delete_all'),
      '#attributes' => ['class' => ['button', 'button--danger']],
      '#access' => $count > 0,
    ];

    return parent::buildForm($form, $form_state);
  }

}
