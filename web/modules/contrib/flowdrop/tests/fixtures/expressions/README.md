# Expression-evaluator conformance fixtures

Each YAML file in this directory is one **executable truth-table row for the
expression language layer**: a semantic scenario (expression + context) and
the outcome each expression evaluator must produce for it. A shared PHPUnit
harness (`Drupal\Tests\flowdrop\Kernel\Expression\ExpressionConformanceTestBase`)
loads every file and replays it against each engine listed in its `engines`
map — one PHPUnit case per (fixture, engine) pair.

The point of the shape: the four evaluators **deliberately disagree about
failure** — `expression_language` throws, `twig` silently blanks, and
`property_path` NULLs, `jsonpath` logs and returns the default — so a fixture
pins each engine's outcome individually instead of pretending there is one
shared answer.

When a harness run goes red, there are exactly two moves:

1. **It's a bug** — fix the evaluator; the fixture stays.
2. **It's an intended contract change** — update the fixture in the same
   commit; the fixture diff is the change record.

New edge case or newly discovered divergence = new fixture file. The harness
never needs to change for new cases.

## Naming

- `smoke-*` — harness self-tests; bind no registry rules.
- `lang-*` — pin `LANG-*` rules from
  `docs/development/specification-registry.md` (declared in `covers:`).

## File schema

```yaml
description: >
  One paragraph: which behavior this pins and why it matters.

covers:
  # Pointers back to the rule(s) this fixture pins. Free-form strings, used
  # for doc cross-checking, not by the harness. Specification-registry rule
  # ids bind as "spec-registry: <ID> (<hint>)".
  - "spec-registry: LANG-3 (empty-expression polarity)"

# Defaults, shared by every engine case below. `context` may be any YAML
# value — non-array contexts are themselves under test (wrapping/decoding).
# Omitted context means an empty array.
expression: 'user["name"]'
context:
  user:
    name: Ada

engines:
  # One entry per engine the scenario replays against. Keys are evaluator
  # plugin ids; an unknown id is itself a valid negative case (it pins the
  # resolution boundary, which the harness reaches through the production
  # path: ExpressionEvaluatorAwareTrait::getEvaluator()).
  expression_language:
    # Per-engine `expression` / `context` override the top-level defaults —
    # one semantic scenario, four spellings.
    expression: 'user["name"]'
    # Outcome keys (declare at least one):
    #   result:   expected evaluate() value, compared with assertSame().
    #             `result: null` pins NULL; note twig always yields a string.
    #   throws:   evaluation must fail. `true`, or a map with optional
    #             `class:` (default \RuntimeException) and
    #             `message_contains:`.
    #   validate: expected validate() verdict (bool). Combine with `throws`
    #             to pin validate/evaluate disagreement (e.g. compile-only
    #             validators that pass runtime-failing expressions).
    result: Ada
  jsonpath:
    expression: $.user.name
    result: Ada
```

## Running

```bash
ddev phpunit tests/src/Kernel/Expression/FixtureExpressionConformanceTest.php
```

Contrib modules can replay their own corpus against the same evaluators by
subclassing `ExpressionConformanceTestBase` and pointing
`fixtureDirectories()` at their fixture directory.
