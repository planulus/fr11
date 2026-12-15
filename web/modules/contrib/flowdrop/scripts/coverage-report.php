<?php

/**
 * @file
 * Prints coverage tables from a Clover XML report.
 *
 * Usage:
 *   php scripts/coverage-report.php coverage/clover.xml [roles.html]
 *   php scripts/coverage-report.php coverage/clover.xml --check
 *   php scripts/coverage-report.php coverage/clover.xml --update-floor.
 *
 * Three views, most important first:
 * 1. By architectural role — separates business logic (processors, services,
 *    controllers) from Drupal boilerplate (forms, list builders, hooks),
 *    where low coverage is expected and low-risk.
 * 2. Top impactful gaps — logic-kind files ranked by uncovered statements.
 * 3. By module — the blended per-module totals.
 *
 * With a second argument, also writes the same views as an HTML page whose
 * file rows link into PHPUnit's per-file HTML report (assumed to live in an
 * html/ directory next to the output file).
 *
 * --check turns the logic-kind total into a non-decreasing ratchet: it fails
 * when that number drops below the committed floor in coverage-floor.txt. A
 * ratchet rather than a fixed threshold, because a fixed floor either sits so
 * low it never fires or blocks unrelated work; this way each wave's gain
 * becomes permanent and costs nothing to maintain. --update-floor rewrites the
 * floor after a wave lands, and refuses to lower it.
 */

declare(strict_types=1);

$flags = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => str_starts_with($a, '--')));
$paths = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => !str_starts_with($a, '--')));

$checkMode = in_array('--check', $flags, TRUE);
$updateFloor = in_array('--update-floor', $flags, TRUE);
$unknown = array_diff($flags, ['--check', '--update-floor']);
if ($unknown !== []) {
  fwrite(STDERR, 'Unknown option: ' . implode(' ', $unknown) . "\n");
  exit(2);
}

if ($paths === [] || !is_file($paths[0])) {
  fwrite(STDERR, "Usage: php scripts/coverage-report.php <clover.xml> [<roles.html>] [--check|--update-floor]\n");
  exit(1);
}

// The committed value the ratchet compares against, as a percentage.
$floorFile = dirname(__DIR__) . '/coverage-floor.txt';
// Measurement jitter (opcode caching, test order) moves the last digit without
// anyone touching a test, so the ratchet ignores a drop this small.
$tolerance = 0.1;

$clover = @simplexml_load_file($paths[0]);
if ($clover === FALSE) {
  fwrite(STDERR, "Could not parse {$paths[0]} as XML.\n");
  exit(1);
}

// Role patterns, first match wins. The boolean marks business-logic kinds
// whose gaps are worth acting on; the rest is framework boilerplate that
// mostly breaks loudly in manual use.
$kinds = [
  '~/src/Plugin/FlowDropNodeProcessor/~' => ['Node processors', TRUE],
  '~/src/Service/~' => ['Services', TRUE],
  '~/src/Controller/~' => ['Controllers (API + admin)', TRUE],
  '~/src/(DTO|Enum|ValueObject)/~' => ['DTOs / enums', TRUE],
  '~/src/Entity/~' => ['Entities', TRUE],
  '~/src/Form/~' => ['Forms', FALSE],
  '~/src/(ListBuilder|Routing|Hook|EventSubscriber|Access)/~' => ['ListBuilders/Hooks/Routing/Subscribers', FALSE],
  '~/src/(Drush|Command)~' => ['Drush commands', FALSE],
  '~/src/Plugin/~' => ['Other plugins', TRUE],
];

$byKind = [];
$byModule = [];
$files = [];
foreach ($clover->xpath('//file') as $file) {
  $path = (string) $file['name'];
  $metrics = $file->metrics;
  $total = (int) $metrics['statements'];
  $covered = (int) $metrics['coveredstatements'];

  $kind = 'Other src';
  $logic = TRUE;
  foreach ($kinds as $re => [$label, $isLogic]) {
    if (preg_match($re, $path)) {
      [$kind, $logic] = [$label, $isLogic];
      break;
    }
  }
  $byKind[$kind]['total'] = ($byKind[$kind]['total'] ?? 0) + $total;
  $byKind[$kind]['covered'] = ($byKind[$kind]['covered'] ?? 0) + $covered;
  $byKind[$kind]['logic'] = $logic;

  $module = preg_match('~/modules/(flowdrop_[a-z0-9_]+)/~', $path, $m)
    ? $m[1]
    : 'flowdrop (root)';
  $byModule[$module]['total'] = ($byModule[$module]['total'] ?? 0) + $total;
  $byModule[$module]['covered'] = ($byModule[$module]['covered'] ?? 0) + $covered;

  $files[] = [
    'path' => preg_replace('~^.*?((?:modules|src)/)~', '$1', $path),
    'kind' => $kind,
    'logic' => $logic,
    'total' => $total,
    'covered' => $covered,
    'uncovered' => $total - $covered,
    'pct' => $total ? 100 * $covered / $total : 0,
  ];
}

