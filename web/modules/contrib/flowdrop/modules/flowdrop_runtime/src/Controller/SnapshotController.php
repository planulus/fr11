<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Controller;

use Drupal\Component\Utility\Unicode;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\flowdrop\Utility\RunPresenter;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Controller for viewing workflow snapshots.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SnapshotController extends ControllerBase {

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * Constructs a new SnapshotController.
   *
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter service.
   */
  public function __construct(DateFormatterInterface $date_formatter) {
    $this->dateFormatter = $date_formatter;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('date.formatter'),
    );
  }

  /**
   * Title callback for the snapshot page.
   *
   * @param \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $flowdrop_workflow_snapshot
   *   The workflow snapshot entity.
   *
   * @return array<mixed>
   *   The title as a render array: the workflow label, or "Snapshot <id>"
   *   when the workflow is gone or the viewer may not view it. The stored
   *   label is never the title. A snapshot names its workflow by machine
   *   name, not by reference, so the workflow is loaded by that name.
   */
  public function viewTitle(FlowDropWorkflowSnapshotInterface $flowdrop_workflow_snapshot): array {
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheableDependency($flowdrop_workflow_snapshot);
    $workflow_id = $flowdrop_workflow_snapshot->getWorkflowId();
    $workflow = $workflow_id !== ''
      ? $this->entityTypeManager()->getStorage('flowdrop_workflow')->load($workflow_id)
      : NULL;
    if ($workflow === NULL) {
      // The machine name is not a reference: a workflow created under it
      // later must replace the fallback title.
      $cacheability->addCacheTags(['flowdrop_workflow_list']);
    }
    $label = RunPresenter::workflowLabel($workflow, $cacheability);
    $title = ['#plain_text' => $label ?? (string) $this->t('Snapshot #@id', ['@id' => $flowdrop_workflow_snapshot->id() ?? ''])];
    $cacheability->applyTo($title);
    return $title;
  }

  /**
   * Redirects the old /view path to the snapshot's canonical page.
   *
   * @param \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $flowdrop_workflow_snapshot
   *   The workflow snapshot entity.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse
   *   A permanent redirect to the canonical page.
   */
  public function redirectToCanonical(FlowDropWorkflowSnapshotInterface $flowdrop_workflow_snapshot): RedirectResponse {
    return new RedirectResponse($flowdrop_workflow_snapshot->toUrl()->toString(), 301);
  }

  /**
   * Displays a workflow snapshot.
   *
   * @param \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $flowdrop_workflow_snapshot
   *   The workflow snapshot entity.
   *
   * @return array<string, mixed>
   *   A render array.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use the
   *   entity's canonical page instead.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/0000000
   */
  public function view(FlowDropWorkflowSnapshotInterface $flowdrop_workflow_snapshot): array {
    @trigger_error('SnapshotController::view() is deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use the entity\'s canonical page instead. See https://www.drupal.org/project/flowdrop/issues/0000000', E_USER_DEPRECATED);
    $build = [];

    // Header information.
    $build['header'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['snapshot-header']],
    ];

    $build['header']['title'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => $this->t('Snapshot: @id', ['@id' => (string) $flowdrop_workflow_snapshot->id()]),
    ];

    // General information.
    $build['info'] = [
      '#type' => 'details',
      '#title' => $this->t('General Information'),
      '#open' => TRUE,
    ];

    $build['info']['table'] = [
      '#type' => 'table',
      '#rows' => [
        [$this->t('Entity ID'), $flowdrop_workflow_snapshot->id()],
        [$this->t('Execution ID'), $flowdrop_workflow_snapshot->getExecutionId() ?: '-'],
        [$this->t('Workflow ID'), $flowdrop_workflow_snapshot->getWorkflowId()],
        [$this->t('Workflow Version'), $flowdrop_workflow_snapshot->getWorkflowVersion()],
        // A render array in a table cell must sit under 'data': a bare array
        // is read as cell attributes and renders an empty cell.
        [$this->t('Status'), ['data' => $this->formatStatus($flowdrop_workflow_snapshot->getSnapshotStatus())]],
        [$this->t('Thread ID'), $flowdrop_workflow_snapshot->getThreadId() ?: '-'],
        [$this->t('Current Node'), $flowdrop_workflow_snapshot->getCurrentNodeId() ?: '-'],
        [$this->t('Iteration Count'), $flowdrop_workflow_snapshot->getIterationCount()],
        [$this->t('Error'), $flowdrop_workflow_snapshot->getError() ?: '-'],
        [
          $this->t('Created'),
          $this->dateFormatter->format(
            is_numeric($flowdrop_workflow_snapshot->get('created')->value)
              ? (int) $flowdrop_workflow_snapshot->get('created')->value
              : 0,
            'long'
          ),
        ],
        [$this->t('Updated'), $this->dateFormatter->format((int) $flowdrop_workflow_snapshot->getChangedTime(), 'long')],
      ],
    ];

    // Node states.
    $nodeStates = $flowdrop_workflow_snapshot->getNodeStates();
    $build['nodes'] = [
      '#type' => 'details',
      '#title' => $this->t('Node States (@count)', ['@count' => count($nodeStates)]),
      '#open' => TRUE,
    ];

    if (!empty($nodeStates)) {
      $nodeRows = [];
      foreach ($nodeStates as $nodeId => $nodeState) {
        $status = $nodeState['status'] ?? 'unknown';
        $order = $nodeState['executionOrder'] ?? NULL;
        $error = $nodeState['error'] ?? NULL;
        $nodeRows[] = [
          $nodeId,
          ['data' => $this->formatStatus(is_string($status) ? $status : 'unknown')],
          ($nodeState['injected'] ?? FALSE) ? $this->t('Yes') : $this->t('No'),
          is_scalar($order) ? $order : '-',
          // A structured error would otherwise be read as cell attributes.
          match (TRUE) {
            $error === NULL || $error === '' => '-',
            is_scalar($error) => $error,
            default => (string) json_encode($error, JSON_UNESCAPED_SLASHES),
          },
        ];
      }

      $build['nodes']['table'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Node ID'),
          $this->t('Status'),
          $this->t('Injected'),
          $this->t('Execution Order'),
          $this->t('Error'),
        ],
        '#rows' => $nodeRows,
        '#empty' => $this->t('No node states recorded.'),
      ];
    }
    else {
      $build['nodes']['empty'] = [
        '#markup' => '<p>' . $this->t('No node states recorded.') . '</p>',
      ];
    }

    // Initial input.
    $initialInput = $flowdrop_workflow_snapshot->getInitialInput();
    $build['input'] = [
      '#type' => 'details',
      '#title' => $this->t('Initial Input'),
      '#open' => FALSE,
    ];

    $build['input']['data'] = [
      '#type' => 'html_tag',
      '#tag' => 'pre',
      '#value' => json_encode($initialInput, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
      '#attributes' => ['class' => ['snapshot-json']],
    ];

    // Metadata.
    $metadata = $flowdrop_workflow_snapshot->getSnapshotMetadata();
    $build['metadata'] = [
      '#type' => 'details',
      '#title' => $this->t('Metadata'),
      '#open' => FALSE,
    ];

    $build['metadata']['data'] = [
      '#type' => 'html_tag',
      '#tag' => 'pre',
      '#value' => json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
      '#attributes' => ['class' => ['snapshot-json']],
    ];

    // Messages (for StateGraph workflows).
    $messages = $flowdrop_workflow_snapshot->getMessages();
    if (!empty($messages)) {
      $build['messages'] = [
        '#type' => 'details',
        '#title' => $this->t('Messages (@count)', ['@count' => count($messages)]),
        '#open' => FALSE,
      ];

      $messageRows = [];
      foreach ($messages as $message) {
        $content = is_string($message['content'] ?? NULL) ? $message['content'] : '';
        $timestamp = $message['timestamp'] ?? NULL;
        $messageRows[] = [
          $message['role'] ?? 'unknown',
          Unicode::truncateBytes($content, 100) . (strlen($content) > 100 ? '...' : ''),
          is_numeric($timestamp) ? $this->dateFormatter->format((int) $timestamp, 'short') : '-',
        ];
      }

      $build['messages']['table'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Role'),
          $this->t('Content'),
          $this->t('Timestamp'),
        ],
        '#rows' => $messageRows,
      ];
    }

    // Data (for StateGraph workflows).
    $data = $flowdrop_workflow_snapshot->getData();
    if (!empty($data)) {
      $build['data'] = [
        '#type' => 'details',
        '#title' => $this->t('StateGraph Data'),
        '#open' => FALSE,
      ];

      $build['data']['content'] = [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#value' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        '#attributes' => ['class' => ['snapshot-json']],
      ];
    }

    // Raw JSON export.
    $build['raw'] = [
      '#type' => 'details',
      '#title' => $this->t('Raw JSON'),
      '#open' => FALSE,
    ];

    $snapshot = $flowdrop_workflow_snapshot->toWorkflowSnapshot();
    $build['raw']['data'] = [
      '#type' => 'html_tag',
      '#tag' => 'pre',
      '#value' => json_encode($snapshot->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
      '#attributes' => ['class' => ['snapshot-json', 'snapshot-raw']],
    ];

    // Add some basic styling.
    $build['#attached'] = [
      'html_head' => [
        [
          [
            '#type' => 'html_tag',
            '#tag' => 'style',
            '#value' => '
              .snapshot-json {
                background: #f5f5f5;
                padding: 15px;
                border-radius: 4px;
                overflow-x: auto;
                font-size: 12px;
                max-height: 400px;
                overflow-y: auto;
              }
              .snapshot-header h2 {
                margin-bottom: 20px;
              }
              .color-success { color: #28a745; }
              .color-error { color: #dc3545; }
              .color-warning { color: #ffc107; }
            ',
          ],
          'flowdrop_snapshot_styles',
        ],
      ],
    ];

    return $build;
  }

  /**
   * Formats a status value for display.
   *
   * @param string $status
   *   The status string.
   *
   * @return array<string, mixed>
   *   A render array with styled status.
   */
  protected function formatStatus(string $status): array {
    $class = match ($status) {
      WorkflowSnapshot::STATUS_COMPLETED => 'color-success',
      WorkflowSnapshot::STATUS_FAILED => 'color-error',
      WorkflowSnapshot::STATUS_RUNNING, WorkflowSnapshot::STATUS_PAUSED, 'approval_required' => 'color-warning',
      default => '',
    };

    return [
      '#markup' => '<span class="' . $class . '">' . Html::escape(ucfirst($status)) . '</span>',
    ];
  }

}
