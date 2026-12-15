<?php

/**
 * @file
 * Recomputes specification-registry coverage from the code, never by hand.
 *
 * Reads the rule tables in docs/development/specification-registry.md, reads
 * the `spec-registry: <ID>` tokens the tests bind themselves with, and reports
 * the scoreboard plus every disagreement between the two.
 *
 * The disagreements are the point. A rule marked ✅ with no test bound to it is
 * a claim nothing backs; a binding naming a rule that does not exist is a typo
 * or a renamed id. Both are silent until something looks.
 *
 * A token is not an assertion, though, and for a long time this script could
 * not tell the difference. Comparing the ✅ glyph against the presence of a
 * token verifies bookkeeping, not strength: a token in a docblock counts
 * whatever the annotated method asserts, a fixture may name four rules and
 * check one, an `Impl` citation may point at a line that no longer exists, and
 * a row may claim both DECIDED ("agreed, not built") and ✅ at once. Those four
 * drift classes are now checked here rather than trusted, so the guarantees the
 * registry makes about *itself* fail loudly instead of quietly:
 *
 *   - assertion proximity — a token on a test method whose body asserts nothing
 *   - fixture over-claim — a fixture covering more rules than it expects things
 *   - impl citations — every `file:line` resolves, in range, in this repo
 *   - DECIDED vs ✅ — a row cannot be both a target and a guarantee
 *
 * Usage (from the module root):
 *   php scripts/spec-coverage.php          # scoreboard + discrepancies
 *   php scripts/spec-coverage.php --check  # exit 1 if any discrepancy
 */

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

$root = dirname(__DIR__);
$registry = $root . '/docs/development/specification-registry.md';
$checkMode = in_array('--check', $argv, TRUE);

if (!is_file($registry)) {
  fwrite(STDERR, "Registry not found: $registry\n");
  exit(2);
}

// ---------------------------------------------------------------------------
// 0. Allowances, named rather than tolerated silently.
// ---------------------------------------------------------------------------
//
// Extensions an `Impl` citation may name without the file existing here: the
// runtime's other half lives in the fdnpm repository, so a TypeScript citation
// is a cross-repo pointer, not a broken one.
$crossRepoExtensions = ['ts', 'tsx'];

// ---------------------------------------------------------------------------
// 1. The rules, as declared by the registry's Part I/II tables.
// ---------------------------------------------------------------------------
$doc = (string) file_get_contents($registry);
$from = strpos($doc, '# Part I —');
$to = strpos($doc, '# Part III —');
if ($from === FALSE || $to === FALSE) {
  fwrite(STDERR, "Could not locate the Part I/II rule tables.\n");
  exit(2);
}

// Rule id => section, pinned status, whether it is labelled DECIDED, and the
// `Impl` cell it cites, as the registry declares them.
$rules = [];
$section = NULL;
foreach (explode("\n", substr($doc, $from, $to - $from)) as $line) {
  if (preg_match('/^## ((?:GR|RT)-[A-Z]+)/', $line, $m) === 1) {
    $section = $m[1];
    continue;
  }
  if ($section === NULL || !str_starts_with($line, '|')) {
    continue;
  }
  $cells = array_map('trim', explode('|', trim(trim($line), '|')));
  if (count($cells) < 3 || $cells[0] === 'ID' || trim($cells[0], '-: ') === '') {
    continue;
  }
  if (preg_match('/^([A-Z0-9][A-Za-z0-9.\/-]*)/', $cells[0], $m) !== 1) {
    continue;
  }
  // The verdict is the first status glyph in the Pinned column.
  $pinned = (string) end($cells);
  $status = '?';
  foreach (['✅', '◐', '❌', '—'] as $glyph) {
    $at = mb_strpos($pinned, $glyph);
    if ($at !== FALSE && ($status === '?' || $at < mb_strpos($pinned, $status))) {
      $status = $glyph;
    }
  }
  $rules[$m[1]] = [
    'section' => $section,
    'status' => $status,
    'decided' => str_contains($cells[1] ?? '', 'DECIDED'),
    'transitional' => str_contains($cells[1] ?? '', 'TRANSITIONAL'),
    'impl' => count($cells) >= 4 ? $cells[count($cells) - 2] : '',
  ];
}