if (!$byKind) {
  fwrite(STDERR, "No files found in the Clover report.\n");
  exit(1);
}

$pct = static fn(array $c): float => $c['total'] ? 100 * $c['covered'] / $c['total'] : 0;

uasort($byKind, static fn(array $a, array $b): int => [$b['logic'], $pct($b)] <=> [$a['logic'], $pct($a)]);
uasort($byModule, static fn(array $a, array $b): int => $pct($b) <=> $pct($a));

$logicTotals = ['covered' => 0, 'total' => 0];
foreach ($byKind as $counts) {
  if ($counts['logic']) {
    $logicTotals['covered'] += $counts['covered'];
    $logicTotals['total'] += $counts['total'];
  }
}
$sum = ['covered' => 0, 'total' => 0];
foreach ($byModule as $counts) {
  $sum['covered'] += $counts['covered'];
  $sum['total'] += $counts['total'];
}
$gaps = array_values(array_filter($files, static fn(array $f): bool => $f['logic'] && $f['uncovered'] > 0));
usort($gaps, static fn(array $a, array $b): int => $b['uncovered'] <=> $a['uncovered']);

// --- View 1: by architectural role, logic kinds first. ---
echo "Coverage by architectural role (logic kinds first — act on these):\n";
printf("%-44s  %8s  %8s  %7s\n", 'Kind', 'Covered', 'Total', '%');
echo str_repeat('-', 72), "\n";
$boilerplateShown = FALSE;
foreach ($byKind as $name => $counts) {
  if (!$counts['logic'] && !$boilerplateShown) {
    echo str_repeat('-', 72), "  (boilerplate below)\n";
    $boilerplateShown = TRUE;
  }
  printf("%-44s  %8d  %8d  %6.1f%%\n", $name, $counts['covered'], $counts['total'], $pct($counts));
}
echo str_repeat('-', 72), "\n";
printf("%-44s  %8d  %8d  %6.1f%%\n", 'LOGIC KINDS (the number that matters)', $logicTotals['covered'], $logicTotals['total'], $pct($logicTotals));

// --- View 2: top impactful gaps. ---
echo "\nTop 20 impactful gaps (logic kinds, by uncovered statements):\n";
printf("%-86s  %6s  %5s\n", 'File', 'uncov', '%');
foreach (array_slice($gaps, 0, 20) as $f) {
  printf("%-86s  %6d  %4.0f%%\n", $f['path'], $f['uncovered'], $f['pct']);
}

// --- View 3: by module (blended, includes boilerplate). ---
echo "\nBy module (blended, includes boilerplate):\n";
$width = max(array_map('strlen', array_keys($byModule)));
printf("%-{$width}s  %8s  %8s  %7s\n", 'Module', 'Covered', 'Total', '%');
echo str_repeat('-', $width + 29), "\n";
foreach ($byModule as $name => $counts) {
  printf("%-{$width}s  %8d  %8d  %6.1f%%\n", $name, $counts['covered'], $counts['total'], $pct($counts));
}
echo str_repeat('-', $width + 29), "\n";
printf("%-{$width}s  %8d  %8d  %6.1f%%\n", 'TOTAL (statements)', $sum['covered'], $sum['total'], $pct($sum));

