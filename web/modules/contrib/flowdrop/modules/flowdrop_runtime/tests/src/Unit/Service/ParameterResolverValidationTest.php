<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop_runtime\Exception\ParameterValidationException;
use Drupal\flowdrop_runtime\Service\ParameterResolver;
use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop_runtime\Service\Secret\SecretReferenceResolver;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Pins strict schema validation of resolved parameter values.
 *
 * Three promises, exhaustively: every constraint class in the plugin schema
 * is enforced strictly on non-NULL values while NULL skips validation
 * entirely (CFG-10); the type check is a closed match with no coercion and
 * unknown type names pass (CFG-11); and the nine `format` checks reject
 * invalid strings while unknown formats pass (CFG-12). The end-to-end
 * consequence (run fails, processor never sees the value) is pinned by the
 * conformance fixtures ports-validation-*.yml.
 *
 * @group flowdrop_runtime
 *
 * @phpstan-import-type PropertySchema from \Drupal\flowdrop_node_type\Service\NodeMetadataResolver
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ParameterResolver::class)]
class ParameterResolverValidationTest extends TestCase {

  use ProphecyTrait;

  /**
   * The service under test.
   */
  protected ParameterResolver $resolver;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $logger = $this->prophesize(LoggerInterface::class);
    // No Key module in a unit context: the secret resolver is a passthrough,
    // so these tests exercise schema validation unchanged.
    $secretResolver = new SecretReferenceResolver(
      $this->prophesize(ConfigFactoryInterface::class)->reveal(),
      new ResolvedSecretRegistry(),
      NULL,
    );
    $this->resolver = new ParameterResolver($logger->reveal(), $secretResolver);
  }

  /**
   * Resolves a single configurable parameter "p" with the given config value.
   *
   * @param array<string, mixed> $schema
   *   The plugin schema for the parameter. NOT pinned to PropertySchema:
   *   ParameterResolver enforces its own closed type matrix, and
   *   testTypeMatch() drives that matrix from a data provider — including
   *   words SCH-34 would refuse in a plugin declaration. Narrowing this
   *   would make the resolver's vocabulary untestable, not safer.
   * @param mixed $value
   *   The author's saved config value (Priority 2 source).
   *
   * @return mixed
   *   The resolved value of "p".
   */
  private function resolveParam(array $schema, mixed $value): mixed {
    $parameterSchema = ['type' => 'object', 'properties' => ['p' => $schema]];
    $entityConfig = ['p' => ['configurable' => TRUE]];
    $workflowValues = ['p' => $value];

    return $this->resolver
      ->resolve($parameterSchema, $entityConfig, $workflowValues, [])
      ->get('p');
  }

  /**
   * Every constraint class throws ParameterValidationException on violation.
   *
   * Covers spec-registry: CFG-10 (strict validation: enum/numeric/string/array
   * constraints throw).
   *
   * @param PropertySchema $schema
   *   The parameter schema.
   * @param mixed $value
   *   A value violating exactly one constraint.
   * @param string $constraint
   *   The constraint expected to fail.
   */
  #[DataProvider('constraintViolationProvider')]
  public function testConstraintViolationThrows(array $schema, mixed $value, string $constraint): void {
    try {
      $this->resolveParam($schema, $value);
      $this->fail("Expected ParameterValidationException for constraint '{$constraint}'.");
    }
    catch (ParameterValidationException $e) {
      $this->assertSame($constraint, $e->getConstraint());
      $this->assertSame('p', $e->getParameterName());
    }
  }

  /**
   * One violating case per constraint class.
   *
   * @return array<string, array{array<string, mixed>, mixed, string}>
   *   Schema, violating value, failing constraint.
   */
  public static function constraintViolationProvider(): array {
    return [
      'enum' => [['type' => 'string', 'enum' => ['low', 'high']], 'medium', 'enum'],
      'minimum' => [['type' => 'integer', 'minimum' => 3], 2, 'minimum'],
      'maximum' => [['type' => 'integer', 'maximum' => 3], 4, 'maximum'],
      'exclusiveMinimum' => [['type' => 'integer', 'exclusiveMinimum' => 3], 3, 'exclusiveMinimum'],
      'exclusiveMaximum' => [['type' => 'integer', 'exclusiveMaximum' => 3], 3, 'exclusiveMaximum'],
      'multipleOf' => [['type' => 'integer', 'multipleOf' => 2], 7, 'multipleOf'],
      'minLength' => [['type' => 'string', 'minLength' => 3], 'ab', 'minLength'],
      'maxLength' => [['type' => 'string', 'maxLength' => 3], 'abcd', 'maxLength'],
      'pattern' => [['type' => 'string', 'pattern' => '^[a-z]+$'], 'ABC', 'pattern'],
      'minItems' => [['type' => 'array', 'minItems' => 2], ['one'], 'minItems'],
      'maxItems' => [['type' => 'array', 'maxItems' => 1], ['a', 'b'], 'maxItems'],
      'uniqueItems' => [['type' => 'array', 'uniqueItems' => TRUE], ['a', 'a'], 'uniqueItems'],
      // Constraint SELECTION keys off the value's PHP runtime type, not the
      // declared `type`: '7' passes the `string` type check, then trips
      // `maximum` because is_numeric('7') is TRUE. Every case above aligns
      // the declared type with the value type, so this one is what pins the
      // runtime-type rule.
      'runtime-type selection: string schema, numeric string, maximum' => [
        ['type' => 'string', 'maximum' => 3],
        '7',
        'maximum',
      ],
    ];
  }

  /**
   * A resolved NULL skips validation entirely, whatever the schema demands.
   *
   * Covers spec-registry: CFG-10 (NULL skips validation).
   */
  public function testNullSkipsAllConstraints(): void {
    $schema = [
      'type' => 'string',
      'enum' => ['low', 'high'],
      'minLength' => 5,
      'format' => 'email',
    ];
    // An explicit config NULL is present (array_key_exists) so it resolves,
    // and being NULL it bypasses every constraint above.
    $this->assertNull($this->resolveParam($schema, NULL));
  }

  /**
   * Type checking is a closed match: no coercion, unknown type names pass.
   *
   * Covers spec-registry: CFG-11 (closed type match, no coercion, unknown
   * type names pass).
   *
   * @param mixed $value
   *   The value to validate.
   * @param string $type
   *   The declared schema type.
   * @param bool $valid
   *   Whether the value must pass.
   */
  #[DataProvider('typeMatchProvider')]
  public function testTypeMatch(mixed $value, string $type, bool $valid): void {
    if (!$valid) {
      $this->expectException(ParameterValidationException::class);
      $this->expectExceptionMessage("expects type '{$type}'");
    }
    $resolved = $this->resolveParam(['type' => $type], $value);
    $this->assertSame($value, $resolved);
  }

  /**
   * The closed type matrix, including the no-coercion refusals.
   *
   * @return array<string, array{mixed, string, bool}>
   *   Value, schema type, expected validity.
   */
  public static function typeMatchProvider(): array {
    return [
      'string accepts string' => ['x', 'string', TRUE],
      'string rejects int' => [5, 'string', FALSE],
      'integer accepts int' => [5, 'integer', TRUE],
      'int alias accepts int' => [5, 'int', TRUE],
      'integer rejects numeric string (no coercion)' => ['5', 'integer', FALSE],
      'integer rejects float' => [5.5, 'integer', FALSE],
      'number accepts int' => [5, 'number', TRUE],
      'number accepts float' => [5.5, 'number', TRUE],
      'number rejects numeric string (no coercion)' => ['5.5', 'number', FALSE],
      'boolean accepts true' => [TRUE, 'boolean', TRUE],
      'bool alias accepts false' => [FALSE, 'bool', TRUE],
      'boolean rejects int 1 (no coercion)' => [1, 'boolean', FALSE],
      'boolean rejects string "true" (no coercion)' => ['true', 'boolean', FALSE],
      'array accepts list' => [['a', 'b'], 'array', TRUE],
      'array rejects string' => ['a', 'array', FALSE],
      'object accepts array' => [['k' => 'v'], 'object', TRUE],
      'object rejects string' => ['x', 'object', FALSE],
      'null rejects non-null' => ['x', 'null', FALSE],
      'mixed accepts anything' => [['any' => TRUE], 'mixed', TRUE],
      'unknown type name passes' => [42, 'banana', TRUE],
    ];
  }

  /**
   * The nine format checks reject invalid strings; unknown formats pass.
   *
   * Covers spec-registry: CFG-12 (nine formats enforced, unknown formats
   * pass).
   *
   * @param string $format
   *   The schema format name.
   * @param string $value
   *   The string value to validate.
   * @param bool $valid
   *   Whether the value must pass.
   */
  #[DataProvider('formatProvider')]
  public function testFormat(string $format, string $value, bool $valid): void {
    if (!$valid) {
      $this->expectException(ParameterValidationException::class);
      $this->expectExceptionMessage("is not a valid {$format}");
    }
    $resolved = $this->resolveParam(['type' => 'string', 'format' => $format], $value);
    $this->assertSame($value, $resolved);
  }

  /**
   * A valid and an invalid value for each of the nine format checks.
   *
   * @return array<string, array{string, string, bool}>
   *   Format, value, expected validity.
   */
  public static function formatProvider(): array {
    return [
      'email valid' => ['email', 'user@example.com', TRUE],
      'email invalid' => ['email', 'not-an-email', FALSE],
      'uri valid' => ['uri', 'https://example.com/path', TRUE],
      'uri invalid' => ['uri', 'not a uri', FALSE],
      'url alias valid' => ['url', 'https://example.com', TRUE],
      'url alias invalid' => ['url', '://nope', FALSE],
      'date valid' => ['date', '2026-07-29', TRUE],
      'date invalid' => ['date', '2026-13-45', FALSE],
      'date-time valid' => ['date-time', '2026-07-29T12:00:00+00:00', TRUE],
      'date-time invalid (no T separator)' => ['date-time', '2026-07-29 12:00:00', FALSE],
      'time valid seconds' => ['time', '12:34:56', TRUE],
      'time valid minutes' => ['time', '12:34', TRUE],
      'time invalid' => ['time', '99:99', FALSE],
      'ipv4 valid' => ['ipv4', '192.168.0.1', TRUE],
      'ipv4 invalid' => ['ipv4', '999.0.0.1', FALSE],
      'ipv6 valid' => ['ipv6', '::1', TRUE],
      'ipv6 invalid' => ['ipv6', '12345::', FALSE],
      'uuid valid' => ['uuid', '123e4567-e89b-12d3-a456-426614174000', TRUE],
      'uuid invalid' => ['uuid', 'not-a-uuid', FALSE],
      'hostname valid' => ['hostname', 'example.com', TRUE],
      'hostname invalid' => ['hostname', '-bad-.example', FALSE],
      'unknown format passes' => ['shoe-size', 'anything at all', TRUE],
    ];
  }

}
