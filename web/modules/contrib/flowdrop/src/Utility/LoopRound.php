<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

/**
 * Compares the loop-round stamps two jobs carry.
 *
 * Every job written since loop extent landed carries an
 * `array<loop id, round>` stamp (`LoopMap::JOB_METADATA_KEY`), outermost loop
 * first, on every job — including round 0 and including a job in no loop,
 * which gets an empty array. This utility is the one place that decides what
 * those two stamps mean when they are held side by side.
 *
 * The question it answers is "is this source job from a round BEHIND the
 * consumer's, in a loop they are both inside" — the per-iteration staleness
 * barrier. StateGraph mints jobs on dispatch rather than from an up-front plan
 * for the round, so a round-N wavefront crosses a loop body one node at a time
 * and a consumer with two or more re-executing inputs can be satisfied by a
 * round-N source on one port and a round-(N−1) source on another, then run on
 * the mix.
 *
 * Three properties of the comparison are load-bearing:
 *
 * - **Only SHARED loops are compared.** A source outside every loop the
 *   consumer is in will never re-fire; it produced its value once and that
 *   value is the current one forever. Gating it would hang the consumer for a
 *   round that can never arrive — the deadlock that is the reason staleness
 *   was originally confined to branch decisions. An empty intersection is
 *   therefore never behind, and that arm carries the whole rule: get it wrong
 *   and every loop in every workflow stops.
 * - **Comparison is lexicographic, outermost loop first.** The first shared
 *   loop whose rounds differ decides, and the loops are visited in the
 *   consumer's own stamp order, which is already containment order. This is
 *   only meaningful because advancing an outer round resets every loop nested
 *   inside it: without that reset an inner round would be a run-long
 *   high-water mark and would not be comparable across outer rounds at all. A
 *   source ahead on the outer loop is not behind, whatever its inner rounds
 *   say.
 * - **An unreadable stamp is not behind.** A job generated before the stamp
 *   existed, or one whose context was hand-edited, keeps the behaviour it was
 *   launched with rather than deadlocking several rounds into a run. Same
 *   tolerance the snapshot restore already grants a missing key: mid-run
 *   pipelines are upgraded through, not failed.
 *
 * @internal
 *   Not @api. The shape is dictated by its callers in the scheduler.
 */
final class LoopRound {

  /**
   * Whether a source job's rounds are behind a consumer's on a shared loop.
   *
   * @param mixed $sourceStamp
   *   The source job's `loops` metadata value, as stored.
   * @param mixed $consumerStamp
   *   The consumer job's `loops` metadata value, as stored.
   *
   * @return bool
   *   TRUE only when the two stamps share at least one loop and the source's
   *   round tuple over the shared loops is strictly lower than the consumer's,
   *   compared outermost first. FALSE for an empty intersection, for equal or
   *   higher rounds, and for any stamp that cannot be read as rounds.
   */
  public static function isBehind(mixed $sourceStamp, mixed $consumerStamp): bool {
    $source = self::rounds($sourceStamp);
    $consumer = self::rounds($consumerStamp);
    if ($source === NULL || $consumer === NULL) {
      return FALSE;
    }

    // Iterate the CONSUMER's stamp, not a sorted key set: its insertion order
    // is already containment order (outermost loop first), which is exactly the
    // significance order the lexicographic comparison needs. Re-sorting by loop
    // id would order by node id — an arbitrary property of how the author named
    // their nodes — and would let an inner loop out-vote the one containing it.
    foreach ($consumer as $loopId => $consumerRound) {
      if (!array_key_exists($loopId, $source)) {
        // Not a shared loop. The consumer is inside it and the source is not,
        // so the source has no round in it to be behind on.
        continue;
      }
      $sourceRound = $source[$loopId];
      if ($sourceRound !== $consumerRound) {
        // The most significant shared loop on which the two differ settles it;
        // nothing nested inside it can overturn the verdict.
        return $sourceRound < $consumerRound;
      }
    }

    // Either no shared loop at all, or equal rounds on every one of them.
    return FALSE;
  }

  /**
   * Whether two stamps have at least one loop in common.
   *
   * The other half of the question `isBehind()` answers: that method already
   * treats an empty intersection as "never behind", but a caller that only
   * wants to know WHY — is this an in-loop staleness anomaly or the
   * out-of-loop case SG-19 intentionally lets through? — needs the
   * intersection test on its own, not folded into a round comparison.
   * `logCrossIterationDataRead()` (BR-6) is exactly such a caller: it needs
   * to tell "no shared loop" apart from "an unreadable stamp", which
   * `isBehind()`'s single FALSE return conflates.
   *
   * @param mixed $consumerStamp
   *   The consumer job's `loops` metadata value, as stored.
   * @param mixed $sourceStamp
   *   The source job's `loops` metadata value, as stored.
   *
   * @return bool|null
   *   TRUE when the two stamps share at least one loop id, FALSE when both
   *   are readable and share none, or NULL when either stamp cannot be read
   *   as rounds.
   */
  public static function sharesLoop(mixed $consumerStamp, mixed $sourceStamp): ?bool {
    $consumer = self::rounds($consumerStamp);
    $source = self::rounds($sourceStamp);
    if ($consumer === NULL || $source === NULL) {
      return NULL;
    }

    foreach ($consumer as $loopId => $round) {
      if (array_key_exists($loopId, $source)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Reads a stored stamp as loop id => round, or NULL when it cannot be read.
   *
   * Keys are cast to string rather than type-checked: PHP coerces a
   * numeric-string array key to int, and loop ids are head NODE ids, which the
   * editor generates as "1", "2" by default. An `is_string()` guard would drop
   * every loop of exactly the workflows least likely to be hand-authored.
   *
   * Rounds are the opposite — strict. A round that is not an integer is not a
   * round, and guessing one would either gate a job that should run or release
   * one that should wait. NULL is returned for the whole stamp rather than for
   * the offending entry, because a partially-read stamp compares against a
   * different loop set than the one the job was actually stamped with.
   *
   * @param mixed $stamp
   *   The stored metadata value.
   *
   * @return array<string, int>|null
   *   The rounds, in stored (containment) order, or NULL when the value is not
   *   a stamp or holds a round that is not an integer.
   */
  private static function rounds(mixed $stamp): ?array {
    if (!is_array($stamp)) {
      return NULL;
    }

    $rounds = [];
    foreach ($stamp as $loopId => $round) {
      if (!is_int($round)) {
        return NULL;
      }
      $rounds[(string) $loopId] = $round;
    }

    return $rounds;
  }

}
