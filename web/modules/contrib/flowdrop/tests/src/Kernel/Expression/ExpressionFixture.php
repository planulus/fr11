<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Expression;

use Symfony\Component\Yaml\Yaml;

/**
 * One parsed expression-conformance fixture.
 *
 * See tests/fixtures/expressions/README.md for the file schema. A thin,
 * validated view over the YAML file: all structural interpretation (default
 * vs per-engine expression/context, outcome normalization) lives here so
 * ExpressionConformanceTestBase stays a plain resolve-evaluate-assert loop.
 *
 * @internal
 *   Instantiate via fromFile(); the constructor shape may change.
 */
final class ExpressionFixture {

  /**
   * Constructs an ExpressionFixture.
   *
   * @param string $path
   *   The fixture file path (for assertion messages).
   * @param array<string, mixed> $data
   *   The parsed YAML document.
   */
  private function __construct(
    private readonly string $path,
    private readonly array $data,
  ) {}

  /**
   * Loads and structurally validates a fixture file.
   */
  public static function fromFile(string $path): self {
    $data = Yaml::parseFile($path);
    if (!is_array($data)) {
      throw new \InvalidArgumentException("Expression fixture {$path} did not parse to a map.");
    }
    foreach (['description', 'engines'] as $required) {
      if (!isset($data[$required])) {
        throw new \InvalidArgumentException("Expression fixture {$path} is missing required key '{$required}'.");
      }
    }
    if (!is_array($data['engines']) || $data['engines'] === []) {
      throw new \InvalidArgumentException("Expression fixture {$path} needs a non-empty 'engines' map.");
    }
    $map = [];
    foreach ($data as $key => $value) {
      $map[(string) $key] = $value;
    }
    $fixture = new self($path, $map);
    foreach ($fixture->engineIds() as $engineId) {
      $case = $fixture->engineCase($engineId);
      if (!array_key_exists('result', $case)
        && !array_key_exists('throws', $case)
        && !array_key_exists('validate', $case)) {
        throw new \InvalidArgumentException("Expression fixture {$path} engine '{$engineId}' asserts nothing: declare 'result', 'throws' and/or 'validate'.");
      }
      // Force expression resolution so a missing expression fails at load.
      $fixture->expression($engineId);
    }
    return $fixture;
  }

  /**
   * The fixture file path.
   */
  public function path(): string {
    return $this->path;
  }

  /**
   * The engine ids this fixture replays against, in declaration order.
   *
   * @return array<int, string>
   *   The engine plugin ids (may include unknown ids for negative cases).
   */
  public function engineIds(): array {
    return array_map('strval', array_keys((array) $this->data['engines']));
  }

  /**
   * The expression for an engine: per-engine spelling wins over the default.
   */
  public function expression(string $engineId): string {
    $case = $this->engineCase($engineId);
    $expression = $case['expression'] ?? $this->data['expression'] ?? NULL;
    if (!is_string($expression)) {
      throw new \InvalidArgumentException("Expression fixture {$this->path} engine '{$engineId}' has no string expression (neither per-engine nor top-level).");
    }
    return $expression;
  }

  /**
   * The evaluation context for an engine.
   *
   * A per-engine 'context' key overrides the top-level one; both may be any
   * YAML value (the non-array wrapping/decoding behavior is itself under
   * test). When neither is declared the context is an empty array.
   */
  public function context(string $engineId): mixed {
    $case = $this->engineCase($engineId);
    if (array_key_exists('context', $case)) {
      return $case['context'];
    }
    if (array_key_exists('context', $this->data)) {
      return $this->data['context'];
    }
    return [];
  }

  /**
   * Whether the engine case pins an evaluate() result value.
   */
  public function hasExpectedResult(string $engineId): bool {
    return array_key_exists('result', $this->engineCase($engineId));
  }

  /**
   * The expected evaluate() result (compared with assertSame).
   */
  public function expectedResult(string $engineId): mixed {
    return $this->engineCase($engineId)['result'] ?? NULL;
  }

  /**
   * The expected failure, or NULL when evaluation must succeed.
   *
   * @return array{class?: string, message_contains?: string}|null
   *   Normalized throw expectation ('throws: true' becomes []), or NULL.
   */
  public function expectedThrow(string $engineId): ?array {
    $case = $this->engineCase($engineId);
    if (!array_key_exists('throws', $case)) {
      return NULL;
    }
    $throws = $case['throws'];
    if ($throws === TRUE) {
      return [];
    }
    if (is_array($throws)) {
      $normalized = [];
      $class = $throws['class'] ?? NULL;
      if (is_scalar($class)) {
        $normalized['class'] = (string) $class;
      }
      $messageContains = $throws['message_contains'] ?? NULL;
      if (is_scalar($messageContains)) {
        $normalized['message_contains'] = (string) $messageContains;
      }
      return $normalized;
    }
    throw new \InvalidArgumentException("Expression fixture {$this->path} engine '{$engineId}': 'throws' must be true or a map.");
  }

  /**
   * The expected validate() verdict, or NULL when not asserted.
   */
  public function expectedValidate(string $engineId): ?bool {
    $case = $this->engineCase($engineId);
    if (!array_key_exists('validate', $case)) {
      return NULL;
    }
    return (bool) $case['validate'];
  }

  /**
   * The raw per-engine case block.
   *
   * @return array<string, mixed>
   *   The engine case as declared.
   */
  private function engineCase(string $engineId): array {
    $case = ((array) $this->data['engines'])[$engineId] ?? NULL;
    /** @var array<string, mixed> $engineCase */
    $engineCase = is_array($case) ? $case : [];
    return $engineCase;
  }

}
