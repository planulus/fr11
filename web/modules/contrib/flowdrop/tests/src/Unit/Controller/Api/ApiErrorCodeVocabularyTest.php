<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Controller\Api;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the `error_code` vocabulary API-8 publishes across the API doors.
 *
 * A code names a *condition*, not a door: an exception that carries its own
 * `error_code` (via {@see \Drupal\flowdrop\Exception\RefusalCodeInterface})
 * owns the code for whatever condition it represents, and every door that
 * catches it relays whatever the exception publishes. A door mints a code
 * of its own only for a condition genuinely specific to it, and does so on
 * a dedicated `*ErrorCode` class under that module's `src/Api/` — never on
 * the controller. `ApiErrorCode` (`src/Controller/Api/ApiErrorCode.php`) is
 * the one exception: the reasons that mean the same thing at every door.
 *
 * A controller relays a code; it does not mint one. `public const` values
 * that used to live on controllers (`ERROR_*`) moved to their module's
 * `*ErrorCode` class for exactly this reason —
 * {@see self::testControllersDeclareNoScreamingSnakeConstants()} holds the
 * line.
 *
 * The vocabulary is deliberately distributed across those `*ErrorCode`
 * classes and `ApiErrorCode`. A distributed vocabulary has exactly one
 * failure mode worth automating against: two owners minting the same
 * string for different reasons, or one owner shadowing a shared code with a
 * door-local meaning. Nothing about a `public const` stops either, so this
 * test is the executable grep.
 *
 * It does NOT check that every refusal carries a code. That is the
 * migration's job, door by door, and a test asserting it now would be red
 * for every unmigrated door — an alarm nobody can act on until the door's
 * turn comes. What is pinned here is that the codes which DO exist stay
 * coherent as the migration adds more.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(ApiErrorCode::class)]
final class ApiErrorCodeVocabularyTest extends UnitTestCase {

  /**
   * Matches a published refusal-code constant on an `*ErrorCode` class.
   *
   * No `ERROR_` prefix is required: opting into this vocabulary is opting
   * into the class, not into a naming convention on the constant.
   */
  private const CODE_CONSTANT = '/\bpublic const ([A-Z][A-Z0-9_]*)\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/';

  /**
   * The shared codes are screaming snake, and each names itself.
   *
   * A constant whose value differs from its name is how a code silently
   * gets re-pointed: the constant keeps its meaning to a reader while the
   * string on the wire changes under a client comparing it with `===`.
   * Requiring the two to match makes that edit visible in the diff.
   */
  public function testSharedCodesAreScreamingSnakeAndNameThemselves(): void {
    $constants = $this->sharedCodes();
    $this->assertNotEmpty($constants, 'The shared vocabulary is empty.');

    foreach ($constants as $name => $value) {
      $this->assertMatchesRegularExpression('/^[A-Z][A-Z0-9_]*$/', $value, $name);
      $this->assertSame($name, $value, sprintf(
        'ApiErrorCode::%s publishes "%s". A shared code names itself, so the wire value and the constant cannot drift.',
        $name,
        $value,
      ));
    }
  }

  /**
   * No door mints a code the shared vocabulary already publishes.
   *
   * A door-local `NOT_FOUND` would be indistinguishable on the wire from the
   * shared one while meaning whatever that door decided — the exact
   * ambiguity a code exists to remove. Either the reason is shared and the
   * door uses ApiErrorCode, or it is not and the code needs its own name.
   */
  public function testNoDoorShadowsSharedCode(): void {
    $shared = array_flip($this->sharedCodes());

    foreach ($this->doorCodes() as [$file, $name, $value]) {
      $this->assertArrayNotHasKey($value, $shared, sprintf(
        '%s publishes %s = "%s", which ApiErrorCode already owns. Use the shared constant, or name the door-specific reason something else.',
        $this->relative($file),
        $name,
        $value,
      ));
    }
  }

