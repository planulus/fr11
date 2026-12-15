<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Unit\Constants;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_job\Constants\JobStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that JobStatus partitions its vocabulary into active and terminal.
 *
 * Retention reads terminalStatuses() to decide which rows are finished, so
 * the two lists have to be a genuine partition: a status in neither would
 * make a row invisible to both the excluded count and the eligible count.
 *
 * @group flowdrop
 * @group flowdrop_job
 */
#[Group('flowdrop')]
#[Group('flowdrop_job')]
#[CoversClass(JobStatus::class)]
final class JobStatusTerminalTest extends UnitTestCase {

  /**
   * Tests the declared terminal statuses.
   */
  public function testTerminalStatuses(): void {
    $this->assertSame(
      ['completed', 'failed', 'cancelled', 'skipped'],
      JobStatus::terminalStatuses(),
    );
  }

  /**
   * Tests that terminal and active statuses partition the whole enum.
   */
  public function testTerminalAndActivePartitionTheVocabulary(): void {
    $terminal = JobStatus::terminalStatuses();
    $active = JobStatus::activeStatuses();
    $all = array_map(static fn (JobStatus $case): string => $case->value, JobStatus::cases());

    $this->assertSame([], array_intersect($terminal, $active), 'Terminal and active statuses overlap.');
    sort($all);
    $union = array_merge($terminal, $active);
    sort($union);
    $this->assertSame($all, $union, 'Terminal and active statuses do not cover the vocabulary.');
  }

}
