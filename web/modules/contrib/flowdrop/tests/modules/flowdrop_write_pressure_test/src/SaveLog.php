<?php

declare(strict_types=1);

namespace Drupal\flowdrop_write_pressure_test;

/**
 * An in-memory log of FlowDrop entity saves and scheduling passes.
 *
 * Static on purpose: the hook class and the event subscriber that write it
 * are container services, and a kernel test reads it in the same process
 * without caring which container instance did the writing. Call reset()
 * before the window being measured.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SaveLog {

  /**
   * One entry per save, in order.
   *
   * `pass` is the number of scheduling passes begun before the save, across
   * all pipelines: 0 for a save before the first pass, N for a save made
   * during (or after) the Nth.
   *
   * @var list<array{type: string, new: bool, from: ?string, to: ?string, pass: int}>
   */
  private static array $saves = [];

  /**
   * Scheduling passes begun since the last reset, across all pipelines.
   */
  private static int $passCount = 0;

  /**
   * The in-run pipeline save to refuse, counting from 1; 0 refuses none.
   *
   * An in-run save is a pipeline update stored and written as `running`.
   */
  private static int $refuseInRunPipelineSave = 0;

  /**
   * In-run pipeline saves seen since the last reset.
   */
  private static int $inRunPipelineSaves = 0;

  /**
   * Scheduling passes, keyed by pipeline id.
   *
   * @var array<string, int>
   */
  private static array $passes = [];

  /**
   * Empties the log.
   */
  public static function reset(): void {
    self::$saves = [];
    self::$passes = [];
    self::$passCount = 0;
    self::$refuseInRunPipelineSave = 0;
    self::$inRunPipelineSaves = 0;
  }

  /**
   * Arms the refusal of one in-run pipeline save.
   *
   * Stands in for a process that dies between saving a job and listing it on
   * its pipeline: the job rows written before the refused save stay, the
   * pipeline row does not change.
   *
   * @param int $nth
   *   Which in-run pipeline save to refuse, counting from 1.
   */
  public static function refuseInRunPipelineSave(int $nth): void {
    self::$refuseInRunPipelineSave = $nth;
  }

  /**
   * Counts an in-run pipeline save and says whether it is the armed one.
   *
   * @return bool
   *   TRUE when this save must be refused.
   */
  public static function isRefusedInRunPipelineSave(): bool {
    self::$inRunPipelineSaves++;
    return self::$inRunPipelineSaves === self::$refuseInRunPipelineSave;
  }

  /**
   * Records one save.
   *
   * @param string $type
   *   The entity type id.
   * @param bool $new
   *   Whether the save is an insert.
   * @param string|null $from
   *   The stored status before the save; NULL for an insert or a type with
   *   no status.
   * @param string|null $to
   *   The status being written; NULL for a type with no status.
   */
  public static function recordSave(string $type, bool $new, ?string $from, ?string $to): void {
    self::$saves[] = ['type' => $type, 'new' => $new, 'from' => $from, 'to' => $to, 'pass' => self::$passCount];
  }

  /**
   * Records one scheduling pass of a pipeline engine.
   *
   * @param string $pipelineId
   *   The pipeline the pass ran for.
   */
  public static function recordPass(string $pipelineId): void {
    self::$passes[$pipelineId] = (self::$passes[$pipelineId] ?? 0) + 1;
    self::$passCount++;
  }

  /**
   * The saves since the last reset, in order.
   *
   * @return list<array{type: string, new: bool, from: ?string, to: ?string, pass: int}>
   *   One entry per save.
   */
  public static function saves(): array {
    return self::$saves;
  }

  /**
   * The scheduling passes since the last reset.
   *
   * @return array<string, int>
   *   Pass count keyed by pipeline id.
   */
  public static function passes(): array {
    return self::$passes;
  }

}
