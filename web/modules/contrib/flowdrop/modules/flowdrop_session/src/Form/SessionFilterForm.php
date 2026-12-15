<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_ui_components\Form\Trait\ExposedFilterFormTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filter form for the session admin list.
 *
 * @internal
 */
class SessionFilterForm extends FormBase {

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
    return 'flowdrop_session_filter_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   * @param bool $hide_workflow
   *   Whether to hide the Workflow filter (per-workflow sessions page).
   *
   * @return array<string, mixed>
   *   The form structure.
   */
  public function buildForm(array $form, FormStateInterface $form_state, bool $hide_workflow = FALSE): array {
    $request = $this->getRequest();

    // Submit back to the current page so the form works on both the global
    // list and the per-workflow list (which keeps its {flowdrop_workflow}
    // path parameter).
    $route_match = $this->getRouteMatch();
    $current_url = Url::fromRoute(
      (string) $route_match->getRouteName(),
      $route_match->getRawParameters()->all(),
    );

    $filters = [];
    if (!$hide_workflow) {
      $workflows = $this->entityTypeManager
        ->getStorage('flowdrop_workflow')
        ->loadByProperties(['status' => TRUE]);
      $workflowOptions = ['' => $this->t('- Any workflow -')];
      foreach ($workflows as $workflow) {
        $workflowOptions[$workflow->id()] = $workflow->label();
      }
      $filters['workflow'] = [
        '#type' => 'select',
        '#title' => $this->t('Workflow'),
        '#options' => $workflowOptions,
        '#default_value' => $request->query->get('workflow', ''),
      ];
    }

    return $this->buildExposedFilterForm($form, $filters + [
      'status' => [
        '#type' => 'select',
        '#title' => $this->t('Status'),
        '#options' => ['' => $this->t('- Any status -')] + SessionStatus::allowedValues(),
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
    ], $current_url);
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
