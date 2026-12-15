<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_ui_components\Form\Trait\ExposedFilterFormTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filter form for the pipeline admin list.
 *
 * Submitted via GET so filter state is persisted in the URL and survives
 * page refreshes and bookmarking without server-side session state.
 *
 * @internal
 */
class PipelineFilterForm extends FormBase {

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
    return 'flowdrop_pipeline_filter_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param bool $hide_workflow
   *   Whether to hide the Workflow filter (per-workflow pipelines page).
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state, bool $hide_workflow = FALSE): array {
    $request = $this->getRequest();

    // Submit back to the current page so the form works on both the global
    // list and the per-workflow list (which keeps its {flowdrop_workflow}
    // path parameter).
    $route_match = $this->getRouteMatch();
    // A form built on a page always has a resolved route.
    $current_url = Url::fromRoute(
      (string) $route_match->getRouteName(),
      $route_match->getRawParameters()->all(),
    );

    $filters = [];

    // The Workflow filter is hidden when the list is already scoped to one
    // workflow (the per-workflow pipelines page).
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

    $filters['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Status'),
      '#options' => ['' => $this->t('- Any status -')] + PipelineStatus::allowedValues(),
      '#default_value' => $request->query->get('status', ''),
    ];

    $filters['date_from'] = [
      '#type' => 'date',
      '#title' => $this->t('Created from'),
      '#default_value' => $request->query->get('date_from', ''),
    ];

    $filters['date_to'] = [
      '#type' => 'date',
      '#title' => $this->t('Created to'),
      '#default_value' => $request->query->get('date_to', ''),
    ];

    return $this->buildExposedFilterForm($form, $filters, $current_url);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // GET forms redirect automatically via the browser — no server-side
    // redirect needed.
  }

}
