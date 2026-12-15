<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Form;

use Drupal\Core\Entity\BundleEntityFormBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineType;

/**
 * Form handler for flowdrop pipeline type forms.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropPipelineTypeForm extends BundleEntityFormBase {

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
  public function form(array $form, FormStateInterface $form_state): array {
    /** @var array<string, mixed> $form */
    $form = parent::form($form, $form_state);

    if ($this->operation === 'edit') {
      $form['#title'] = $this->t('Edit %label flowdrop pipeline type', ['%label' => $this->entity->label() ?? '']);
    }

    $form['label'] = [
      '#title' => $this->t('Label'),
      '#type' => 'textfield',
      '#default_value' => $this->entity->label(),
      '#description' => $this->t('The human-readable name of this flowdrop pipeline type.'),
      '#required' => TRUE,
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $this->entity->id(),
      '#maxlength' => EntityTypeInterface::BUNDLE_MAX_LENGTH,
      '#machine_name' => [
        'exists' => [FlowDropPipelineType::class, 'load'],
        'source' => ['label'],
      ],
      '#description' => $this->t('A unique machine-readable name for this flowdrop pipeline type. It must only contain lowercase letters, numbers, and underscores.'),
    ];

    /** @var array<string, mixed> $form */
    $form = $this->protectBundleIdElement($form);
    return $form;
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
   *   The actions render array.
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    /** @var array<string, mixed> $actions */
    $actions = parent::actions($form, $form_state);
    if (is_array($actions['submit'] ?? NULL)) {
      $actions['submit']['#value'] = $this->t('Save flowdrop pipeline type');
    }
    if (is_array($actions['delete'] ?? NULL)) {
      $actions['delete']['#value'] = $this->t('Delete flowdrop pipeline type');
    }
    return $actions;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);

    $message_args = ['%label' => $this->entity->label() ?? ''];
    $this->messenger()->addStatus(
      match($result) {
        SAVED_NEW => $this->t('The flowdrop pipeline type %label has been added.', $message_args),
        default => $this->t('The flowdrop pipeline type %label has been updated.', $message_args),
      }
    );
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));

    return $result;
  }

}
