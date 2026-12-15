<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\flowdrop\Retention\RetentionInfoInterface;
use Drupal\flowdrop\Retention\RetentionReportInterface;
use Drupal\flowdrop\Retention\RetentionRow;

/**
 * Reports what FlowDrop's runtime stores hold, on the status report.
 *
 * Informational, never a warning. Retention is off by default and off is a
 * legitimate, supported state — a site that keeps every run forever is doing
 * nothing wrong, so this line states the size of the thing and leaves the
 * decision to the operator. There is no administration page: the numbers are
 * the whole message, and the drush command is the detailed view.
 *
 * This hook never computes a report. Building one scans every runtime table,
 * and the status report renders on a page request — often right after a
 * cache rebuild, when nothing is warm. It reads the stored report and, when
 * there is none, says so, points at the daily cron warm that will fill it in
 * and names the command that fills it in now.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  /**
   * Constructs a RequirementsHooks object.
   *
   * @param \Drupal\flowdrop\Retention\RetentionReportInterface $report
   *   The retention report. Read from cache only; never computed here.
   */
  public function __construct(
    private readonly RetentionReportInterface $report,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The retention requirement, keyed by machine name.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $rows = $this->report->cached();

    if ($rows === NULL) {
      return [
        'flowdrop_retention' => [
          'title' => $this->t('FlowDrop data retention'),
          'value' => $this->t('Not yet computed'),
          'description' => [
            '#theme' => 'item_list',
            '#items' => [
              $this->t('Measuring what FlowDrop stores scans every runtime table, so it is never done while rendering a page.'),
              $this->t('Cron builds it within a day; to see the numbers now, run <code>drush flowdrop:retention:report --refresh</code>.'),
              $this->t('Nothing is deleted in this release regardless of configuration.'),
            ],
          ],
          'severity' => RequirementSeverity::Info,
        ],
      ];
    }

    $policyRows = array_filter(
      $rows,
      static fn (RetentionRow $row): bool => $row->kind === RetentionInfoInterface::KIND_POLICY,
    );
    $otherRows = array_filter(
      $rows,
      static fn (RetentionRow $row): bool => $row->kind !== RetentionInfoInterface::KIND_POLICY,
    );
    $configured = array_filter($policyRows, static fn (RetentionRow $row): bool => $row->mode !== 'off');

    [$governedRows, $governedBytes, $excluded, $oldest] = $this->totals($policyRows);
    [$otherRowCount, $otherBytes] = $this->totals($otherRows);

    $value = $configured === []
      ? $this->t('Off for all @count governed entity types', ['@count' => count($policyRows)])
      : $this->t('Configured for: @types (nothing is swept in this release)', [
        '@types' => implode(', ', array_keys($configured)),
      ]);

    $items = [
      $this->t('@count governed entity types hold @rows rows (@size).', [
        '@count' => count($policyRows),
        '@rows' => number_format($governedRows),
        '@size' => $this->size($governedBytes),
      ]),
      $this->t('A further @count types are already governed elsewhere and hold @rows rows (@size).', [
        '@count' => count($otherRows),
        '@rows' => number_format($otherRowCount),
        '@size' => $this->size($otherBytes),
      ]),
      $oldest === NULL
        ? $this->t('No dated rows are stored yet.')
        : $this->t('The oldest governed row is @days days old.', [
          '@days' => number_format(intdiv(max(0, $this->generated($rows) - $oldest), 86400)),
        ]),
      $this->t('@count rows are paused, running, awaiting input or idle, and are never eligible for any policy.', [
        '@count' => number_format($excluded),
      ]),
    ];

    foreach ($otherRows as $row) {
      if ($row->existingPolicy !== NULL) {
        $items[] = $this->t('@label: @policy.', [
          '@label' => $row->label,
          '@policy' => $row->existingPolicy,
        ]);
      }
    }

    $items[] = $configured === []
      ? $this->t('Nothing is deleted in this release regardless of configuration.')
      : $this->t('A mode other than <em>off</em> is stored but not honoured in this release: <em>delete</em> behaves exactly as <em>off</em>, and nothing is deleted.');

    $items[] = $this->t('Run <code>drush flowdrop:retention:report</code> for the full breakdown.');

    return [
      'flowdrop_retention' => [
        'title' => $this->t('FlowDrop data retention'),
        'value' => $value,
        'description' => [
          '#theme' => 'item_list',
          '#items' => $items,
        ],
        'severity' => RequirementSeverity::Info,
      ],
    ];
  }

  /**
   * Sums a set of rows.
   *
   * @param array<string, \Drupal\flowdrop\Retention\RetentionRow> $rows
   *   The rows to total.
   *
   * @return array{0: int, 1: int, 2: int, 3: int|null}
   *   Total rows, total bytes, total excluded rows, and the oldest
   *   timestamp seen (NULL when none of the rows is dated).
   */
  private function totals(array $rows): array {
    $totalRows = 0;
    $totalBytes = 0;
    $excluded = 0;
    $oldest = NULL;

    foreach ($rows as $row) {
      $totalRows += $row->rows ?? 0;
      $totalBytes += $row->bytes ?? 0;
      $excluded += $row->excludedRows ?? 0;
      if ($row->oldest !== NULL && ($oldest === NULL || $row->oldest < $oldest)) {
        $oldest = $row->oldest;
      }
    }

    return [$totalRows, $totalBytes, $excluded, $oldest];
  }

  /**
   * When the report backing these numbers was computed.
   *
   * @param array<string, \Drupal\flowdrop\Retention\RetentionRow> $rows
   *   The report rows.
   *
   * @return int
   *   The generation timestamp.
   */
  private function generated(array $rows): int {
    foreach ($rows as $row) {
      return $row->generated;
    }

    return 0;
  }

  /**
   * Renders a byte total, or says the database could not measure it.
   *
   * @param int $bytes
   *   The byte count.
   *
   * @return string
   *   The formatted size.
   */
  private function size(int $bytes): string {
    if ($bytes <= 0) {
      return (string) $this->t('size unavailable on this database');
    }

    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $value = (float) $bytes;
    $unit = 0;
    while ($value >= 1024 && $unit < count($units) - 1) {
      $value /= 1024;
      $unit++;
    }

    return sprintf('%.1f %s', $value, $units[$unit]);
  }

}
