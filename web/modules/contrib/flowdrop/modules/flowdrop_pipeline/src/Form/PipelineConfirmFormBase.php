<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;

/**
 * Shared plumbing for pipeline operation confirmation forms.
 *
 * The generate-jobs, clear-jobs and re-run operations mutate state, so they
 * are forms (GET shows the confirmation, the actual work happens on the
 * token-protected POST) rather than plain controller links.
 *
 * @internal
 */
abstract class PipelineConfirmFormBase extends ConfirmFormBase {

  /**
   * The pipeline the operation acts on.
   */
  protected FlowDropPipelineInterface $pipeline;

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface|null $flowdrop_pipeline
   *   The pipeline from the route, upcast by the param converter.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?FlowDropPipelineInterface $flowdrop_pipeline = NULL): array {
    if ($flowdrop_pipeline === NULL) {
      throw new \InvalidArgumentException('A pipeline is required.');
    }
    $this->pipeline = $flowdrop_pipeline;
    /** @var array<string, mixed> $build */
    $build = parent::buildForm($form, $form_state);
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('flowdrop.pipeline.view', [
      'flowdrop_pipeline' => $this->pipeline->id(),
    ]);
  }

  /**
   * Sends the user back to the pipeline view after the operation.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param int|string|null $pipelineId
   *   The pipeline to land on; defaults to the acted-on pipeline.
   */
  protected function redirectToPipeline(FormStateInterface $form_state, int|string|NULL $pipelineId = NULL): void {
    $form_state->setRedirect('flowdrop.pipeline.view', [
      'flowdrop_pipeline' => $pipelineId ?? $this->pipeline->id(),
    ]);
  }

}