// ---------------------------------------------------------------------------
// 2. The bindings, as declared by the tests themselves. Which files, not just
//    how many tokens: a rule bound by exactly one file is one deletion away
//    from being unpinned while this script still reports agreement.
// ---------------------------------------------------------------------------
// The bindings, as declared by the tests themselves. A token may bind a list
// (`spec-registry: SG-7, SG-17`, wrapping onto the next docblock line); every
// id in it binds. A list item must carry a digit, so the prose a comma leads
// into ("RT-GATE-1, expiry arm") is never read as an id.
$specIds = static function (string $text): array {
  $id = '[A-Z0-9][A-Za-z0-9.\/-]*(?<!\.)';
  $item = '[A-Z][A-Za-z.\/-]*[0-9][A-Za-z0-9.\/-]*(?<!\.)';
  preg_match_all('/spec-registry: (' . $id . '(?:,\s*(?:\*\s*)?' . $item . ')*)/', $text, $hits);
  $ids = [];
  foreach ($hits[1] as $list) {
    foreach (preg_split('/,\s*(?:\*\s*)?/', $list) ?: [] as $one) {
      $ids[] = $one;
    }
  }
  return $ids;
};

$bound = [];
$phpFiles = [];
$ymlFiles = [];
$dirs = array_filter([$root . '/modules', $root . '/tests'], 'is_dir');
foreach ($dirs as $dir) {
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
  foreach ($it as $file) {
    if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['php', 'yml'], TRUE)) {
      continue;
    }
    $contents = (string) file_get_contents($file->getPathname());
    if (!str_contains($contents, 'spec-registry:')) {
      continue;
    }
    if ($file->getExtension() === 'php') {
      $phpFiles[$file->getPathname()] = $contents;
    }
    else {
      $ymlFiles[$file->getPathname()] = $contents;
    }
    foreach ($specIds($contents) as $id) {
      $bound[$id][$file->getPathname()] = TRUE;
    }
  }
}

// ---------------------------------------------------------------------------
// 3. Scoreboard. Rules marked "—" assert nothing by design (structural
//    statements, cross-references), so they are excluded from the percentage
//    rather than counted as failures. The 1-witness column counts pinned rules
//    whose whole guarantee lives in a single file — not automatically weak (one
//    unit file may hold twenty cases) but the population Phase 3 works through.
// ---------------------------------------------------------------------------
$tally = [];
foreach ($rules as $id => $rule) {
  $tally[$rule['section']][$rule['status']] = ($tally[$rule['section']][$rule['status']] ?? 0) + 1;
  if ($rule['status'] === '✅' && count($bound[$id] ?? []) === 1) {
    $tally[$rule['section']]['w1'] = ($tally[$rule['section']]['w1'] ?? 0) + 1;
  }
}
ksort($tally);

$fmt = static function (string $name, array $c): string {
  $get = static fn (string $k): int => $c[$k] ?? 0;
  $total = array_sum($c) - $get('w1');
  $testable = $total - $get('—');
  $pct = $testable > 0 ? round(100 * $get('✅') / $testable) . '%' : '—';
  return sprintf('| %s | %d | %d | %d | %d | %d | %s | %d |',
    $name, $total, $get('✅'), $get('◐'), $get('❌'), $get('—'), $pct, $get('w1'));
};

echo "| Section | Rules | Pinned ✅ | Partial ◐ | Unpinned ❌ | N/A — | Pinned % | 1-witness |\n";
echo "|---|---:|---:|---:|---:|---:|---:|---:|\n";
$grand = [];
foreach (['GR' => '**GR total**', 'RT' => '**RT total**'] as $prefix => $label) {
  $sub = [];
  foreach ($tally as $name => $counts) {
    if (!str_starts_with($name, $prefix)) {
      continue;
    }
    echo $fmt($name, $counts) . "\n";
    foreach ($counts as $k => $n) {
      $sub[$k] = ($sub[$k] ?? 0) + $n;
    }
  }
  echo $fmt($label, $sub) . "\n";
  foreach ($sub as $k => $n) {
    $grand[$k] = ($grand[$k] ?? 0) + $n;
  }
}
echo $fmt('**GRAND TOTAL**', $grand) . "\n";

// ---------------------------------------------------------------------------
// 4. Disagreements between what the registry claims and what the tests bind.
// ---------------------------------------------------------------------------
$problems = [];

$claimedUnbound = [];
$orphanBindings = array_values(array_diff(array_keys($bound), array_keys($rules)));
foreach ($rules as $id => $rule) {
  if ($rule['status'] === '✅' && !isset($bound[$id])) {
    $claimedUnbound[] = "{$rule['section']} $id";
  }
}
$problems['Marked ✅ but no test binds them'] = $claimedUnbound;
$problems['Bound by a test but absent from the registry'] = $orphanBindings;

