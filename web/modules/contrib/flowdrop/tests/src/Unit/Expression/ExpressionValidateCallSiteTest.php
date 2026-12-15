<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Expression;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the production call sites of the expression validation surface.
 *
 * Covers spec-registry: LANG-5 (evaluator validate() has exactly one
 * production call site — the save-time WorkflowValidator (R11);
 * getSyntaxHint() remains caller-less).
 *
 * Until R11 landed, every evaluator shipped a validate() and a
 * getSyntaxHint() that nothing in production called — the predecessor of
 * this test (ExpressionValidateDormancyTest) pinned that dormancy and was
 * designed to go red when save-time validation arrived. It has: the
 * WorkflowValidator now syntax-checks configured expressions at save. This
 * test is the executable grep for the new contract — validate() is called
 * from exactly that one place, and getSyntaxHint() is still dormant. If a
 * second caller appears or the validator's call disappears, this goes red
 * so the LANG-5 registry row is updated in the same commit, never silently.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class ExpressionValidateCallSiteTest extends UnitTestCase {

  /**
   * Call-site patterns for the validation surface, with a label each.
   *
   * The getSyntaxHint() method is unique to the evaluator interface, so any
   * call is a hit. validate() is a common method name, so only receivers
   * that are recognizably expression evaluators are matched: a variable
   * named after the evaluator, or a chained getEvaluator()->validate().
   */
  private const VALIDATE_PATTERNS = [
    'evaluator validate() call' => '/\$\w*evaluator\w*\s*->\s*validate\s*\(/i',
    'getEvaluator()->validate() chain' => '/getEvaluator\s*\([^)]*\)\s*->\s*validate\s*\(/',
  ];

  private const SYNTAX_HINT_PATTERN = '/(?:->|::)\s*getSyntaxHint\s*\(/';

  /**
   * The one sanctioned validate() call site, relative to the module root.
   */
  private const VALIDATOR = 'modules/flowdrop_workflow/src/Service/WorkflowValidator.php';

  /**
   * Asserts validate() is called by the save-time validator and nowhere else.
   */
  public function testValidateIsCalledExactlyFromTheWorkflowValidator(): void {
    $root = $this->moduleRoot();
    $callers = [];
    foreach ($this->productionPhpFiles($root) as $file) {
      $code = (string) file_get_contents($file);
      foreach (self::VALIDATE_PATTERNS as $pattern) {
        if (preg_match($pattern, $code) === 1) {
          $callers[] = substr($file, strlen($root) + 1);
          break;
        }
      }
    }

    $this->assertSame([self::VALIDATOR], $callers, 'LANG-5 is out of date: evaluator validate() is no longer called from exactly the save-time WorkflowValidator (R11). Update the specification-registry row (and this test) in the same commit.');
  }

  /**
   * Asserts getSyntaxHint() still has zero production callers.
   */
  public function testGetSyntaxHintHasNoProductionCallers(): void {
    $callers = [];
    $root = $this->moduleRoot();
    foreach ($this->productionPhpFiles($root) as $file) {
      if (preg_match(self::SYNTAX_HINT_PATTERN, (string) file_get_contents($file)) === 1) {
        $callers[] = substr($file, strlen($root) + 1);
      }
    }

    $this->assertSame([], $callers, 'LANG-5 is out of date: production code now calls getSyntaxHint(). Update the specification-registry row (and this test) in the same commit.');
  }

  /**
   * The module root directory.
   */
  private function moduleRoot(): string {
    return dirname(__DIR__, 4);
  }

  /**
   * Yields every production PHP file of the module and its submodules.
   *
   * Production means the root src/ tree and each submodule's src/ tree;
   * tests live under tests/ and modules/<name>/tests/ and are excluded
   * by construction.
   *
   * @param string $root
   *   The module root directory.
   *
   * @return \Generator<int, string>
   *   Absolute file paths, sorted for a stable comparison.
   */
  private function productionPhpFiles(string $root): \Generator {
    $directories = array_merge(
      [$root . '/src'],
      glob($root . '/modules/*/src', GLOB_ONLYDIR) ?: [],
    );
    sort($directories);

    $found = FALSE;
    foreach ($directories as $directory) {
      if (!is_dir($directory)) {
        continue;
      }
      $files = [];
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
      );
      foreach ($iterator as $file) {
        if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
          $files[] = $file->getPathname();
        }
      }
      sort($files);
      foreach ($files as $path) {
        $found = TRUE;
        yield $path;
      }
    }

    if (!$found) {
      $this->fail('No production PHP files found — the scan roots are wrong.');
    }
  }

}
