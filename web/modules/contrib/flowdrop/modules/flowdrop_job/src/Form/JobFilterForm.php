<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_ui_components\Form\Trait\ExposedFilterFormTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filter form for the job admin list.
 *
 * @internal
 */
class JobFilterForm extends FormBase {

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
    return 'flowdrop_job_filter_form';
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

    $nodeTypes = $this->entityTypeManager
      ->getStorage('flowdrop_node_type')
      ->loadMultiple();
    $nodeTypeOptions = ['' => $this->t('- Any node type -')];
    foreach ($nodeTypes as $nodeType) {
      $nodeTypeOptions[$nodeType->id()] = $nodeType->label();
    }
    asort($nodeTypeOptions);

    return $this->buildExposedFilterForm($form, [
      'status' => [
        '#type' => 'select',
        '#title' => $this->t('Status'),
        '#options' => ['' => $this->t('- Any status -')] + JobStatus::allowedValues(),
        '#default_value' => $request->query->get('status', ''),
      ],
      'node_type' => [
        '#type' => 'select',
        '#title' => $this->t('Node type'),
        '#options' => $nodeTypeOptions,
        '#default_value' => $request->query->get('node_type', ''),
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
    ], Url::fromRoute('entity.flowdrop_job.collection'));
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