  /**
   * Every code value has exactly one declaring constant across the vocabulary.
   *
   * The signal API's `PIPELINE_TERMINAL` means one pipeline state. If a
   * second class published the same string for its own reason, a client
   * branching on it would be right at one door and wrong at the other, with
   * nothing to tell the two apart. Uniqueness is checked across every
   * `*ErrorCode` class and `ApiErrorCode` together — not merely within one
   * class — because that is the scope a client sees on the wire.
   */
  public function testDoorCodesAreUniqueAcrossDoors(): void {
    $owners = [];
    foreach ($this->doorCodes() as [$file, $name, $value]) {
      $owners[$value][] = sprintf('%s::%s', $this->relative($file), $name);
    }

    $collisions = array_filter($owners, static fn (array $sites): bool => count($sites) > 1);
    $this->assertSame([], $collisions, sprintf(
      "A refusal code has more than one owner:\n%s",
      print_r($collisions, TRUE),
    ));
  }

  /**
   * Every door code is screaming snake, like the three already published.
   *
   * The `details[].code` vocabulary is a different key with its own history
   * — `ValidationResult` publishes `version_mismatch` — and is deliberately
   * not unified with this one. This check covers `error_code` only.
   */
  public function testDoorCodesAreScreamingSnake(): void {
    foreach ($this->doorCodes() as [$file, $name, $value]) {
      $this->assertMatchesRegularExpression(
        '/^[A-Z][A-Z0-9_]*$/',
        $value,
        sprintf('%s::%s publishes "%s".', $this->relative($file), $name, $value),
      );
    }
  }

  /**
   * The three codes published before this class existed are still published.
   *
   * They are on the wire and `@flowdrop/flowdrop` reads them. A refactor that
   * folds them into the shared vocabulary would change their spelling; this
   * says they cannot move.
   */
  public function testTheFirstPublishedCodesAreUnchanged(): void {
    $byValue = [];
    foreach ($this->doorCodes() as [, , $value]) {
      $byValue[$value] = TRUE;
    }

    foreach (['PIPELINE_TERMINAL', 'INWARD_SIGNAL_ALREADY_PENDING', 'NO_ACTIVE_PAUSE'] as $published) {
      $this->assertArrayHasKey($published, $byValue, sprintf(
        '"%s" was published before the shared vocabulary existed and cannot be withdrawn or respelled.',
        $published,
      ));
    }
  }

  /**
   * No controller declares a screaming-snake `public const` of its own.
   *
   * A controller is not an API surface for this vocabulary: it relays a
   * code an exception carries, or reads one off `ApiErrorCode` or its
   * module's `*ErrorCode` class. A `public const FOO = 'FOO';` back on a
   * controller is exactly how this migration's problem re-grows — a code
   * with no single declaring owner, invisible to
   * {@see self::testDoorCodesAreUniqueAcrossDoors()} because that scan
   * never looks at controllers in the first place.
   */
  public function testControllersDeclareNoScreamingSnakeConstants(): void {
    $found = FALSE;
    $offenders = [];
    foreach ($this->controllerFiles() as $file) {
      $found = TRUE;
      $code = (string) file_get_contents($file);
      if (preg_match_all(self::CODE_CONSTANT, $code, $matches, PREG_SET_ORDER) === 0) {
        continue;
      }
      foreach ($matches as $match) {
        $offenders[] = sprintf('%s::%s = "%s"', $this->relative($file), $match[1], $match[2]);
      }
    }

    $this->assertTrue($found, 'No controller files found — the scan roots are wrong.');
    $this->assertSame([], $offenders, sprintf(
      "Controllers relay a code; they do not mint one — move each to a module `src/Api/*ErrorCode.php` class:\n%s",
      implode("\n", $offenders),
    ));
  }

