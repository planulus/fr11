<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_runtime\Service\ParameterResolver;
use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop_runtime\Service\Secret\SecretReferenceResolver;
use Drupal\key\Entity\Key;
use Drupal\key\KeyRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Pins the provenance gate on secret substitution.
 *
 * A secret reference is substituted only when it came from a source the
 * workflow author controls — stored node config (Priority 2) or a node-type /
 * schema default (Priority 3). A reference arriving in a runtime value is left
 * as literal text.
 *
 * This is the whole security story of the feature. If substitution ever moves
 * to the assembled ParameterBag, every test below still needs to pass: each
 * one covers a path that reaches the bag while bypassing the ordinary
 * connectable/exposed checks.
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ParameterResolver::class)]
final class ParameterResolverSecretProvenanceTest extends TestCase {

  use ProphecyTrait;

  private const SECRET = 'sk_live_do_not_leak';
  private const REFERENCE = '${{ secrets.stripe }}';

  /**
   * The service under test.
   *
   * @var \Drupal\flowdrop_runtime\Service\ParameterResolver
   */
  private ParameterResolver $resolver;

  /**
   * Records values the resolver substituted, so leaks are observable.
   *
   * @var \Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry
   */
  private ResolvedSecretRegistry $registry;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $config = $this->prophesize(Config::class);
    $config->get('secrets.allowed_keys')->willReturn(['stripe']);
    $configFactory = $this->prophesize(ConfigFactoryInterface::class);
    $configFactory->get('flowdrop_runtime.settings')->willReturn($config->reveal());

    $key = $this->prophesize(Key::class);
    $key->getKeyValue()->willReturn(self::SECRET);
    $repository = $this->prophesize(KeyRepositoryInterface::class);
    $repository->getKey(Argument::type('string'))->willReturn(NULL);
    $repository->getKey('stripe')->willReturn($key->reveal());

