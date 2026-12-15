<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_job\ErrorMessageSanitizer;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins what a stored failure message may contain (#3592447).
 *
 * The message travels in the same write as the status transition, so a
 * message the column refuses loses the transition; the sanitizer is what
 * makes that impossible for the causes it can see.
 *
 * Covers spec-registry: ERR-14 (a failure message is always storable)
 *
 * @group flowdrop_job
 */
#[Group('flowdrop_job')]
class ErrorMessageSanitizerTest extends UnitTestCase {

  /**
   * A well-formed message passes through unchanged.
   */
  public function testValidMessageIsUntouched(): void {
    $message = "Node failed: ████ (U+2588) and an emoji 🙂";
    $this->assertSame($message, ErrorMessageSanitizer::sanitize($message));
  }

  /**
   * Invalid UTF-8 (a multibyte character split by a byte cap) is repaired.
   */
  public function testInvalidUtf8IsMadeValid(): void {
    // "██" cut after four bytes: one whole █ plus the lead byte of the next.
    $split = substr("██", 0, 4) . "...";
    $this->assertFalse(mb_check_encoding($split, 'UTF-8'));

    $clean = ErrorMessageSanitizer::sanitize("Incorrect string value: '{$split}'");

    $this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
    $this->assertStringContainsString("█", $clean, 'Valid characters before the cut survive.');
    $this->assertStringContainsString("...", $clean, 'Text after the bad byte survives.');
  }

  /**
   * Drupal's database ExceptionHandler argument dump is dropped.
   *
   * The dump is the rejected data itself; storing it re-fails the store.
   */
  public function testDatabaseArgumentDumpIsDropped(): void {
    $message = "SQLSTATE[22007]: Invalid datetime format: 1366 Incorrect string value: '\\xE2...' for column `content` at row 1: "
      . "INSERT INTO \"flowdrop_session_message\" (content) VALUES (:db_insert_placeholder_0); Array\n(\n    [:db_insert_placeholder_0] => \xE2\x96...\n)\n";

    $clean = ErrorMessageSanitizer::sanitize($message);

    $this->assertStringStartsWith("SQLSTATE[22007]", $clean);
    $this->assertStringContainsString("INSERT INTO", $clean, 'The query itself is kept.');
    $this->assertStringNotContainsString("db_insert_placeholder_0] =>", $clean);
    $this->assertStringEndsWith("; [query arguments omitted]", $clean);
    $this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
  }

  /**
   * An oversized message is cut in bytes on a character boundary.
   */
  public function testOversizedMessageIsCappedOnCharacterBoundary(): void {
    // 3-byte characters, so the cap cannot fall on a boundary by accident.
    $message = str_repeat("█", ErrorMessageSanitizer::MAX_BYTES);

    $clean = ErrorMessageSanitizer::sanitize($message);

    $this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
    $this->assertStringEndsWith(ErrorMessageSanitizer::TRUNCATION_MARKER, $clean);
    $body = substr($clean, 0, -strlen(ErrorMessageSanitizer::TRUNCATION_MARKER));
    $this->assertLessThanOrEqual(ErrorMessageSanitizer::MAX_BYTES, strlen($body));
    $this->assertSame(0, strlen($body) % 3, 'The cut lands between characters.');
  }

  /**
   * A message exactly at the cap is not marked truncated.
   */
  public function testMessageAtTheCapIsNotTruncated(): void {
    $message = str_repeat("a", ErrorMessageSanitizer::MAX_BYTES);
    $this->assertSame($message, ErrorMessageSanitizer::sanitize($message));
  }

}
