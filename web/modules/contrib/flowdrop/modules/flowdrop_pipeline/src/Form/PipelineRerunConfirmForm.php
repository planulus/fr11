<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Service\PipelineRerunService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms re-running a pipeline with its original input data.
 *
 * Creates a new pipeline for the same workflow, seeded with the input data
 * from the source pipeline. Only pipelines in a terminal state (completed,
 * failed, or cancelled) can be re-run — the source run itself is never
 * resurrected.
 *
 * @internal
 */
final class PipelineRerunConfirmForm extends PipelineConfirmFormBase {

  public function __construct(
    protected PipelineRerunService $rerunService,
    protected QueueFactory $queueFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(PipelineRerunService::class),
      $container->get('queue'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_pipeline_rerun_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Re-run pipeline %label?', [
      '%label' => $this->pipeline->label() ?? '',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('A new pipeline is created for the same workflow, seeded with the original input data of this run, and queued for execution immediately.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Re-run');
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->redirectToPipeline($form_state);

    if (!in_array($this->pipeline->getStatus(), PipelineStatus::terminalStatuses(), TRUE)) {
      $this->messenger()->addWarning($this->t('Pipeline %label cannot be re-run because it is still active (status: @status).', [
        '%label' => $this->pipeline->label() ?? '',
        '@status' => $this->pipeline->getStatus(),
      ]));
      return;
    }

    try {
      $newPipeline = $this->rerunService->createRerun($this->pipeline);

      $newPipeline->markAsStarted();
      $newPipeline->save();

      $this->queueFactory->get('flowdrop_runtime_pipeline_execution')->createItem([
        'pipeline_id' => $newPipeline->id(),
        'action' => 'execute',
        'timestamp' => time(),
      ]);

      $this->logger('flowdrop_pipeline')->info('Pipeline @new_id created as re-run of @source_id (workflow @workflow_id).', [
        '@new_id' => $newPipeline->id(),
        '@source_id' => $this->pipeline->id(),
        '@workflow_id' => $newPipeline->getWorkflowId(),
      ]);

      $this->messenger()->addStatus($this->t('Re-run queued as pipeline %label.', [
        '%label' => $newPipeline->label() ?? '',
      ]));

      $this->redirectToPipeline($form_state, $newPipeline->id());
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Failed to re-run pipeline %label: @message', [
        '%label' => $this->pipeline->label() ?? '',
        '@message' => $e->getMessage(),
      ]));
      $this->logger('flowdrop_pipeline')->error('Re-run failed for pipeline @id: @message', [
        '@id' => $this->pipeline->id(),
        '@message' => $e->getMessage(),
      ]);
    }
  }

}
