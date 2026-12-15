<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Utility\Duration;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_playground\Settings\ReportingSettings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Posts a log row into the session for each job as it finishes executing.
 *
 * This gives the playground logs panel per-node feedback during a workflow
 * run rather than all logs appearing in a single batch after orchestration.
 * A Playground observer (#3592465): the rows are the Playground's
 * (Origin::Playground), and a site without the Playground gets none.
 * `persist_job_logs: false` in flowdrop_playground.settings writes none
 * either: a storage lever, since a hidden row is still written and paged.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class JobLogObserver implements EventSubscriberInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RoomWriterInterface $roomWriter,
    private readonly ReportingSettings $reportingSettings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      JobCompletedEvent::NAME => 'onJobCompleted',
    ];
  }

  /**
   * Writes a log message to the session when a job finishes.
   */
  public function onJobCompleted(JobCompletedEvent $event): void {
    if (!$this->reportingSettings->persistJobLogs()) {
      return;
    }
    $sessionContext = $event->getSessionContext();
    if ($sessionContext === NULL) {
      return;
    }

    /** @var \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null $session */
    $session = $this->entityTypeManager
      ->getStorage('flowdrop_session')
      ->load($sessionContext->getSessionId());

    if (!$session instanceof FlowDropSessionInterface) {
      return;
    }

    $job = $event->getJob();
    $status = $job->getStatus();
    $nodeLabel = $job->label() ?: $job->getNodeId();
    $metadata = ['nodeLabel' => $nodeLabel];

    $hierarchy = $sessionContext->getHierarchy();
    if ($hierarchy !== []) {
      $metadata[MessageAnnotation::METADATA_KEY_HIERARCHY] = $hierarchy;
    }

    // Log content is written to the session panel (not watchdog) and is
    // intentionally plain English; it is not passed through t() because it
    // contains runtime-specific values (durations, error messages) that are
    // not translatable strings. The node label is omitted from the body
    // because the playground renders `nodeLabel` as a separate chip in the
    // log row meta — repeating it in the body produced "Foo / Foo completed
    // in 2ms" rows once the 1.13.0 frontend landed.
    if ($status === JobStatus::Failed->value) {
      $errorMessage = $job->getErrorMessage();
      $content = $errorMessage !== '' ? "failed: {$errorMessage}" : 'failed';
      $level = 'error';
    }
    else {
      $execUs = $job->getMetadataValue('execution_time_us');
      if (is_numeric($execUs) && $execUs > 0) {
        $duration = Duration::formatMicroseconds((int) $execUs);
        $content = "completed in {$duration}";
      }
      else {
        $content = 'completed';
      }
      $level = 'info';
    }

    $metadata['level'] = $level;
    $this->roomWriter->post(
      $session,
      MessageDraft::log($content)
        ->from(Origin::Playground)
        ->node($job->getNodeId())
        ->execution($event->getExecutionId() ?: NULL)
        ->meta($metadata),
    );
  }

}
