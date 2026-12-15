#!/usr/bin/env bash
#
# Fail if any test file sits where Drupal's test discovery cannot see it.
#
# Drupal builds its PHPUnit suites from TestDiscovery, which only scans
# `<module>/tests/src/<Suite>/` where <Suite> is one of Unit, Kernel,
# Functional, FunctionalJavascript or Build. A test anywhere else — most
# commonly one directory too high, at `tests/Unit/` — is silently skipped by
# core's runner and therefore by drupal.org CI.
#
# Our own phpunit.xml globs `modules` wholesale, so such a test still runs
# locally and looks healthy. That is exactly why this needs a gate: the local
# suite cannot tell you the remote is not running it.
#
# Usage: scripts/tests-discoverable.sh [path ...]   (defaults to modules/ tests/)
#
# Only our own code is checked. `web/` holds core and contrib, whose layout is
# not ours to police.

set -eu -o pipefail

if [ "$#" -gt 0 ]; then
  roots="$*"
else
  roots="modules tests"
fi

# Every *Test.php under a tests/ directory, minus the ones in a location
# TestDiscovery scans. `tests/src/**` covers the suite directories; the
# nested test modules under `tests/modules/**` are fixtures, not suites, and
# may legitimately carry their own tests/src too.
#
# Roots are normalised to a leading `./` so that a root which is itself a
# tests/ directory still matches the `*/tests/*` pattern.
found=''
for root in $roots; do
  [ -e "$root" ] || continue
  found="$found$(find "./${root#./}" \
    -name 'node_modules' -prune -o \
    -name 'vendor' -prune -o \
    -name '*Test.php' -path '*/tests/*' -print)
"
done

misplaced="$(printf '%s' "$found" | grep -v '/tests/src/' | grep -v '^$' | sort || true)"

if [ -n "$misplaced" ]; then
  count="$(printf '%s\n' "$misplaced" | wc -l | tr -d ' ')"
  echo "ERROR: $count test file(s) are invisible to Drupal's test discovery."
  echo "Move each one under its module's tests/src/<Unit|Kernel|Functional>/,"
  echo "matching the namespace it already declares:"
  echo
  printf '%s\n' "$misplaced" | sed 's/^/  - /'
  echo
  echo "These run under our phpunit.xml (it globs modules wholesale) but never"
  echo "on drupal.org CI, so a regression in them would land unnoticed."
  exit 1
fi

echo "OK: every test file is under a tests/src suite directory."
