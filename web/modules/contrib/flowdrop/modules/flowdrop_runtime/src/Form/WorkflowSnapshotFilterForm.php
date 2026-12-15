<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop\Utility\RunPresenter;
use Drupal\flowdrop_ui_components\Form\Trait\ExposedFilterFormTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filter form for the workflow snapshot admin list.
 *
 * @internal
 */
class WorkflowSnapshotFilterForm extends FormBase {

  use ExposedFilterFormTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_workflow_snapshot_filter_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array<string, mixed>
   *   The form structure.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $request = $this->getRequest();

    $workflows = $this->entityTypeManager
      ->getStorage('flowdrop_workflow')
      ->loadMultiple();
    $workflowOptions = ['' => $this->t('- Any workflow -')];
    foreach ($workflows as $workflow) {
      $workflowOptions[$workflow->id()] = $workflow->label();
    }

    // The statuses a snapshot is stored with, labelled as the chips are.
    $statusOptions = [];
    foreach ([
      WorkflowSnapshot::STATUS_PENDING,
      WorkflowSnapshot::STATUS_RUNNING,
      WorkflowSnapshot::STATUS_PAUSED,
      WorkflowSnapshot::STATUS_COMPLETED,
      WorkflowSnapshot::STATUS_FAILED,
      WorkflowSnapshot::STATUS_CANCELLED,
      WorkflowSnapshot::STATUS_INTERRUPTED,
    ] as $status) {
      $statusOptions[$status] = RunPresenter::statusLabel($status);
    }

    return $this->buildExposedFilterForm($form, [
      'workflow' => [
        '#type' => 'select',
        '#title' => $this->t('Workflow'),
        '#options' => $workflowOptions,
        // `workflow_id` is read until 3.0 so old links keep working.
        '#default_value' => $request->query->get('workflow', $request->query->get('workflow_id', '')),
      ],
      'status' => [
        '#type' => 'select',
        '#title' => $this->t('Status'),
        '#options' => ['' => $this->t('- Any status -')] + $statusOptions,
        '#default_value' => $request->query->get('status', ''),
      ],
      'date_from' => [
        '#type' => 'date',
        '#title' => $this->t('Created from'),
        '#default_value' => $request->query->get('date_from', ''),
      ],
      'date_to' => [
        '#type' => 'date',
        '#title' => $this->t('Created to'),
        '#default_value' => $request->query->get('date_to', ''),
      ],
    ], Url::fromRoute('entity.flowdrop_workflow_snapshot.collection'));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

}