// --- Optional HTML output. ---
if (isset($paths[1])) {
  $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES);
  $link = static fn(array $f): string => '<a href="html/' . $h($f['path']) . '.html">' . $h($f['path']) . '</a>';
  $row = static fn(array $cells, string $tag = 'td'): string => "<tr><{$tag}>" . implode("</{$tag}><{$tag} class=\"n\">", $cells) . "</{$tag}></tr>";

  $out = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
  $out .= '<title>FlowDrop coverage by role</title><style>';
  $out .= 'body{font:14px/1.5 system-ui,sans-serif;margin:2rem auto;max-width:70rem;padding:0 1rem;color:#222}';
  $out .= 'table{border-collapse:collapse;margin:0 0 2rem;width:100%}';
  $out .= 'th,td{padding:.3rem .8rem;border-bottom:1px solid #ddd;text-align:left}';
  $out .= 'td.n,th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}';
  $out .= 'tr.total td{font-weight:700;border-top:2px solid #888}';
  $out .= 'tr.divider td{color:#777;font-style:italic;background:#f5f5f5}';
  $out .= 'summary{cursor:pointer;font-weight:600;margin:.5rem 0}';
  $out .= 'h1{font-size:1.4rem}h2{font-size:1.1rem;margin-top:2.5rem}p.meta{color:#666}';
  $out .= '</style></head><body>';
  $out .= '<h1>FlowDrop coverage by architectural role</h1>';
  $out .= '<p class="meta">Generated ' . date('Y-m-d H:i') . ' from ' . $h($paths[0]) . '. Statement coverage, Unit+Kernel suites. File links open PHPUnit\'s line-by-line HTML report.</p>';

  $out .= '<h2>By role — logic kinds first, boilerplate below the divider</h2><table>';
  $out .= $row(['Kind', 'Covered', 'Total', '%'], 'th');
  $boilerplateShown = FALSE;
  foreach ($byKind as $name => $counts) {
    if (!$counts['logic'] && !$boilerplateShown) {
      $out .= '<tr class="divider"><td colspan="4">Drupal boilerplate — low coverage expected, low risk</td></tr>';
      $boilerplateShown = TRUE;
    }
    $out .= $row([$h($name), (string) $counts['covered'], (string) $counts['total'], sprintf('%.1f%%', $pct($counts))]);
  }
  $logicCells = [
    'LOGIC KINDS (the number that matters)',
    (string) $logicTotals['covered'],
    (string) $logicTotals['total'],
    sprintf('%.1f%%', $pct($logicTotals)),
  ];
  $out .= '<tr class="total">' . substr($row($logicCells), 4);
  $out .= '</table>';

  $out .= '<h2>Top 50 impactful gaps (logic kinds, by uncovered statements)</h2><table>';
  $out .= $row(['File', 'Kind', 'Uncovered', '%'], 'th');
  foreach (array_slice($gaps, 0, 50) as $f) {
    $out .= '<tr><td>' . $link($f) . '</td><td>' . $h($f['kind']) . '</td><td class="n">' . $f['uncovered'] . '</td><td class="n">' . sprintf('%.0f%%', $f['pct']) . '</td></tr>';
  }
  $out .= '</table>';

  $out .= '<h2>All files per logic kind</h2>';
  foreach ($byKind as $name => $counts) {
    if (!$counts['logic']) {
      continue;
    }
    $kindFiles = array_values(array_filter($files, static fn(array $f): bool => $f['kind'] === $name));
    usort($kindFiles, static fn(array $a, array $b): int => $b['uncovered'] <=> $a['uncovered']);
    $out .= '<details><summary>' . $h($name) . sprintf(' — %.1f%% (%d files)', $pct($counts), count($kindFiles)) . '</summary><table>';
    $out .= $row(['File', 'Covered', 'Total', '%'], 'th');
    foreach ($kindFiles as $f) {
      $out .= '<tr><td>' . $link($f) . '</td><td class="n">' . $f['covered'] . '</td><td class="n">' . $f['total'] . '</td><td class="n">' . sprintf('%.0f%%', $f['pct']) . '</td></tr>';
    }
    $out .= '</table></details>';
  }

  $out .= '<h2>By module (blended, includes boilerplate)</h2><table>';
  $out .= $row(['Module', 'Covered', 'Total', '%'], 'th');
  foreach ($byModule as $name => $counts) {
    $out .= $row([$h($name), (string) $counts['covered'], (string) $counts['total'], sprintf('%.1f%%', $pct($counts))]);
  }
  $sumCells = [
    'TOTAL (statements)',
    (string) $sum['covered'],
    (string) $sum['total'],
    sprintf('%.1f%%', $pct($sum)),
  ];
  $out .= '<tr class="total">' . substr($row($sumCells), 4);
  $out .= '</table></body></html>';

  file_put_contents($paths[1], $out);
  echo "\nHTML role view: {$paths[1]}\n";
}

// --- The ratchet: logic-kind coverage may not fall below the floor. ---
if (!$checkMode && !$updateFloor) {
  exit(0);
}

$measured = $pct($logicTotals);
$committed = is_file($floorFile) ? (float) trim((string) file_get_contents($floorFile)) : NULL;

if ($updateFloor) {
  if ($committed !== NULL && $measured < $committed) {
    printf("\nRefusing to lower the floor: measured %.1f%% < committed %.1f%%.\n", $measured, $committed);
    printf("A ratchet only moves up. Fix the coverage regression instead.\n");
    exit(1);
  }
  file_put_contents($floorFile, sprintf("%.1f\n", $measured));
  printf("\nCoverage floor updated: %s -> %.1f%%\n", $committed === NULL ? 'unset' : sprintf('%.1f%%', $committed), $measured);
  exit(0);
}

if ($committed === NULL) {
  fwrite(STDERR, "\nNo committed floor at $floorFile — run --update-floor once to seed it.\n");
  exit(2);
}

printf("\nLogic-kind coverage: %.1f%%  (floor %.1f%%, tolerance %.1fpp)\n", $measured, $committed, $tolerance);
if ($measured < $committed - $tolerance) {
  printf("FAIL: coverage dropped %.1fpp below the committed floor.\n", $committed - $measured);
  exit(1);
}
if ($measured > $committed + $tolerance) {
  printf("Coverage is %.1fpp above the floor — run --update-floor to bank it.\n", $measured - $committed);
}
exit(0);
