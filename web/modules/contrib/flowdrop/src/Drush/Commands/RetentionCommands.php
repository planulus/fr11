<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\flowdrop\Retention\RetentionReportInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Drush\Log\DrushLoggerManager;

/**
 * Drush commands for inspecting FlowDrop's runtime data retention.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class RetentionCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs a RetentionCommands object.
   *
   * @param \Drupal\flowdrop\Retention\RetentionReportInterface $report
   *   The retention report.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    private readonly RetentionReportInterface $report,
    private readonly TimeInterface $time,
  ) {
    parent::__construct();
  }

  /**
   * Returns the Drush logger.
   *
   * DrushCommands::logger() is nullable, but Drush always injects the
   * logger before a command method runs; a missing logger is a wiring bug.
   *
   * @return \Drush\Log\DrushLoggerManager
   *   The Drush logger.
   */
  private function log(): DrushLoggerManager {
    $logger = $this->logger();
    if ($logger === NULL) {
      throw new \LogicException("Drush logger is not initialized.");
    }
    return $logger;
  }

  /**
   * Report what FlowDrop's runtime stores hold and what a policy would match.
   *
   * Read-only. Nothing is deleted by this command, and nothing is deleted by
   * any retention mode in this release: this IS the dry run. The eligible
   * columns say what a policy would match if one ran.
   *
   * This is an operational size-and-age report, NOT a GDPR erasure
   * mechanism — it makes no claim about personal data and offers no
   * subject-level deletion.
   *
   * The table shows seven columns; kind, excluded, est. reclaim, existing
   * policy and error are available through --fields. Structured formats
   * always carry every column, as raw numbers.
   *
   * @param array<string, mixed> $options
   *   The command options.
   *
   * @return \Consolidation\OutputFormatters\StructuredData\RowsOfFields
   *   One row per declared, installed entity type.
   */
  #[CLI\Command(name: "flowdrop:retention:report", aliases: ["fd:retention:report"])]
  #[CLI\Option(name: "refresh", description: "Recompute the report instead of reading the cached one.")]
  #[CLI\Usage(name: "flowdrop:retention:report", description: "Show the cached retention report.")]
  #[CLI\Usage(name: "flowdrop:retention:report --refresh", description: "Recompute every count and size first.")]
  #[CLI\Usage(name: "flowdrop:retention:report --format=json", description: "Emit every column as raw numbers (bytes, unix timestamps, integer counts).")]
  #[CLI\Usage(name: "flowdrop:retention:report --fields=type,kind,excluded,reclaim,policy", description: "Show columns the default table leaves out.")]
  #[CLI\FieldLabels(labels: [
    "type" => "Type",
    "kind" => "Kind",
    "mode" => "Mode",
    "rows" => "Rows",
    "bytes" => "Size",
    "oldest" => "Oldest",
    "excluded" => "Excluded",
    "eligible_success" => "Eligible (ok)",
    "eligible_failure" => "Eligible (fail)",
    "reclaim" => "Est. reclaim",
    "policy" => "Existing policy",
    "error" => "Error",
  ])]
  #[CLI\DefaultTableFields(fields: [
    "type",
    "mode",
    "rows",
    "bytes",
    "oldest",
    "eligible_success",
    "eligible_failure",
  ])]
  public function retentionReport(array $options = ["format" => "table", "refresh" => FALSE]): RowsOfFields {
    $refresh = $options["refresh"] === TRUE;
    $rows = $this->report->report($refresh);

    if ($rows === []) {
      $this->log()->warning("No FlowDrop runtime entity types are installed.");
      return new RowsOfFields([]);
    }

    // Only the human table gets humanised values. Every structured format
    // carries the raw measurement, so a caller can do arithmetic on it
    // instead of parsing "198.7 MB" back into bytes.
    $isTable = $options["format"] === "table";
    $table = $this->buildRows($rows, $isTable);

    if ($isTable) {
      $this->printCaveats($rows, $refresh);
    }

    return new RowsOfFields($table);
  }

  /**
   * Turns report rows into command rows.
   *
   * @param array<string, \Drupal\flowdrop\Retention\RetentionRow> $rows
   *   The report rows.
   * @param bool $humanise
   *   TRUE to format sizes, counts and ages for a human reader; FALSE to
   *   emit the raw measurements.
   *
   * @return array<string, array<string, mixed>>
   *   The command rows, keyed by entity type id.
   */
  private function buildRows(array $rows, bool $humanise): array {
    $table = [];
    foreach ($rows as $entityTypeId => $row) {
      $table[$entityTypeId] = $humanise
        ? [
          "type" => $entityTypeId,
          "kind" => $row->kind,
          "mode" => $row->mode,
          "rows" => $this->number($row->rows),
          "bytes" => $this->bytes($row->bytes),
          "oldest" => $this->age($row->oldest),
          "excluded" => $this->number($row->excludedRows),
          "eligible_success" => $this->number($row->eligibleSuccess),
          "eligible_failure" => $this->number($row->eligibleFailure),
          "reclaim" => $this->bytes($row->eligibleBytesEstimate),
          "policy" => $row->existingPolicy ?? "-",
          "error" => $row->error ?? "",
        ]
        : [
          "type" => $entityTypeId,
          "kind" => $row->kind,
          "mode" => $row->mode,
          "rows" => $row->rows,
          "bytes" => $row->bytes,
          "oldest" => $row->oldest,
          "excluded" => $row->excludedRows,
          "eligible_success" => $row->eligibleSuccess,
          "eligible_failure" => $row->eligibleFailure,
          "reclaim" => $row->eligibleBytesEstimate,
          "policy" => $row->existingPolicy,
          "error" => $row->error,
        ];
    }

    return $table;
  }

  /**
   * Prints the caveats that the table itself cannot carry.
   *
   * These land *above* the table, not below it: this writes to the output
   * stream directly, while the table is rendered afterwards by the output
   * formatter from the returned RowsOfFields. Reading them first is no loss
   * — they are what the numbers mean, not a note about them.
   *
   * @param array<string, \Drupal\flowdrop\Retention\RetentionRow> $rows
   *   The report rows.
   * @param bool $refreshed
   *   Whether this run recomputed the report.
   */
  private function printCaveats(array $rows, bool $refreshed): void {
    $generated = 0;
    $configured = [];
    foreach ($rows as $entityTypeId => $row) {
      $generated = $row->generated;
      if ($row->mode !== "off") {
        $configured[] = $entityTypeId . ":" . $row->mode;
      }
    }

    $age = max(0, $this->time->getRequestTime() - $generated);
    $this->io()->newLine();
    $this->io()->writeln(sprintf(
      "Computed %s (%s).",
      date("Y-m-d H:i:s", $generated),
      $refreshed ? "just now, --refresh" : sprintf("cached, %ds old; pass --refresh to recompute", $age),
    ));
    $this->io()->writeln("Nothing is deleted in this release regardless of mode; this command is the dry run.");
    if ($configured !== []) {
      $this->io()->writeln(sprintf(
        "A mode is set for %s, but delete behaves exactly as off today. No sweeper exists.",
        implode(", ", $configured),
      ));
    }
    $this->io()->writeln("This is an operational size-and-age report, not GDPR erasure: it makes no claim about personal data and offers no subject-level deletion.");
  }

  /**
   * Renders a measured count, distinguishing "not measured" from zero.
   *
   * @param int|null $value
   *   The count.
   *
   * @return string
   *   The formatted count.
   */
  private function number(?int $value): string {
    return $value === NULL ? "-" : number_format($value);
  }

  /**
   * Renders a byte count in the largest unit that keeps it readable.
   *
   * @param int|null $bytes
   *   The byte count.
   *
   * @return string
   *   The formatted size.
   */
  private function bytes(?int $bytes): string {
    if ($bytes === NULL) {
      return "-";
    }
    $units = ["B", "KB", "MB", "GB", "TB"];
    $value = (float) $bytes;
    $unit = 0;
    while ($value >= 1024 && $unit < count($units) - 1) {
      $value /= 1024;
      $unit++;
    }

    return sprintf("%.1f %s", $value, $units[$unit]);
  }

  /**
   * Renders an age as whole days.
   *
   * @param int|null $timestamp
   *   The oldest timestamp.
   *
   * @return string
   *   The formatted age.
   */
  private function age(?int $timestamp): string {
    if ($timestamp === NULL) {
      return "-";
    }

    return sprintf("%dd", intdiv(max(0, $this->time->getRequestTime() - $timestamp), 86400));
  }

}
