<?php

declare(strict_types=1);

namespace Drupal\flowdrop_stategraph\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_ui_components\Form\Trait\ExposedFilterFormTrait;

/**
 * Filter form for the checkpoint admin list.
 *
 * @internal
 */
final class CheckpointFilterForm extends FormBase {

  use ExposedFilterFormTrait;

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_stategraph_checkpoint_filter_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    return $this->buildExposedFilterForm($form, [
      'thread' => [
        '#type' => 'textfield',
        '#title' => $this->t('Thread'),
        '#size' => 32,
        '#default_value' => $this->getRequest()->query->get('thread', ''),
        '#attributes' => ['placeholder' => $this->t('Thread ID')],
      ],
    ], Url::fromRoute('flowdrop_stategraph.checkpoints'));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

}