  /**
   * The shared vocabulary, as constant name => published code.
   *
   * @return array<string, string>
   *   The codes ApiErrorCode publishes.
   */
  private function sharedCodes(): array {
    $codes = [];
    foreach ((new \ReflectionClass(ApiErrorCode::class))->getConstants() as $name => $value) {
      $this->assertIsString($value, $name);
      $codes[$name] = $value;
    }
    return $codes;
  }

  /**
   * Every refusal-code constant declared on a door-owned `*ErrorCode` class.
   *
   * @return \Generator<int, array{0: string, 1: string, 2: string}>
   *   Tuples of absolute file path, constant name and published value.
   */
  private function doorCodes(): \Generator {
    $found = FALSE;
    foreach ($this->errorCodeFiles() as $file) {
      $code = (string) file_get_contents($file);
      if (preg_match_all(self::CODE_CONSTANT, $code, $matches, PREG_SET_ORDER) === 0) {
        continue;
      }
      foreach ($matches as $match) {
        $found = TRUE;
        yield [$file, $match[1], $match[2]];
      }
    }

    if (!$found) {
      $this->fail('No door refusal codes found — the scan roots are wrong.');
    }
  }

  /**
   * Yields every `*ErrorCode.php` file under a module's `src/Api/`.
   *
   * Deliberately excludes the shared `src/Controller/Api/ApiErrorCode.php`
   * class: that file is the OTHER side of
   * {@see self::testNoDoorShadowsSharedCode()}'s comparison
   * ({@see self::sharedCodes()}), not a door. Folding it into this scan too
   * would make every shared code shadow itself.
   *
   * @return \Generator<int, string>
   *   Absolute file paths, sorted for a stable comparison.
   */
  private function errorCodeFiles(): \Generator {
    $directories = array_merge(
      [$this->moduleRoot() . '/src/Api'],
      glob($this->moduleRoot() . '/modules/*/src/Api', GLOB_ONLYDIR) ?: [],
    );
    sort($directories);

    $files = [];
    foreach ($directories as $directory) {
      if (!is_dir($directory)) {
        continue;
      }
      $found = glob($directory . '/*ErrorCode.php') ?: [];
      sort($found);
      $files = array_merge($files, $found);
    }

    sort($files);
    yield from $files;
  }

  /**
   * Yields every production controller file of the module and its submodules.
   *
   * Excludes `*ErrorCode.php` files: `src/Controller/Api/ApiErrorCode.php`
   * is the shared vocabulary's historical home, not a controller, and is
   * covered by {@see self::sharedCodes()} instead. Every other
   * `*ErrorCode.php` class lives under a module's `src/Api/`, never under
   * `src/Controller/`, so this exclusion only ever matches that one file —
   * named the same way as a matter of self-documentation.
   *
   * @return \Generator<int, string>
   *   Absolute file paths, sorted for a stable comparison.
   */
  private function controllerFiles(): \Generator {
    $directories = array_merge(
      [$this->moduleRoot() . '/src/Controller'],
      glob($this->moduleRoot() . '/modules/*/src/Controller', GLOB_ONLYDIR) ?: [],
    );
    sort($directories);

    foreach ($directories as $directory) {
      if (!is_dir($directory)) {
        continue;
      }
      $files = [];
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
      );
      foreach ($iterator as $file) {
        if (
          $file instanceof \SplFileInfo
          && $file->getExtension() === 'php'
          && !str_ends_with($file->getFilename(), 'ErrorCode.php')
        ) {
          $files[] = $file->getPathname();
        }
      }
      sort($files);
      yield from $files;
    }
  }

  /**
   * The module root directory.
   *
   * @return string
   *   An absolute path.
   */
  private function moduleRoot(): string {
    return dirname(__DIR__, 5);
  }

  /**
   * A module-relative path, for a failure message that is worth reading.
   *
   * @param string $file
   *   An absolute file path.
   *
   * @return string
   *   The path relative to the module root.
   */
  private function relative(string $file): string {
    return str_replace($this->moduleRoot() . '/', '', $file);
  }

}
