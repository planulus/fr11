<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop_runtime\Service\ParameterResolver;
use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop_runtime\Service\Secret\SecretReferenceResolver;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests that ParameterResolver gates runtime/LLM override on port exposure.
 *
 * Phase B semantic exposure: a not-exposed connectable input port is not
 * runtime-overridable, so a runtime/LLM value for it is ignored and the
 * author's config value (Priority 2) wins. Exposure is config-only: the
 * instance's `config.ports` override (in workflowValues) else the node type
 * config's `exposed_by_default` (an absent key means exposed).
 *
 * Covers spec-registry: CFG-4 (Priority 1 gated on connectable+exposed).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ParameterResolver::class)]
class ParameterResolverExposureTest extends TestCase {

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
    // No Key module in a unit context: the resolver is a passthrough, so these
    // tests exercise parameter resolution unchanged.
    $secretResolver = new SecretReferenceResolver(
      $this->prophesize(ConfigFactoryInterface::class)->reveal(),
      new ResolvedSecretRegistry(),
      NULL,
    );
    $this->resolver = new ParameterResolver($logger->reveal(), $secretResolver);
  }

  /**
   * Resolves the single "value" param given a ports override + schema default.
   *
   * @param array<string, mixed> $ports
   *   The config.ports value (empty for none).
   * @param bool $exposedByDefault
   *   The param's node type config default exposure.
   *
   * @return mixed
   *   The resolved value of "value".
   */
  private function resolveValueParam(array $ports, bool $exposedByDefault = TRUE): mixed {
    $schema = ['type' => 'object', 'properties' => ['value' => ['type' => 'string']]];
    $entityConfig = ['value' => ['connectable' => TRUE, 'configurable' => TRUE]];
    if (!$exposedByDefault) {
      $entityConfig['value']['exposed_by_default'] = FALSE;
    }
    $workflowValues = ['value' => 'from-config'];
    if ($ports !== []) {
      $workflowValues['ports'] = $ports;
    }
    $runtimeInputs = ['value' => 'from-runtime'];

    return $this->resolver
      ->resolve($schema, $entityConfig, $workflowValues, $runtimeInputs)
      ->get('value');
  }

  /**
   * An exposed connectable param takes the runtime/LLM value (Priority 1).
   */
  public function testExposedParamTakesRuntimeInput(): void {
    $this->assertSame('from-runtime', $this->resolveValueParam([]));
  }

  /**
   * A param hidden via config.ports ignores the runtime value (author wins).
   *
   * Covers spec-registry: EXPO-10 (hidden input ignores runtime value).
   */
  public function testNotExposedParamIgnoresRuntimeInput(): void {
    $ports = ['inputs' => [['id' => 'value', 'exposed' => FALSE]]];
    $this->assertSame('from-config', $this->resolveValueParam($ports));
  }

  /**
   * A param with config `exposed_by_default: false` ignores runtime input.
   *
   * Covers spec-registry: EXPO-10 (hidden input ignores runtime value).
   */
  public function testDefaultNotExposedParamIgnoresRuntimeInput(): void {
    $this->assertSame('from-config', $this->resolveValueParam([], FALSE));
  }

  /**
   * Re-exposing a default-not-exposed param restores runtime override.
   */
  public function testReExposedParamTakesRuntimeInput(): void {
    $ports = ['inputs' => [['id' => 'value', 'exposed' => TRUE]]];
    $this->assertSame('from-runtime', $this->resolveValueParam($ports, FALSE));
  }

  /**
   * A hidden, non-configurable param resolves to its default, never NULL.
   *
   * Skipping Priority 1 must not leave the parameter unset: with nothing
   * configurable to fall back on, resolution continues to Priority 3 and the
   * schema default is what the processor sees. Pinning this keeps the gate a
   * *precedence* rule rather than an omission — a hidden port that silently
   * became NULL would turn hiding a port into breaking the node.
   *
   * Covers spec-registry: EXPO-10 (hidden input falls to the schema default).
   */
  public function testHiddenNonConfigurableParamFallsToTheSchemaDefault(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string', 'default' => 'from-schema']],
    ];
    $entityConfig = [
      'value' => [
        'connectable' => TRUE,
        'configurable' => FALSE,
        'exposed_by_default' => FALSE,
      ],
    ];

    $bag = $this->resolver->resolve(
      $schema,
      $entityConfig,
      ['value' => 'from-config'],
      ['value' => 'from-runtime'],
    );

    $this->assertSame('from-schema', $bag->get('value'));
  }

  /**
   * An internal `__`-prefixed param is outside the exposure gate entirely.
   *
   * Internal params are the runtime's own channel (session id, turn context):
   * they are not author-facing ports, so neither `connectable` nor exposure
   * governs them and a runtime value always wins.
   *
   * Covers spec-registry: EXPO-10 (internal params bypass the gate).
   */
  public function testInternalParamIgnoresTheExposureGate(): void {
    $schema = ['type' => 'object', 'properties' => ['__session_id' => ['type' => 'string']]];
    $entityConfig = [
      '__session_id' => [
        'connectable' => FALSE,
        'configurable' => FALSE,
        'exposed_by_default' => FALSE,
      ],
    ];
    $workflowValues = [
      'ports' => ['inputs' => [['id' => '__session_id', 'exposed' => FALSE]]],
    ];

    $bag = $this->resolver->resolve(
      $schema,
      $entityConfig,
      $workflowValues,
      ['__session_id' => 'from-runtime'],
    );

    $this->assertSame('from-runtime', $bag->get('__session_id'));
  }

}
