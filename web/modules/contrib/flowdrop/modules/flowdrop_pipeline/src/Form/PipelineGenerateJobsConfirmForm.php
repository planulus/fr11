<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms generating jobs for a pipeline.
 *
 * @internal
 */
final class PipelineGenerateJobsConfirmForm extends PipelineConfirmFormBase {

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
    return 'flowdrop_pipeline_generate_jobs_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Generate jobs for pipeline %label?', [
      '%label' => $this->pipeline->label() ?? '',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('One job is created per workflow node. A pipeline that already has jobs is left untouched — clear its jobs first to regenerate.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Generate jobs');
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

    $existingJobs = $this->pipeline->getJobs();
    if (!empty($existingJobs)) {
      $this->messenger()->addWarning($this->t('Pipeline already has @count jobs. Clear existing jobs first if you want to regenerate them.', [
        '@count' => count($existingJobs),
      ]));
      return;
    }

    try {
      $createdJobs = $this->jobGenerationService->generateJobs($this->pipeline);

      $this->messenger()->addStatus($this->t('Successfully generated @count jobs for pipeline %label.', [
        '@count' => count($createdJobs),
        '%label' => $this->pipeline->label() ?? '',
      ]));

      if (count($createdJobs) > 0) {
        $jobLabels = array_map(static fn ($job) => $job->label(), array_slice($createdJobs, 0, 5));
        $jobList = implode(', ', $jobLabels);
        if (count($createdJobs) > 5) {
          $jobList .= ' ' . $this->t('and @more more', ['@more' => count($createdJobs) - 5]);
        }
        $this->messenger()->addStatus($this->t('Created jobs: @jobs', [
          '@jobs' => $jobList,
        ]));
      }
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Failed to generate jobs: @message', [
        '@message' => $e->getMessage(),
      ]));
      $this->logger('flowdrop_pipeline')->error('Job generation failed for pipeline @id: @message', [
        '@id' => $this->pipeline->id(),
        '@message' => $e->getMessage(),
      ]);
    }
  }

}
