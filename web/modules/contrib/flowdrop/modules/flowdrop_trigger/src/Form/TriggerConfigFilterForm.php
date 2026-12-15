<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_ui_components\Form\Trait\ExposedFilterFormTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filter form for the trigger config admin list.
 *
 * @internal
 */
class TriggerConfigFilterForm extends FormBase {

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
    return 'flowdrop_trigger_config_filter_form';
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

    return $this->buildExposedFilterForm($form, [
      'search' => [
        '#type' => 'textfield',
        '#title' => $this->t('Name'),
        '#size' => 24,
        '#default_value' => $request->query->get('search', ''),
        '#attributes' => ['placeholder' => $this->t('Label, ID or event…')],
      ],
      'workflow' => [
        '#type' => 'select',
        '#title' => $this->t('Workflow'),
        '#options' => $workflowOptions,
        '#default_value' => $request->query->get('workflow', ''),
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
    ], Url::fromRoute('entity.flowdrop_trigger_config.collection'));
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
