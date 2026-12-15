<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\DTO;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the production call sites of WorkflowDTO::fromArray().
 *
 * The factory is a LOSSY read/execution-path normalizer: it prunes dangling
 * edges, mints ids for id-less edges, merges node-type config defaults under
 * the stored config, and re-keys nodes and edges by id (so duplicates
 * collapse). Every one of those repairs is correct for a run or a report and
 * WRONG for the save/validate/mutate boundary, which must see the raw stored
 * shape in order to report the very conditions this factory silently fixes.
 *
 * The boundary is therefore a call-site invariant, not something a runtime
 * assertion can express — hence this executable grep. If a fifth call site
 * appears (especially one on the write path) this goes red so the STORE-10
 * registry row is re-examined in the same commit, never silently.
 *
 * Covers spec-registry: STORE-10 (read/execute-path only — exactly four
 * production call sites).
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class WorkflowDtoFromArrayCallSiteTest extends UnitTestCase {

  /**
   * The sanctioned call sites and how many calls each may make, sorted.
   *
   * Four services, five calls: `WorkflowCompiler` calls the factory from both
   * arms of one branch. CMP-2 made the DTO entry point re-derive from
   * `getRawData()`, so the enriching arm builds a fresh DTO while the
   * resolver-less arm still normalizes a raw array — one service, one
   * decision, two expressions. Counting expressions rather than services is
   * what this test used to do, and it went red for a change STORE-10 permits.
   *
   * The per-file count still catches what matters: a new call in an existing
   * sanctioned file is as much a STORE-10 question as a call in a new one,
   * and a bare service list would wave it through.
   */
  private const CALL_SITES = [
    'modules/flowdrop_pipeline/src/Service/JobGenerationService.php' => 1,
    'modules/flowdrop_runtime/src/Service/Compiler/WorkflowCompiler.php' => 2,
    'modules/flowdrop_runtime/src/Service/Orchestrator/SynchronousOrchestrator.php' => 1,
    'modules/flowdrop_runtime/src/Service/Tool/ToolCollectionFactory.php' => 1,
    'modules/flowdrop_runtime/src/Service/Tool/ToolPlanBuilder.php' => 1,
    'modules/flowdrop_stategraph/src/Service/StateGraphOrchestrator.php' => 1,
    'modules/flowdrop_workflow_executor/src/Service/WorkflowLauncher.php' => 1,
  ];

  /**
   * Only the four read/execute-path services call the factory.
   */
  public function testFromArrayIsCalledOnlyOnTheReadAndExecutePaths(): void {
    $root = $this->moduleRoot();
    $callers = [];
    foreach ($this->productionPhpFiles($root) as $file) {
      $code = $this->withoutComments((string) file_get_contents($file));
      $hits = preg_match_all('/WorkflowDTO::fromArray\s*\(/', $code);
      if ($hits > 0) {
        $callers[substr($file, strlen($root) + 1)] = $hits;
      }
    }
    ksort($callers);

    $this->assertSame(self::CALL_SITES, $callers, 'STORE-10 is out of date: WorkflowDTO::fromArray() is no longer called exactly where the four read/execute-path services call it. If the new caller is on the save/validate path, it is a defect — the write boundary must see the raw stored shape. If it is a second call inside a sanctioned service, decide whether STORE-10 permits it, then update the specification-registry row and this constant in the same commit.');
  }

  /**
   * The module root directory.
   */
  private function moduleRoot(): string {
    return dirname(__DIR__, 4);
  }

  /**
   * Strips comments so a docblock mention is not read as a call.
   *
   * Several classes reference `WorkflowDTO::fromArray()` in prose to explain
   * why they do (or do not) normalize through it; only real calls count.
   *
   * @param string $code
   *   The PHP source.
   *
   * @return string
   *   The source with comment tokens removed.
   */
  private function withoutComments(string $code): string {
    $stripped = '';
    foreach (token_get_all($code) as $token) {
      if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
        continue;
      }
      $stripped .= is_array($token) ? $token[1] : $token;
    }
    return $stripped;
  }

  /**
   * Yields every production PHP file of the module and its submodules.
   *
   * @param string $root
   *   The module root directory.
   *
   * @return \Generator<int, string>
   *   Absolute file paths.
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
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
      );
      foreach ($iterator as $file) {
        if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
          $found = TRUE;
          yield $file->getPathname();
        }
      }
    }

    if (!$found) {
      $this->fail('No production PHP files found — the scan roots are wrong.');
    }
  }

}
