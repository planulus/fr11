<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_job\Constants\JobStatus;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the zeroed status summary the API payloads are built from.
 *
 * The enum is the authority on "every status in the vocabulary": the summary
 * is derived from the cases, so a new case cannot be forgotten by one of the
 * payload build paths.
 *
 * Covers spec-registry: PIPE-2 (one job_status_summary shape covering every
 * JobStatus case)
 * Covers spec-registry: PIPE-3 (the counting vocabulary is the enum)
 *
 * @group flowdrop_job
 */
#[Group('flowdrop_job')]
class JobStatusSummaryTest extends UnitTestCase {

  /**
   * The summary carries 'total' plus one zero counter per status.
   */
  public function testEmptySummaryCoversEveryCase(): void {
    $expected = array_merge(['total'], array_map(
      static fn (JobStatus $status): string => $status->value,
      JobStatus::cases(),
    ));

    $summary = JobStatus::emptySummary();

    $this->assertSame($expected, array_keys($summary));
    $this->assertSame(array_fill_keys($expected, 0), $summary);
  }

  /**
   * The interrupted status is part of the vocabulary the summary covers.
   *
   * It was the key the fallback build paths used to omit, which is what made
   * the payload shape depend on which branch produced it.
   */
  public function testInterruptedIsCovered(): void {
    $this->assertArrayHasKey(JobStatus::Interrupted->value, JobStatus::emptySummary());
  }

}
