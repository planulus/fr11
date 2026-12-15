<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableRedirectResponse;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityListBuilderInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\flowdrop\Utility\RunPresenter;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\FlowDropPipelineListBuilder;
use Drupal\flowdrop_pipeline\Service\RunTimelineBuilder;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Controller for pipeline operations.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PipelineController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DateFormatterInterface $dateFormat,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Title callback for the pipeline page: the workflow's label.
   *
   * The pipeline's own label is a UTC timestamp (the page shows it in the
   * header); the workflow is what a reader wants to know about a run. The
   * workflow's label is shown only to a viewer who may view the workflow;
   * anyone else gets "Pipeline <id>". The title is a render array so the
   * access check's cacheability travels with it.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $flowdrop_pipeline
   *   The pipeline entity.
   *
   * @return array<mixed>
   *   The title as a render array: the workflow label; "Pipeline <id>" when
   *   the viewer may not view the workflow; the pipeline's label when it has
   *   no workflow.
   */
  public function viewTitle(FlowDropPipelineInterface $flowdrop_pipeline): array {
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheableDependency($flowdrop_pipeline);
    $workflow = $flowdrop_pipeline->getWorkflow();
    $label = RunPresenter::workflowLabel($workflow, $cacheability);
    $fallback = $workflow === NULL
      ? (string) $flowdrop_pipeline->label()
      : (string) $this->t('Pipeline @id', ['@id' => $flowdrop_pipeline->id() ?? '']);
    $title = ['#plain_text' => $label ?? $fallback];
    $cacheability->applyTo($title);
    return $title;
  }

  /**
   * Sends the old per-pipeline jobs page to the pipeline page's timeline.
   *
   * The pipeline page lists every job in its timeline; the Generate/Clear
   * jobs operations live on the Pipelines list.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $flowdrop_pipeline
   *   The pipeline entity.
   *
   * @return \Drupal\Core\Cache\CacheableRedirectResponse
   *   A permanent redirect to the pipeline page's timeline.
   */
  public function jobsRedirect(FlowDropPipelineInterface $flowdrop_pipeline): CacheableRedirectResponse {
    $url = $flowdrop_pipeline->toUrl('canonical')
      ->setOption('fragment', RunTimelineBuilder::TIMELINE_FRAGMENT)
      ->toString(TRUE);
    $response = new CacheableRedirectResponse($url->getGeneratedUrl(), 301);
    $response->addCacheableDependency($url);
    $response->addCacheableDependency($flowdrop_pipeline);
    return $response;
  }

  /**
   * List jobs for a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $flowdrop_pipeline
   *   The pipeline entity.
   *
   * @return array<string, mixed>
   *   The render array for the jobs list.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. The
   *   pipeline page lists every job in its timeline.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592464
   */
  public function listJobs(FlowDropPipelineInterface $flowdrop_pipeline): array {
    @trigger_error('PipelineController::listJobs() is deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. The pipeline page lists every job in its timeline. See https://www.drupal.org/project/flowdrop/issues/3592464', E_USER_DEPRECATED);
    $build = [];

    // Get all jobs for this pipeline.
    $jobs = $flowdrop_pipeline->getJobs();

    if (empty($jobs)) {
      $build['empty'] = [
        '#type' => 'markup',
        '#markup' => '<p>' . $this->t('No jobs found for this pipeline.') . '</p>',
      ];

      $build['generate_link'] = [
        '#type' => 'link',
        '#title' => $this->t('Generate Jobs'),
        '#url' => Url::fromRoute('flowdrop.pipeline.generate_jobs', [
          'flowdrop_pipeline' => $flowdrop_pipeline->id(),
        ]),
        '#attributes' => [
          'class' => ['button', 'button--primary'],
        ],
      ];

      return $build;
    }

    // Action buttons.
    $build['actions'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['action-links']],
      '#weight' => -10,
    ];

    // Confirmation (and the actual mutation) happens on the clear-jobs
    // confirm form, so the link needs no onclick guard. The former
    // "Regenerate Jobs" button was a mislabeled duplicate of this link —
    // it only ever cleared.
    $build['actions']['clear'] = [
      '#type' => 'link',
      '#title' => $this->t('Clear Jobs'),
      '#url' => Url::fromRoute('flowdrop.pipeline.clear_jobs', [
        'flowdrop_pipeline' => $flowdrop_pipeline->id(),
      ]),
      '#attributes' => [
        'class' => ['button'],
      ],
    ];

    // Jobs table.
    $header = [
      $this->t('Label'),
      $this->t('Node ID'),
      $this->t('Status'),
      $this->t('Priority'),
      $this->t('Dependencies'),
      $this->t('Started'),
      $this->t('Completed'),
      $this->t('Operations'),
    ];

    $rows = [];
    foreach ($jobs as $job) {
      $dependent_jobs = $job->getDependentJobs();
      $dependencies_str = !empty($dependent_jobs) ?
        implode(', ', array_map(fn($dep_job) => $dep_job->label(), $dependent_jobs)) :
        $this->t('None');

      $operations = [];

      // View link.
      $operations['view'] = [
        'title' => $this->t('View'),
        'url' => $job->toUrl('canonical'),
      ];

      // Edit link.
      if ($job->access('update')) {
        $operations['edit'] = [
          'title' => $this->t('Edit'),
          'url' => $job->toUrl('edit-form'),
        ];
      }

      // Delete link.
      if ($job->access('delete')) {
        $operations['delete'] = [
          'title' => $this->t('Delete'),
          'url' => $job->toUrl('delete-form'),
        ];
      }

      $rows[] = [
        $job->toLink($job->label()),
        $job->getNodeId(),
        $job->getStatus(),
        $job->getPriority(),
        $dependencies_str,
        $job->getStarted() ? $this->dateFormat->format($job->getStarted(), 'short') : '-',
        $job->getCompleted() ? $this->dateFormat->format($job->getCompleted(), 'short') : '-',
        [
          'data' => [
            '#type' => 'operations',
            '#links' => $operations,
          ],
        ],
      ];
    }

    $build['jobs_table'] = [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No jobs found.'),
      '#cache' => [
        'tags' => ['flowdrop_job_list'],
      ],
    ];

    // Summary information.
    $job_counts = $flowdrop_pipeline->calculateJobCounts();
    $build['summary'] = [
      '#type' => 'details',
      '#title' => $this->t('Job Summary'),
      '#open' => TRUE,
      '#weight' => 10,
    ];

    $summary_data = [
      $this->t('Total Jobs')->render() => $job_counts['total'] ?? 0,
      $this->t('Pending')->render() => $job_counts[JobStatus::Pending->value] ?? 0,
      $this->t('Running')->render() => $job_counts[JobStatus::Running->value] ?? 0,
      $this->t('Completed')->render() => $job_counts[JobStatus::Completed->value] ?? 0,
      $this->t('Failed')->render() => $job_counts[JobStatus::Failed->value] ?? 0,
      $this->t('Cancelled')->render() => $job_counts[JobStatus::Cancelled->value] ?? 0,
    ];

    $summary_items = [];
    foreach ($summary_data as $label => $count) {
      $summary_items[] = $this->t('@label: @count', ['@label' => $label, '@count' => $count]);
    }

    $build['summary']['content'] = [
      '#type' => 'item',
      '#markup' => implode('<br>', $summary_items),
    ];

    return $build;
  }

  /**
   * Lists pipelines for a specific workflow.
   *
   * Renders the standard pipeline list (same columns, status pills, filters
   * and operations as the global /admin/flowdrop/pipelines list) scoped to the
   * given workflow, with the redundant Workflow column and filter hidden.
   *
   * @param \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $flowdrop_workflow
   *   The workflow entity.
   *
   * @return array<string, mixed>
   *   The render array for the pipelines list.
   */
  public function listWorkflowPipelines(FlowDropWorkflowInterface $flowdrop_workflow): array {
    // A fresh instance: the shared one from getListBuilder() is cached for
    // the request and must not be scoped to this workflow.
    $definition = $this->entityTypeManager->getDefinition('flowdrop_pipeline');
    $list_builder = $this->entityTypeManager->createHandlerInstance($definition->getListBuilderClass(), $definition);
    assert($list_builder instanceof EntityListBuilderInterface);
    if ($list_builder instanceof FlowDropPipelineListBuilder) {
      $list_builder->setContextWorkflowId((string) $flowdrop_workflow->id());
      return $list_builder->render();
    }
    /** @var array<string, mixed> $build */
    $build = $list_builder->render();
    return $build;
  }

}
