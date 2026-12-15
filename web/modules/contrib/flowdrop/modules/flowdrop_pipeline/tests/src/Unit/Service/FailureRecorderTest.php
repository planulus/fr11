<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Unit\Service;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\FailureRecorder;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Pins that a failure's status transition survives a failed save (#3592447).
 *
 * Covers spec-registry: ERR-15 (failure recording is fail-safe)
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
class FailureRecorderTest extends UnitTestCase {

  /**
   * The ordinary case: one save, the real message, nothing logged.
   */
  public function testFirstSaveSucceeds(): void {
    $pipeline = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $pipeline->expects($this->once())->method('markAsFailed')->with('boom')->willReturnSelf();

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->never())->method($this->anything());

    $saves = 0;
    $ok = $this->recorder($logger)->markFailed($pipeline, function () use (&$saves): void {
      $saves++;
    }, 'boom');

    $this->assertTrue($ok);
    $this->assertSame(1, $saves);
  }

  /**
   * A refused first save is retried with the generic message and lands.
   *
   * The cause travels to the logger under the `exception` context key, the
   * convention Drupal's logging stack (and every backtrace-keeping logger
   * built on it) reads.
   */
  public function testFailedSaveIsRetriedWithTheFallbackMessage(): void {
    $job = $this->createMock(FlowDropJobInterface::class);
    $job->method('id')->willReturn('42');
    $messages = [];
    $job->method('markAsFailed')->willReturnCallback(function (string $message) use (&$messages, $job) {
      $messages[] = $message;
      return $job;
    });
    $cause = new \DomainException('the node blew up');

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error')
      ->with($this->stringContains('retrying with a generic message'), $this->callback(
        fn (array $context): bool => $context['@kind'] === 'job'
          && $context['@id'] === '42'
          && $context['@class'] === \RuntimeException::class
          && $context['@original'] === "bad \xE2 bytes"
          && $context['exception'] === $cause,
      ));
    $logger->expects($this->never())->method('critical');

    $saves = 0;
    $ok = $this->recorder($logger)->markFailed($job, function () use (&$saves): void {
      if (++$saves === 1) {
        throw new \RuntimeException('Incorrect string value');
      }
    }, "bad \xE2 bytes", $cause);

    $this->assertTrue($ok);
    $this->assertSame(2, $saves);
    $this->assertSame(["bad \xE2 bytes", FailureRecorder::FALLBACK_MESSAGE], $messages);
  }

  /**
   * When both saves fail the recorder reports it and does NOT throw.
   *
   * The caller's remaining failure handling (events, snapshot, logs) and its
   * re-throw of the ORIGINAL exception must still run.
   */
  public function testTwoFailedSavesLogCriticalAndReturnFalse(): void {
    $pipeline = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $pipeline->method('id')->willReturn('7');
    $pipeline->expects($this->exactly(2))->method('markAsFailed')->willReturnSelf();

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error');
    $logger->expects($this->once())->method('critical')
      ->with($this->stringContains('could not be marked failed'), $this->callback(
        fn (array $context): bool => $context['@kind'] === 'Pipeline' && $context['@id'] === '7',
      ));

    $ok = $this->recorder($logger)->markFailed($pipeline, function (): void {
      throw new \LogicException('storage is gone');
    }, 'boom');

    $this->assertFalse($ok);
  }

  /**
   * Builds the recorder under test.
   */
  private function recorder(LoggerInterface $logger): FailureRecorderInterface {
    return new FailureRecorder($logger);
  }

}