// ---------------------------------------------------------------------------
// 5. Assertion proximity. A `spec-registry` token in the docblock of a test
//    method claims that method asserts the rule. Require the method body to
//    contain something that can fail — an assertion, an expected exception, or
//    a mock expectation. Class-level docblocks bind the file as a whole and
//    data providers feed a method that asserts, so both are exempt.
// ---------------------------------------------------------------------------
$tokensWithoutAssertions = [];
$skipModifiers = [
  T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_PUBLIC, T_PRIVATE, T_PROTECTED,
  T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY,
];
foreach ($phpFiles as $path => $contents) {
  $tokens = token_get_all($contents);
  $count = count($tokens);
  foreach ($tokens as $i => $token) {
    if (!is_array($token) || $token[0] !== T_DOC_COMMENT || !str_contains($token[1], 'spec-registry:')) {
      continue;
    }
    $ids = $specIds($token[1]);

    // Walk to the construct this docblock introduces, stepping over modifiers
    // and attribute groups.
    $functionAt = NULL;
    for ($j = $i + 1; $j < $count; $j++) {
      $next = $tokens[$j];
      if (is_array($next) && in_array($next[0], $skipModifiers, TRUE)) {
        continue;
      }
      if ($next === '#[' || (is_array($next) && $next[0] === T_ATTRIBUTE)) {
        for ($depth = 1; $depth > 0 && ++$j < $count;) {
          $depth += (int) in_array($tokens[$j], ['[', '#['], TRUE) - (int) ($tokens[$j] === ']');
        }
        continue;
      }
      if (is_array($next) && $next[0] === T_FUNCTION) {
        $functionAt = $j;
      }
      break;
    }
    if ($functionAt === NULL) {
      continue;
    }

    $name = '?';
    for ($k = $functionAt + 1; $k < $count; $k++) {
      if (is_array($tokens[$k]) && $tokens[$k][0] === T_STRING) {
        $name = $tokens[$k][1];
        break;
      }
    }
    if (preg_match('/^provide|provider$/i', $name) === 1) {
      continue;
    }

    // The body, by brace matching; an abstract or interface method has none.
    $body = '';
    $depth = 0;
    $open = FALSE;
    for ($k = $functionAt; $k < $count; $k++) {
      $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
      if ($text === '{') {
        $depth++;
        $open = TRUE;
      }
      if ($open) {
        $body .= $text;
      }
      if ($text === '}' && --$depth === 0 && $open) {
        break;
      }
      if (!$open && $text === ';') {
        break;
      }
    }
    $canFail = '/\b(assert[A-Za-z]*|expect[A-Za-z]*|should[A-Za-z]*Called[A-Za-z]*|fail)\s*\(/';
    if ($open && preg_match($canFail, $body) !== 1) {
      $tokensWithoutAssertions[] = sprintf('%s::%s [%s]',
        substr($path, strlen($root) + 1), $name, implode(', ', array_unique($ids)));
    }
  }
}
$problems['Tokens on a test method that asserts nothing'] = $tokensWithoutAssertions;

// ---------------------------------------------------------------------------
// 6. Fixture over-claim. A fixture's `covers:` block names the rules it pins
//    and its `expect:` block (or, for expression fixtures, `engines:`) states
//    what is checked. Naming more rules than there are expectations is the
//    cheapest way to inflate coverage, so it is reported.
// ---------------------------------------------------------------------------
$overClaiming = [];
// Counts the things a fixture actually checks. `expression` is the input an
// expression fixture feeds an engine, not something it asserts, so counting it
// would let any fixture claim a rule per engine for free.
$inputKeys = ['expression', 'description', 'context'];
$leafCount = static function (array $node) use (&$leafCount, $inputKeys): int {
  $n = 0;
  foreach ($node as $key => $value) {
    if (in_array($key, $inputKeys, TRUE)) {
      continue;
    }
    $n += is_array($value) && $value !== [] && !array_is_list($value) ? $leafCount($value) : 1;
  }
  return $n;
};
if (is_file($root . '/vendor/autoload.php')) {
  require_once $root . '/vendor/autoload.php';
}
if (!class_exists(Yaml::class)) {
  fwrite(STDERR, "Note: symfony/yaml unavailable, fixture over-claim check skipped.\n");
}
else {
  foreach ($ymlFiles as $path => $contents) {
    try {
      $data = Yaml::parse($contents);
    }
    catch (\Throwable) {
      continue;
    }
    if (!is_array($data) || !isset($data['covers'])) {
      continue;
    }
    $ids = [];
    foreach ((array) $data['covers'] as $covered) {
      foreach ($specIds((string) $covered) as $id) {
        $ids[$id] = TRUE;
      }
    }
    $expectations = $data['expect'] ?? $data['engines'] ?? NULL;
    $checked = is_array($expectations) ? $leafCount($expectations) : 0;
    if (count($ids) > $checked) {
      $overClaiming[] = sprintf('%s covers %d rules with %d expectation(s) [%s]',
        substr($path, strlen($root) + 1), count($ids), $checked, implode(', ', array_keys($ids)));
    }
  }
}
$problems['Fixtures covering more rules than they check'] = $overClaiming;

