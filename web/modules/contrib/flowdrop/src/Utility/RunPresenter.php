<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\user\UserInterface;

/**
 * Prepares the small pieces the job and pipeline page headers share.
 *
 * Everything returned is plain text: the components that print it escape it.
 *
 * @internal
 */
final class RunPresenter {

  /**
   * The badge variant of every status a FlowDrop run, session or interrupt has.
   *
   * One map for the run pages and the admin lists, so a status has the same
   * color everywhere. Every case of JobStatus, PipelineStatus, SessionStatus,
   * InterruptStatus and the WorkflowSnapshot::STATUS_* constants is listed;
   * a unit test fails when a new case is missing.
   */
  public const array STATUS_VARIANTS = [
    'completed' => 'success',
    'resolved' => 'success',
    'acknowledged' => 'success',
    'running' => 'info',
    'pending' => 'warning',
    'idle' => 'warning',
    'paused' => 'warning',
    'interrupted' => 'warning',
    'awaiting_input' => 'warning',
    'approval_required' => 'warning',
    'failed' => 'error',
    'expired' => 'error',
    'cancelled' => 'neutral',
    'skipped' => 'neutral',
  ];

  private function __construct() {}

  /**
   * Reads a field value as an integer; 0 when it is not numeric.
   *
   * @param mixed $value
   *   The raw field value.
   *
   * @return int
   *   The integer.
   */
  public static function intValue(mixed $value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * Reads a field value as a string, or the fallback when it is empty.
   *
   * @param mixed $value
   *   The raw field value.
   * @param string $fallback
   *   The fallback.
   *
   * @return string
   *   The string.
   */
  public static function stringValue(mixed $value, string $fallback = ''): string {
    return is_string($value) && $value !== '' ? $value : $fallback;
  }

  /**
   * The translated label of a run, session or interrupt status.
   *
   * One map for the badge, the chain chips, the timeline and the job counts,
   * so the labels are translatable and agree.
   *
   * @param string $status
   *   The status machine name.
   *
   * @return string
   *   The label; an unknown status is capitalized from its machine name.
   */
  public static function statusLabel(string $status): string {
    return match ($status) {
      'idle' => (string) t('Idle'),
      'pending' => (string) t('Pending'),
      'running' => (string) t('Running'),
      'completed' => (string) t('Completed'),
      'failed' => (string) t('Failed'),
      'cancelled' => (string) t('Cancelled'),
      'skipped' => (string) t('Skipped'),
      'interrupted' => (string) t('Interrupted'),
      'paused' => (string) t('Paused'),
      'awaiting_input' => (string) t('Awaiting input'),
      'approval_required' => (string) t('Approval required'),
      'resolved' => (string) t('Resolved'),
      'expired' => (string) t('Expired'),
      'acknowledged' => (string) t('Acknowledged'),
      default => ucfirst(str_replace('_', ' ', $status)),
    };
  }

  /**
   * The text for a duration that does not exist, such as a job that never ran.
   *
   * @return string
   *   "N/A", translated.
   */
  public static function notAvailable(): string {
    return (string) t('N/A');
  }

  /**
   * Marks a duration as still counting.
   *
   * @param string $duration
   *   The formatted duration.
   *
   * @return string
   *   The duration with "(running)", translated.
   */
  public static function running(string $duration): string {
    return (string) t('@duration (running)', ['@duration' => $duration]);
  }

  /**
   * The translated label of a job priority strategy.
   *
   * @param string $strategy
   *   The strategy machine name.
   *
   * @return string
   *   The label; an unknown strategy is spelled out from its machine name.
   */
  public static function priorityLabel(string $strategy): string {
    return match ($strategy) {
      'dependency_order' => (string) t('dependency order'),
      'fifo' => (string) t('first in, first out'),
      'priority' => (string) t('by job priority'),
      default => str_replace('_', ' ', $strategy),
    };
  }

  /**
   * Turns a translated string into the plain text a component escapes.
   *
   * The t() function escapes its placeholders, and the component's autoescape
   * would escape them again ("Search & replace" would show as "Search &amp;
   * replace").
   *
   * @param \Drupal\Component\Render\MarkupInterface|string $markup
   *   The translated string.
   *
   * @return string
   *   The text, with entities decoded.
   */
  public static function plain(MarkupInterface|string $markup): string {
    return PlainTextOutput::renderFromHtml($markup instanceof MarkupInterface ? $markup : (string) $markup);
  }

  /**
   * The workflow label, when the viewer may view the workflow.
   *
   * @param \Drupal\Core\Entity\EntityInterface|null $workflow
   *   The workflow, or NULL.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the access check's cacheability.
   *
   * @return string|null
   *   The label, or NULL when there is no workflow or it may not be viewed.
   */
  public static function workflowLabel(?EntityInterface $workflow, CacheableMetadata $cacheability): ?string {
    if ($workflow === NULL) {
      return NULL;
    }
    $access = $workflow->access('view', NULL, TRUE);
    $cacheability->addCacheableDependency($access);
    $cacheability->addCacheableDependency($workflow);
    return $access->isAllowed() ? (string) $workflow->label() : NULL;
  }

  /**
   * The status badge of a run, session or interrupt.
   *
   * @param string $status
   *   The status machine name, such as "completed" or "failed".
   *
   * @return array{label: string, variant: string, dot: bool}
   *   The badge props for the run-header component.
   */
  public static function statusBadge(string $status): array {
    return [
      'label' => self::statusLabel($status),
      'variant' => self::STATUS_VARIANTS[$status] ?? 'neutral',
      'dot' => $status === 'running',
    ];
  }

  /**
   * The "Run by" fact: the user's name, linked when the viewer may open them.
   *
   * @param \Drupal\user\UserInterface|null $owner
   *   The owner, or NULL.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the access check's cacheability.
   *
   * @return array{label: string, value: string, quiet: bool, url?: string}
   *   A fact for the fact-strip component.
   */
  public static function runBy(?UserInterface $owner, CacheableMetadata $cacheability): array {
    $fact = ['label' => (string) t('Run by'), 'value' => (string) t('Unknown'), 'quiet' => TRUE];
    if ($owner === NULL) {
      return $fact;
    }
    $fact['value'] = (string) $owner->getDisplayName();
    if ($owner->isAnonymous()) {
      return $fact;
    }
    $access = $owner->access('view', NULL, TRUE);
    $cacheability->addCacheableDependency($access);
    $cacheability->addCacheableDependency($owner);
    if ($access->isAllowed()) {
      $fact['url'] = (string) $owner->toUrl()->toString();
    }
    return $fact;
  }

}
