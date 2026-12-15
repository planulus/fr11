<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Secret;

use Prophecy\Argument;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop_runtime\Exception\SecretResolutionException;
use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop_runtime\Service\Secret\SecretReferenceResolver;
use Drupal\key\Entity\Key;
use Drupal\key\KeyRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests secret reference substitution.
 */
#[CoversClass(SecretReferenceResolver::class)]
#[Group('flowdrop_runtime')]
final class SecretReferenceResolverTest extends TestCase {

  use ProphecyTrait;

  /**
   * Records values substituted by the resolver under test.
   *
   * @var \Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry
   */
  private ResolvedSecretRegistry $registry;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->registry = new ResolvedSecretRegistry();
  }

  /**
   * Builds a resolver over a fake key store and allowlist.
   *
   * @param array<string, string|null> $keys
   *   Key values by key id. A NULL value models a key that resolves to nothing
   *   (an unset environment variable, for instance).
   * @param list<string> $allowed
   *   Allowlisted key ids.
   * @param bool $keyModule
   *   Whether the Key module is installed.
   */
  private function resolver(array $keys, array $allowed, bool $keyModule = TRUE): SecretReferenceResolver {
    $config = $this->prophesize(Config::class);
    $config->get('secrets.allowed_keys')->willReturn($allowed);
    $configFactory = $this->prophesize(ConfigFactoryInterface::class);
    $configFactory->get('flowdrop_runtime.settings')->willReturn($config->reveal());

    $repository = NULL;
    if ($keyModule) {
      $prophecy = $this->prophesize(KeyRepositoryInterface::class);
      $prophecy->getKey(Argument::type('string'))->willReturn(NULL);
      foreach ($keys as $id => $value) {
        $key = $this->prophesize(Key::class);
        $key->getKeyValue()->willReturn($value);
        $prophecy->getKey($id)->willReturn($key->reveal());
      }
      $repository = $prophecy->reveal();
    }

    return new SecretReferenceResolver($configFactory->reveal(), $this->registry, $repository);
  }

  /**
   * An allowlisted key is substituted and recorded for later scrubbing.
   */
  public function testSubstitutesAllowlistedKey(): void {
    $resolver = $this->resolver(['stripe' => 'sk_live_abc'], ['stripe']);

    $this->assertSame(
      'Bearer sk_live_abc',
      $resolver->substitute('Bearer ${{ secrets.stripe }}'),
    );
    $this->assertSame(['sk_live_abc'], $this->registry->all());
  }

  /**
   * References nested in JSON-shaped config are found — the headers case.
   */
  public function testSubstitutesInsideNestedArrays(): void {
    $resolver = $this->resolver(['stripe' => 'sk_live_abc'], ['stripe']);

    $this->assertSame(
      ['headers' => ['Authorization' => 'Bearer sk_live_abc', 'Accept' => 'application/json']],
      $resolver->substitute([
        'headers' => [
          'Authorization' => 'Bearer ${{ secrets.stripe }}',
          'Accept' => 'application/json',
        ],
      ]),
    );
  }

  /**
   * Whitespace inside the braces is tolerated; the `$` prefix is not optional.
   */
  public function testSyntaxBoundaries(): void {
    $resolver = $this->resolver(['stripe' => 'v'], ['stripe']);

    $this->assertSame('v', $resolver->substitute('${{secrets.stripe}}'));
    $this->assertSame('v', $resolver->substitute('${{   secrets.stripe   }}'));
    // No `$`: PromptTemplate variable syntax, not a secret reference.
    $this->assertSame('{{ secrets.stripe }}', $resolver->substitute('{{ secrets.stripe }}'));
    // Wrong namespace.
    $this->assertSame('${{ vars.stripe }}', $resolver->substitute('${{ vars.stripe }}'));
  }

  /**
   * A key outside the allowlist fails exactly as a missing one does.
   *
   * The messages must not differ, or the error becomes an oracle for
   * enumerating which keys the site holds.
   */
  public function testNonAllowlistedAndMissingKeyFailIdentically(): void {
    $resolver = $this->resolver(['real' => 'v'], []);

    $notAllowed = NULL;
    try {
      $resolver->substitute('${{ secrets.real }}');
    }
    catch (SecretResolutionException $e) {
      $notAllowed = $e->getMessage();
    }

    $missing = NULL;
    try {
      $resolver->substitute('${{ secrets.absent }}');
    }
    catch (SecretResolutionException $e) {
      $missing = $e->getMessage();
    }

    $this->assertNotNull($notAllowed);
    $this->assertNotNull($missing);
    $this->assertSame(
      str_replace('real', 'NAME', $notAllowed),
      str_replace('absent', 'NAME', $missing),
    );
  }

  /**
   * An allowlisted key holding no value fails rather than substituting empty.
   */
  public function testEmptyKeyValueFails(): void {
    $resolver = $this->resolver(['stripe' => NULL], ['stripe']);

    $this->expectException(SecretResolutionException::class);
    $resolver->substitute('${{ secrets.stripe }}');
  }

  /**
   * Without the Key module a reference is left as written and nothing fails.
   */
  public function testPassthroughWithoutKeyModule(): void {
    $resolver = $this->resolver([], [], FALSE);

    $this->assertSame(
      'Bearer ${{ secrets.stripe }}',
      $resolver->substitute('Bearer ${{ secrets.stripe }}'),
    );
    $this->assertTrue($this->registry->isEmpty());
  }

  /**
   * Non-string scalars pass through untouched.
   */
  public function testLeavesNonStringsAlone(): void {
    $resolver = $this->resolver([], []);

    $this->assertSame(30, $resolver->substitute(30));
    $this->assertTrue($resolver->substitute(TRUE));
    $this->assertNull($resolver->substitute(NULL));
  }

  /**
   * ContainsReference() drives the debug-log suppression.
   */
  public function testContainsReference(): void {
    $resolver = $this->resolver([], []);

    $this->assertTrue($resolver->containsReference('a ${{ secrets.x }} b'));
    $this->assertTrue($resolver->containsReference(['deep' => ['${{ secrets.x }}']]));
    $this->assertFalse($resolver->containsReference('{{ secrets.x }}'));
    $this->assertFalse($resolver->containsReference('plain'));
    $this->assertFalse($resolver->containsReference(42));
  }

  /**
   * Trivially short values are not registered for scrubbing.
   *
   * Scrubbing a one-character secret would corrupt unrelated output far more
   * often than it would protect anything.
   */
  public function testRegistryIgnoresTrivialValues(): void {
    $registry = new ResolvedSecretRegistry();
    $registry->record('x');
    $this->assertTrue($registry->isEmpty());

    $registry->record('long-enough');
    $this->assertSame(['long-enough'], $registry->all());
  }

  /**
   * Longer values scrub first so a shorter one cannot leave a fragment.
   */
  public function testRegistryOrdersLongestFirst(): void {
    $registry = new ResolvedSecretRegistry();
    $registry->record('abc');
    $registry->record('abcdef');

    $this->assertSame(['abcdef', 'abc'], $registry->all());
  }

}
