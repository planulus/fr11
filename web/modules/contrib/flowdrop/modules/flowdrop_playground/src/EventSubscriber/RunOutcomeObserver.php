<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Utility\Duration;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_session\Constants\Display;
use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_playground\Settings\ReportingSettings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Posts a notice or card into the session when a pipeline run finishes.
 *
 * Emits a 'completed', 'failed', 'paused', or 'cancelled' notice after all
 * per-job messages.
 * System messages render as centered notices in the playground, visually
 * distinct from per-node job log rows. A Playground observer (#3592465):
 * the rows are the Playground's (Origin::Playground), and a site without
 * the Playground gets none. An outcome notice: posted unless
 * `notice_level` is `none`.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class RunOutcomeObserver implements EventSubscriberInterface {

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
      PipelineCompletedEvent::NAME => 'onPipelineCompleted',
    ];
  }

  /**
   * Writes a pipeline status log message to the session.
   */
  public function onPipelineCompleted(PipelineCompletedEvent $event): void {
    if (!$this->reportingSettings->noticeLevel()->keepsOutcomes()) {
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

    $duration = Duration::formatMicroseconds($event->getExecutionTimeUs());
    $status = $event->getStatus();
    [$bareContent, $level, $outcomeLabel, $outcomeColor] = match ($status) {
      PipelineStatus::Failed->value => ["failed after {$duration}", 'error', 'failed', MessageAnnotation::COLOR_ERROR],
      PipelineStatus::Paused->value => [
        "paused after {$duration}", 'warning', 'paused', MessageAnnotation::COLOR_WARNING,
      ],
      // A cancelled run must never fall into the green "completed" default:
      // cancellation is its own terminal outcome (spec ORC-15).
      PipelineStatus::Cancelled->value => [
        "cancelled after {$duration}",
        'warning',
        'cancelled',
        MessageAnnotation::COLOR_WARNING,
      ],
      default => ["completed in {$duration}", 'info', 'completed', MessageAnnotation::COLOR_SUCCESS],
    };

    $hierarchy = $sessionContext->getHierarchy();
    $isNested = count($hierarchy) >= 2;
    $hasHierarchy = $hierarchy !== [];
    $isSuccess = $status !== PipelineStatus::Failed->value
      && $status !== PipelineStatus::Paused->value
      && $status !== PipelineStatus::Cancelled->value;

    // Card display is reserved for runs that need attention (failed,
    // paused, or cancelled) — those should grab the eye with the full
    // hierarchy + status tag layout. Successful runs render as a thin
    // notice so the stream doesn't terminate on a heavyweight row for
    // every happy-path execution; the per-node job logs above already
    // show what happened.
    $useCard = $hasHierarchy && !$isSuccess;

    $metadata = ['level' => $level];
    if ($hasHierarchy) {
      $metadata[MessageAnnotation::METADATA_KEY_HIERARCHY] = $hierarchy;
    }

    if ($useCard) {
      // Card body omits the leaf workflow label — the hierarchy chip
      // strip rendered above the body already shows it, and repeating
      // it produced "Calculator / Calculator completed in 230ms" rows.
      $display = Display::Card;

      $tags = [];
      if ($isNested) {
        $tags[] = [
          'id' => 'kind',
          'label' => 'sub-workflow',
          'color' => MessageAnnotation::COLOR_INFO,
          'variant' => MessageAnnotation::VARIANT_SUBTLE,
          'type' => 'kind',
        ];
      }
      $tags[] = [
        'id' => 'status',
        'label' => $outcomeLabel,
        'color' => $outcomeColor,
        'variant' => MessageAnnotation::VARIANT_SOLID,
        'type' => 'status',
      ];
      $tags[] = [
        'id' => 'duration',
        'label' => $duration,
        'color' => MessageAnnotation::COLOR_MUTED,
        'variant' => MessageAnnotation::VARIANT_SUBTLE,
        'type' => 'duration',
      ];
      $metadata[MessageAnnotation::METADATA_KEY_TAGS] = $tags;
      $content = $bareContent;
    }
    else {
      // Successful run, or no hierarchy data at all. Body is just the
      // outcome — the playground renders the hierarchy chip strip on
      // notice rows too, so prepending the leaf label produced
      // "Ask Confirmation / Ask Confirmation completed in 66.5ms" rows.
      // Explicit display preserves the layout independent of any future
      // role-default changes.
      $display = Display::Notice;
      $content = $bareContent;
    }

    $this->roomWriter->post(
      $session,
      MessageDraft::system($content)
        ->from(Origin::Playground)
        ->display($display)
        ->execution($event->getExecutionId())
        ->meta($metadata),
    );
  }

}
