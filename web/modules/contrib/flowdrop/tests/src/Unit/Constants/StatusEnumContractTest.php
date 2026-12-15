<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Constants;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;

/**
 * Tests that the entity status vocabularies keep their string values.
 *
 * The four vocabularies are backed enums, but their backing values are the
 * strings written to entity fields and emitted in JSON and event payloads.
 * A changed value is a silent data migration, so every one is pinned here.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(JobStatus::class)]
#[CoversClass(PipelineStatus::class)]
#[CoversClass(SessionStatus::class)]
#[CoversClass(MessageStatus::class)]
class StatusEnumContractTest extends UnitTestCase {

  /**
   * Asserts the job status values are stable.
   *
   * Covers spec-registry: STORE-11 (status enum backing values are the
   * persisted strings).
   */
  public function testJobStatusValues(): void {
    $this->assertSame([
      'idle',
      'pending',
      'running',
      'completed',
      'failed',
      'cancelled',
      'skipped',
      'interrupted',
    ], array_column(JobStatus::cases(), 'value'));
  }

  /**
   * Asserts the pipeline status values are stable.
   *
   * Covers spec-registry: STORE-11 (status enum backing values are the
   * persisted strings).
   */
  public function testPipelineStatusValues(): void {
    $this->assertSame([
      'pending',
      'running',
      'completed',
      'failed',
      'cancelled',
      'paused',
    ], array_column(PipelineStatus::cases(), 'value'));
  }

  /**
   * Asserts the session status values are stable.
   *
   * Covers spec-registry: STORE-11 (status enum backing values are the
   * persisted strings).
   */
  public function testSessionStatusValues(): void {
    $this->assertSame([
      'idle',
      'running',
      'awaiting_input',
      'completed',
      'failed',
    ], array_column(SessionStatus::cases(), 'value'));
  }

  /**
   * Asserts the message status values are stable.
   *
   * Covers spec-registry: STORE-11 (status enum backing values are the
   * persisted strings).
   */
  public function testMessageStatusValues(): void {
    $this->assertSame([
      'pending',
      'processing',
      'awaiting_input',
      'completed',
      'failed',
      'cancelled',
    ], array_column(MessageStatus::cases(), 'value'));
  }

  /**
   * Asserts the helper sets survived the enum conversion as string lists.
   *
   * They feed entity-query conditions and `allowed_values` settings, so they
   * must keep yielding the persisted strings rather than enum instances.
   *
   * Covers spec-registry: STORE-11 (helpers return `->value` strings).
   */
  public function testHelpersReturnStrings(): void {
    $this->assertSame(['completed', 'failed', 'cancelled'], PipelineStatus::terminalStatuses());
    $this->assertSame(['completed', 'failed', 'cancelled'], MessageStatus::terminalStatuses());
    $this->assertSame(['idle', 'pending', 'running', 'interrupted'], JobStatus::activeStatuses());
    $this->assertSame(['time_budget', 'max_iterations'], PausedReason::budgetReasons());

    foreach ([JobStatus::class, PipelineStatus::class, SessionStatus::class, MessageStatus::class] as $enum) {
      $allowed = $enum::allowedValues();
      $this->assertSame(array_column($enum::cases(), 'value'), array_keys($allowed));
      $this->assertContainsOnlyString($allowed);
    }
  }

  /**
   * Asserts the session release status is Completed, with Idle still readable.
   *
   * Covers spec-registry: STORE-12 (session release status; legacy Idle read).
   */
  public function testSessionReleaseStatusIsCompleted(): void {
    $this->assertSame('completed', SessionStatus::Completed->value);
    // Idle stays in the vocabulary: it is the never-executed state, and rows
    // written before 2.x carry it meaning "turn finished".
    $this->assertSame('idle', SessionStatus::Idle->value);
  }

}
