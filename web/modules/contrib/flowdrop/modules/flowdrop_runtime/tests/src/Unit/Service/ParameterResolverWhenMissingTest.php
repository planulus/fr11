<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop\Constants\WhenMissing;
use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop_runtime\Exception\MissingParameterException;
use Drupal\flowdrop_runtime\Exception\ParameterMissingSkipException;
use Drupal\flowdrop_runtime\Service\ParameterResolver;
use Drupal\flowdrop_runtime\Service\Secret\SecretReferenceResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Pins what the `when_missing` flag does to a required parameter.
 *
 * `skip` turns "required and nothing resolved" from a failure into a skip
 * (CFG-21), and only that: a value supplied as null by the runtime or by the
 * saved configuration is a value (CFG-7) and still fails (CFG-9), a default
 * still wins, and a node type that never sets the flag fails as before.
 *
 * Covers spec-registry: CFG-20, CFG-21
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ParameterResolver::class)]
class ParameterResolverWhenMissingTest extends TestCase {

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
    $secretResolver = new SecretReferenceResolver(
      $this->prophesize(ConfigFactoryInterface::class)->reveal(),
      new ResolvedSecretRegistry(),
      NULL,
    );
    $this->resolver = new ParameterResolver($this->prophesize(LoggerInterface::class)->reveal(), $secretResolver);
  }

  /**
   * The schema of a node with one parameter, `event`.
   *
   * @param mixed $schemaDefault
   *   The plugin schema default, or NULL for none.
   *
   * @return array{type: string, properties: array<string, array<string, mixed>>}
   *   The parameter schema.
   */
  private static function schema(mixed $schemaDefault = NULL): array {
    $property = ['type' => 'object'];
    if ($schemaDefault !== NULL) {
      $property['default'] = $schemaDefault;
    }
    return ['type' => 'object', 'properties' => ['event' => $property]];
  }

  /**
   * The node type configuration of `event`.
   *
   * @param string|null $whenMissing
   *   The flag, or NULL to leave it unrecorded.
   * @param bool $required
   *   Whether the parameter is required.
   *
   * @return array<string, array<string, mixed>>
   *   The entity parameter configuration.
   */
  private static function config(?string $whenMissing, bool $required = TRUE): array {
    $entry = ['connectable' => TRUE, 'configurable' => TRUE, 'required' => $required];
    if ($whenMissing !== NULL) {
      $entry[WhenMissing::KEY] = $whenMissing;
    }
    return ['event' => $entry];
  }

  /**
   * Required + skip + nothing supplied + no default: the node is skipped.
   */
  public function testNothingSuppliedSkips(): void {
    try {
      $this->resolver->resolve(self::schema(), self::config(WhenMissing::SKIP), [], []);
      $this->fail('A required skip parameter with nothing to resolve must skip.');
    }
    catch (ParameterMissingSkipException $e) {
      $this->assertSame('event', $e->getParameterName());
    }
  }

  /**
   * A default, from the node type or the plugin schema, is a value.
   */
  public function testDefaultResolves(): void {
    $config = self::config(WhenMissing::SKIP);
    $config['event']['default'] = ['from' => 'entity'];
    $bag = $this->resolver->resolve(self::schema(), $config, [], []);
    $this->assertSame(['from' => 'entity'], $bag->get('event'));

    $bag = $this->resolver->resolve(self::schema(['from' => 'schema']), self::config(WhenMissing::SKIP), [], []);
    $this->assertSame(['from' => 'schema'], $bag->get('event'));
  }

  /**
   * A supplied value resolves as usual.
   */
  public function testRuntimeValueResolves(): void {
    $bag = $this->resolver->resolve(self::schema(), self::config(WhenMissing::SKIP), [], ['event' => ['ref' => 'node/42']]);
    $this->assertSame(['ref' => 'node/42'], $bag->get('event'));
  }

  /**
   * An explicit runtime null is supplied (CFG-7), so it fails (CFG-9).
   */
  public function testRuntimeNullFails(): void {
    $this->expectException(MissingParameterException::class);
    $this->resolver->resolve(self::schema(), self::config(WhenMissing::SKIP), [], ['event' => NULL]);
  }

  /**
   * An explicit configured null is supplied (CFG-7), so it fails (CFG-9).
   */
  public function testConfigNullFails(): void {
    $this->expectException(MissingParameterException::class);
    $this->resolver->resolve(self::schema(), self::config(WhenMissing::SKIP), ['event' => NULL], []);
  }

  /**
   * Required + fail + nothing: today's behaviour.
   */
  public function testFailFlagFails(): void {
    $this->expectException(MissingParameterException::class);
    $this->resolver->resolve(self::schema(), self::config(WhenMissing::FAIL), [], []);
  }

  /**
   * Required + no flag recorded + nothing: fails, as before the flag.
   */
  public function testUnrecordedFlagFails(): void {
    $this->expectException(MissingParameterException::class);
    $this->resolver->resolve(self::schema(), self::config(NULL), [], []);
  }

  /**
   * An unrecognised flag value is read as fail, never as skip.
   */
  public function testUnrecognisedFlagFails(): void {
    $this->expectException(MissingParameterException::class);
    $this->resolver->resolve(self::schema(), self::config('maybe'), [], []);
  }

  /**
   * Skip on a parameter that is not required has no effect (CFG-20).
   */
  public function testSkipWithoutRequiredResolvesNull(): void {
    $bag = $this->resolver->resolve(self::schema(), self::config(WhenMissing::SKIP, required: FALSE), [], []);
    $this->assertNull($bag->get('event'));
  }

  /**
   * A runtime value on a hidden port is not supplied, so the node skips.
   *
   * CFG-4 takes a runtime value only through an exposed port; a value that
   * arrives anyway never reached the parameter, so nothing was supplied.
   */
  public function testValueOnHiddenPortSkips(): void {
    $this->expectException(ParameterMissingSkipException::class);
    $config = self::config(WhenMissing::SKIP);
    $config['event']['exposed_by_default'] = FALSE;
    $this->resolver->resolve(self::schema(), $config, [], ['event' => ['ref' => 'node/42']]);
  }

}
