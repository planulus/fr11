<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms clearing all jobs from a pipeline.
 *
 * @internal
 */
final class PipelineClearJobsConfirmForm extends PipelineConfirmFormBase {

  public function __construct(
    protected JobGenerationService $jobGenerationService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flowdrop_pipeline.job_generation'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_pipeline_clear_jobs_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Clear all jobs from pipeline %label?', [
      '%label' => $this->pipeline->label() ?? '',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('All @count jobs and their recorded results are permanently deleted. This action cannot be undone.', [
      '@count' => count($this->pipeline->getJobs()),
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Clear jobs');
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

    try {
      $count = $this->jobGenerationService->clearJobs($this->pipeline);

      if ($count > 0) {
        $this->messenger()->addStatus($this->t('Successfully cleared @count jobs from pipeline %label.', [
          '@count' => $count,
          '%label' => $this->pipeline->label() ?? '',
        ]));
      }
      else {
        $this->messenger()->addWarning($this->t('No jobs found to clear for pipeline %label.', [
          '%label' => $this->pipeline->label() ?? '',
        ]));
      }
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Failed to clear jobs: @message', [
        '@message' => $e->getMessage(),
      ]));
      $this->logger('flowdrop_pipeline')->error('Job clearing failed for pipeline @id: @message', [
        '@id' => $this->pipeline->id(),
        '@message' => $e->getMessage(),
      ]);
    }
  }

}
