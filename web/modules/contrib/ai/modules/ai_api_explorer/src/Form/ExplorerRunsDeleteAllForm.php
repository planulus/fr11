<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ai_api_explorer\ExplorerRunManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms deleting every stored explorer run.
 */
final class ExplorerRunsDeleteAllForm extends ConfirmFormBase {

  public function __construct(protected ExplorerRunManager $runManager) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('ai_api_explorer.run_manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_api_explorer_runs_delete_all';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete all stored explorer runs?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->formatPlural($this->runManager->countAll(), 'This deletes 1 run and its files, for every user. This cannot be undone.', 'This deletes @count runs and their files, for every user. This cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete all runs');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('ai_api_explorer.settings');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $deleted = $this->runManager->deleteAll();
    $this->messenger()->addStatus($this->formatPlural($deleted, 'Deleted 1 run.', 'Deleted @count runs.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
