<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_ui_components\Form\Trait\ExposedFilterFormTrait;

/**
 * Filter form for the workflow admin list.
 *
 * @internal
 */
class WorkflowFilterForm extends FormBase {

  use ExposedFilterFormTrait;

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_workflow_filter_form';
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
    $request = $this->getRequest();

    return $this->buildExposedFilterForm($form, [
      'search' => [
        '#type' => 'textfield',
        '#title' => $this->t('Name'),
        '#size' => 24,
        '#default_value' => $request->query->get('search', ''),
        '#attributes' => ['placeholder' => $this->t('Label, ID or description…')],
      ],
      'status' => [
        '#type' => 'select',
        '#title' => $this->t('Status'),
        '#options' => [
          '' => $this->t('- Any status -'),
          'enabled' => $this->t('Enabled'),
          'disabled' => $this->t('Disabled'),
        ],
        '#default_value' => $request->query->get('status', ''),
      ],
    ], Url::fromRoute('entity.flowdrop_workflow.collection'));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

}