// ---------------------------------------------------------------------------
// 7. Impl citations. Every `file:line` in an `Impl` cell must name a file that
//    exists and lines that file actually has. A citation surviving a refactor
//    that moved the code is a pointer to nothing, and nothing else notices.
// ---------------------------------------------------------------------------
$skipDirs = ['vendor', 'web', 'node_modules', '.git', '.reference', 'archive', '.phpunit.cache'];
$repoFiles = [];
$walk = new RecursiveIteratorIterator(
  new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static function (SplFileInfo $current) use ($skipDirs, $root): bool {
      $relative = substr($current->getPathname(), strlen($root) + 1);
      return !($current->isDir() && in_array(explode('/', $relative)[0], $skipDirs, TRUE));
    },
  ),
);
foreach ($walk as $file) {
  if ($file instanceof SplFileInfo && $file->isFile()) {
    $repoFiles[] = substr($file->getPathname(), strlen($root) + 1);
  }
}

$brokenCitations = [];
$extensions = 'php|yml|ts|tsx|js|module|install|twig|md|json|neon|xml';
foreach ($rules as $id => $rule) {
  $cited = [];
  preg_match_all('/[A-Za-z0-9_\/.-]+\.(?:' . $extensions . ')\b(?::[0-9,-]+)?/', $rule['impl'], $cited);
  foreach ($cited[0] as $citation) {
    [$path, $lines] = array_pad(explode(':', $citation, 2), 2, NULL);
    $path = ltrim($path, '/');
    if (in_array(pathinfo($path, PATHINFO_EXTENSION), $crossRepoExtensions, TRUE)) {
      continue;
    }
    $candidates = array_values(array_filter(
      $repoFiles,
      static fn (string $candidate): bool => $candidate === $path || str_ends_with($candidate, '/' . $path),
    ));
    if ($candidates === []) {
      $brokenCitations[] = "$id cites $citation — no such file in this repo";
      continue;
    }
    if ($lines === NULL) {
      continue;
    }
    $highest = 0;
    foreach (explode(',', $lines) as $span) {
      foreach (explode('-', $span) as $number) {
        $highest = max($highest, (int) $number);
      }
    }
    $longest = 0;
    foreach ($candidates as $candidate) {
      $longest = max($longest, count((array) file($root . '/' . $candidate)));
    }
    if ($highest > $longest) {
      $brokenCitations[] = "$id cites $citation — {$candidates[0]} has $longest lines";
    }
  }
}
$problems['Impl citations that do not resolve'] = $brokenCitations;

// ---------------------------------------------------------------------------
// 8. DECIDED versus ✅, and TRANSITIONAL versus nothing. A row labelled
//    DECIDED describes the target, not the code, so it cannot also carry a
//    guarantee. TRANSITIONAL is the opposite label — shipped behaviour with a
//    named successor — so it MUST carry one: an unpinned transitional pin is
//    not a pin. For a while the word DECIDED did both jobs plus provenance
//    (`← OPEN-n`), which made 18 rows read as contradictions when none were;
//    the two checks below are exact only because the labels now are.
// ---------------------------------------------------------------------------
$contradictions = [];
$unpinnedTransitional = [];
foreach ($rules as $id => $rule) {
  if ($rule['decided'] && $rule['status'] === '✅') {
    $contradictions[] = "{$rule['section']} $id is both DECIDED and ✅";
  }
  if ($rule['transitional'] && $rule['status'] !== '✅') {
    $unpinnedTransitional[] = "{$rule['section']} $id is TRANSITIONAL but not ✅";
  }
}
$problems['Rows claiming DECIDED and ✅ at once'] = $contradictions;
$problems['Rows labelled TRANSITIONAL with nothing pinning them'] = $unpinnedTransitional;

// ---------------------------------------------------------------------------
// 9. Report.
// ---------------------------------------------------------------------------
$failures = array_sum(array_map('count', $problems));

echo "\n";
if ($failures === 0) {
  echo "Registry and bindings agree.\n";
}
foreach ($problems as $heading => $lines) {
  if ($lines === []) {
    continue;
  }
  echo "$heading (" . count($lines) . "):\n";
  foreach ($lines as $line) {
    echo "  $line\n";
  }
}
exit($checkMode && $failures > 0 ? 1 : 0);