    $this->registry = new ResolvedSecretRegistry();
    $this->resolver = new ParameterResolver(
      $this->prophesize(LoggerInterface::class)->reveal(),
      new SecretReferenceResolver(
        $configFactory->reveal(),
        $this->registry,
        $repository->reveal(),
      ),
    );
  }

  /**
   * The names a bag tracks as secret-bearing.
   *
   * @return list<string>
   *   The tracked top-level parameter names.
   */
  private function secretNames(mixed $bag): array {
    $this->assertInstanceOf(ParameterBag::class, $bag);
    return $bag->getSecretParameterNames();
  }

  /**
   * Baseline: a reference in the author's stored config IS substituted.
   */
  public function testConfigValueIsSubstituted(): void {
    $bag = $this->resolver->resolve(
      ['type' => 'object', 'properties' => ['token' => ['type' => 'string']]],
      ['token' => ['configurable' => TRUE]],
      ['token' => self::REFERENCE],
      [],
    );

    $this->assertSame(self::SECRET, $bag->get('token'));
    $this->assertSame([self::SECRET], $this->registry->all());
    $this->assertSame(['token'], $this->secretNames($bag));
  }

  /**
   * A reference in a node-type/schema default IS substituted.
   */
  public function testDefaultValueIsSubstituted(): void {
    $bag = $this->resolver->resolve(
      ['type' => 'object', 'properties' => ['token' => ['type' => 'string', 'default' => self::REFERENCE]]],
      [],
      [],
      [],
    );

    $this->assertSame(self::SECRET, $bag->get('token'));
    $this->assertSame(['token'], $this->secretNames($bag));
  }

  /**
   * A reference nested in JSON-shaped config IS substituted — the headers case.
   *
   * The tracked unit is the TOP-LEVEL parameter name: the reference sits
   * partial ("Bearer …") and nested (inside the headers array), and the
   * whole `headers` value must count as secret-bearing — a scalar-exact
   * match would miss it.
   */
  public function testNestedConfigValueIsSubstituted(): void {
    $bag = $this->resolver->resolve(
      ['type' => 'object', 'properties' => ['headers' => ['type' => 'object']]],
      ['headers' => ['configurable' => TRUE]],
      ['headers' => ['Authorization' => 'Bearer ' . self::REFERENCE]],
      [],
    );

    $this->assertSame(['Authorization' => 'Bearer ' . self::SECRET], $bag->get('headers'));
    $this->assertSame(['headers'], $this->secretNames($bag));
  }

  /**
   * A partial substitution flags the whole parameter, siblings untouched.
   */
  public function testPartialSubstitutionTracksTheWholeParameter(): void {
    $bag = $this->resolver->resolve(
      [
        'type' => 'object',
        'properties' => [
          'auth' => ['type' => 'string'],
          'url' => ['type' => 'string'],
        ],
      ],
      ['auth' => ['configurable' => TRUE], 'url' => ['configurable' => TRUE]],
      ['auth' => 'Bearer ' . self::REFERENCE, 'url' => 'https://example.com'],
      [],
    );

    $this->assertSame('Bearer ' . self::SECRET, $bag->get('auth'));
    $this->assertSame(['auth'], $this->secretNames($bag));
  }

  /**
   * BYPASS 1 — an ordinary connectable runtime input is NOT substituted.
   *
   * This is the plain prompt-injection case: an upstream node's output, or a
   * tool parameter an LLM chose, containing the reference text.
   */
  public function testRuntimeInputIsNotSubstituted(): void {
    $bag = $this->resolver->resolve(
      ['type' => 'object', 'properties' => ['token' => ['type' => 'string']]],
      ['token' => ['connectable' => TRUE, 'configurable' => TRUE]],
      ['token' => 'unused-config'],
      ['token' => self::REFERENCE],
    );

    $this->assertSame(self::REFERENCE, $bag->get('token'));
    $this->assertTrue($this->registry->isEmpty());
    $this->assertSame([], $this->secretNames($bag));
  }

  /**
   * BYPASS 2 — an internal `__` param is NOT substituted.
   *
   * Internal params always accept runtime input regardless of the
   * connectable/exposed flags, so they reach the bag by their own route.
   */
  public function testInternalParameterRuntimeInputIsNotSubstituted(): void {
    $bag = $this->resolver->resolve(
      ['type' => 'object', 'properties' => ['__state__' => ['type' => 'string']]],
      [],
      [],
      ['__state__' => self::REFERENCE],
    );

    $this->assertSame(self::REFERENCE, $bag->get('__state__'));
    $this->assertTrue($this->registry->isEmpty());
  }

  /**
   * BYPASS 3 — a dynamic input port value is NOT substituted.
   *
   * Dynamic ports skip resolveValue() entirely: their values are copied
   * straight from runtime inputs after the main loop.
   */
  public function testDynamicPortValueIsNotSubstituted(): void {
    $bag = $this->resolver->resolve(
      [
        'type' => 'object',
        'properties' => ['dynamicInputs' => ['type' => 'array']],
      ],
      ['dynamicInputs' => ['configurable' => TRUE]],
      ['dynamicInputs' => [['id' => 'extra', 'name' => 'extra', 'type' => 'string']]],
      ['extra' => self::REFERENCE],
    );

    $this->assertSame(self::REFERENCE, $bag->get('extra'));
    $this->assertTrue($this->registry->isEmpty());
  }

  /**
   * A runtime value wins over config, and is still not substituted.
   *
   * Guards the interaction: the author put a reference in config, but the port
   * is connectable and exposed so the runtime value replaces it. The secret
   * must simply go unused — never resolved into the runtime string.
   */
  public function testRuntimeOverrideOfConfigSecretResolvesNeither(): void {
    $bag = $this->resolver->resolve(
      ['type' => 'object', 'properties' => ['token' => ['type' => 'string']]],
      ['token' => ['connectable' => TRUE, 'configurable' => TRUE]],
      ['token' => self::REFERENCE],
      ['token' => 'plain-runtime-value'],
    );

    $this->assertSame('plain-runtime-value', $bag->get('token'));
    $this->assertTrue($this->registry->isEmpty());
    $this->assertSame([], $this->secretNames($bag));
  }

}
