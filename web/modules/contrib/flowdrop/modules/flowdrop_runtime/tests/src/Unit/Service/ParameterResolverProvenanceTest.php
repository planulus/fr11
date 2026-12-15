<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\ParameterProvenanceInterface;
use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop_runtime\Service\ParameterResolver;
use Drupal\flowdrop_runtime\Service\Secret\SecretReferenceResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Pins the provenance ParameterResolver stamps onto the resolved bag.
 *
 * A ParameterBag carries a value for every declared schema property whether
 * anything supplied it or not (CFG-14): an unresolved property still lands
 * in the bag, NULL, at Priority 3. Key existence alone therefore cannot tell
 * a consumer that relays values onward (WorkflowNode's named-input
 * forwarding) whether a value was actually supplied or merely manufactured
 * — forwarding a manufactured default is exactly how issue #3592438
 * shipped a workflow silently missing a third of its intended input. These
 * tests pin that every resolved value carries the winning tier
 * (SOURCE_RUNTIME/SOURCE_CONFIG/SOURCE_DEFAULT) that answered it, that a
 * dynamic-port forward is always stamped SOURCE_RUNTIME, that with()
 * correctly sheds provenance for replaced names, and the CFG-19 notice that
 * announces an empty runtime value silently shadowing a non-empty configured
 * one.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ParameterResolver::class)]
class ParameterResolverProvenanceTest extends TestCase {

  use ProphecyTrait;

  /**
   * The service under test.
   */
  protected ParameterResolver $resolver;

  /**
   * The logger double, kept so tests can assert on notice() calls.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  protected $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->logger = $this->prophesize(LoggerInterface::class);
    // No Key module in a unit context: the resolver is a passthrough, so these
    // tests exercise parameter resolution unchanged.
    $secretResolver = new SecretReferenceResolver(
      $this->prophesize(ConfigFactoryInterface::class)->reveal(),
      new ResolvedSecretRegistry(),
      NULL,
    );
    $this->resolver = new ParameterResolver($this->logger->reveal(), $secretResolver);
  }

  /**
   * Resolves and narrows the result to the concrete ParameterBag.
   *
   * ParameterResolverInterface::resolve() is typed to the interface, which
   * does not declare sourceOf()/with(); the concrete class is what the
   * resolver actually returns, so narrowing here is what lets the rest of
   * this file call the provenance-specific API.
   *
   * @param array<string, mixed> $parameterSchema
   *   The plugin's declared parameter schema.
   * @param array<string, array<string, mixed>> $entityConfig
   *   Entity parameter configuration.
   * @param array<string, mixed> $workflowValues
   *   Workflow (author) config values.
   * @param array<string, mixed> $runtimeInputs
   *   Runtime input values.
   *
   * @phpstan-param array{type?: string, properties?: array<string, array<string, mixed>>, ...<string, mixed>} $parameterSchema
   *
   * @return \Drupal\flowdrop\DTO\ParameterBag
   *   The resolved bag.
   */
  private function resolveBag(
    array $parameterSchema,
    array $entityConfig,
    array $workflowValues,
    array $runtimeInputs,
  ): ParameterBag {
    $bag = $this->resolver->resolve($parameterSchema, $entityConfig, $workflowValues, $runtimeInputs);
    $this->assertInstanceOf(ParameterBag::class, $bag);
    return $bag;
  }

  /**
   * Each Priority tier stamps its own provenance onto the resolved value.
   *
   * Covers spec-registry: CFG-14 (every resolved value carries its tier).
   */
  public function testResolvedValuesCarryTheirWinningTier(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'wired' => ['type' => 'string'],
        'authored' => ['type' => 'string'],
        'unset' => ['type' => 'string', 'default' => 'schema-fallback'],
      ],
    ];
    $entityConfig = [
      'wired' => ['connectable' => TRUE, 'configurable' => TRUE],
      'authored' => ['connectable' => TRUE, 'configurable' => TRUE],
      'unset' => ['connectable' => TRUE, 'configurable' => TRUE],
    ];
    $workflowValues = ['authored' => 'from-config'];
    $runtimeInputs = ['wired' => 'from-runtime'];

    $bag = $this->resolveBag($schema, $entityConfig, $workflowValues, $runtimeInputs);

    $this->assertSame(ParameterProvenanceInterface::SOURCE_RUNTIME, $bag->sourceOf('wired'));
    $this->assertSame(ParameterProvenanceInterface::SOURCE_CONFIG, $bag->sourceOf('authored'));
    $this->assertSame(ParameterProvenanceInterface::SOURCE_DEFAULT, $bag->sourceOf('unset'));
  }

  /**
   * An unresolved property is NULL in the bag with SOURCE_DEFAULT provenance.
   *
   * Covers spec-registry: CFG-14 (unresolved is a default, not an absence).
   */
  public function testUnresolvedPropertyIsDefaultProvenanceWithNullValue(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['ghost' => ['type' => 'string']],
    ];
    $entityConfig = ['ghost' => ['connectable' => TRUE, 'configurable' => TRUE]];

    $bag = $this->resolveBag($schema, $entityConfig, [], []);

    $this->assertNull($bag->get('ghost'));
    $this->assertSame(ParameterProvenanceInterface::SOURCE_DEFAULT, $bag->sourceOf('ghost'));
  }

  /**
   * A dynamic port value forwarded from runtime inputs is stamped RUNTIME.
   *
   * Covers spec-registry: CFG-14 (dynamic forwards are runtime provenance).
   */
  public function testDynamicForwardIsStampedRuntime(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'dynamicInputs' => ['type' => 'array', 'default' => []],
      ],
    ];
    $entityConfig = ['dynamicInputs' => ['configurable' => TRUE]];
    $workflowValues = [
      'dynamicInputs' => [
        ['name' => 'first_name', 'label' => 'First Name', 'dataType' => 'string'],
      ],
    ];
    $runtimeInputs = ['first_name' => 'Ada'];

    $bag = $this->resolveBag($schema, $entityConfig, $workflowValues, $runtimeInputs);

    $this->assertSame('Ada', $bag->get('first_name'));
    $this->assertSame(ParameterProvenanceInterface::SOURCE_RUNTIME, $bag->sourceOf('first_name'));
  }

  /**
   * The with() method sheds provenance for replaced names, keeps it for others.
   *
   * Covers spec-registry: CFG-14 (with() sheds provenance for replaced names).
   */
  public function testWithReplacementShedsProvenance(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'name' => ['type' => 'string'],
        'other' => ['type' => 'string'],
      ],
    ];
    $entityConfig = [
      'name' => ['connectable' => TRUE, 'configurable' => TRUE],
      'other' => ['connectable' => TRUE, 'configurable' => TRUE],
    ];
    $runtimeInputs = ['name' => 'original', 'other' => 'untouched'];

    $bag = $this->resolveBag($schema, $entityConfig, [], $runtimeInputs);
    $replaced = $bag->with(['name' => 'new']);

    $this->assertNull($replaced->sourceOf('name'));
    $this->assertSame(ParameterProvenanceInterface::SOURCE_RUNTIME, $replaced->sourceOf('other'));
  }

  /**
   * An empty runtime value shadowing a non-empty config value logs a notice.
   *
   * Covers both the NULL and the '' runtime cases: presence still wins
   * (CFG-4/CFG-7), the notice merely announces the silent-shadowing shape
   * that shipped issue #3592438.
   *
   * Covers spec-registry: CFG-19 (the notice announcing the shadow).
   */
  public function testEmptyRuntimeShadowingNonEmptyConfigLogsNotice(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['system_prompt' => ['type' => 'string']],
    ];
    $entityConfig = ['system_prompt' => ['connectable' => TRUE, 'configurable' => TRUE]];
    $workflowValues = ['system_prompt' => 'configured text'];

    $this->logger->debug(Argument::cetera())->shouldBeCalled();

    // Case: runtime NULL.
    $this->logger->notice(
      "Empty runtime input for '@name' overrides a non-empty configured value.",
      ['@name' => 'system_prompt'],
    )->shouldBeCalledTimes(2);

    $bagNull = $this->resolveBag($schema, $entityConfig, $workflowValues, ['system_prompt' => NULL]);
    $this->assertNull($bagNull->get('system_prompt'));

    // Case: runtime empty string.
    $bagEmpty = $this->resolveBag($schema, $entityConfig, $workflowValues, ['system_prompt' => '']);
    $this->assertSame('', $bagEmpty->get('system_prompt'));
  }

  /**
   * The notice must NOT fire when config is empty or runtime is substantive.
   *
   * Covers spec-registry: CFG-19 (notice fires only for the shadowing case).
   */
  public function testNoNoticeWhenConfigIsEmptyOrRuntimeIsSubstantive(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['system_prompt' => ['type' => 'string']],
    ];
    $entityConfig = ['system_prompt' => ['connectable' => TRUE, 'configurable' => TRUE]];

    $this->logger->debug(Argument::cetera())->shouldBeCalled();
    $this->logger->notice(Argument::cetera())->shouldNotBeCalled();

    // (a) runtime '' but workflowValues has no entry for the name.
    $bagA = $this->resolveBag($schema, $entityConfig, [], ['system_prompt' => '']);
    $this->assertSame('', $bagA->get('system_prompt'));

    // (b) runtime '' and workflowValues value is also ''.
    $bagB = $this->resolveBag($schema, $entityConfig, ['system_prompt' => ''], ['system_prompt' => '']);
    $this->assertSame('', $bagB->get('system_prompt'));

    // (c) runtime 'real value' over config 'configured'.
    $bagC = $this->resolveBag(
      $schema,
      $entityConfig,
      ['system_prompt' => 'configured'],
      ['system_prompt' => 'real value'],
    );
    $this->assertSame('real value', $bagC->get('system_prompt'));
  }

  /**
   * An internal `__`-prefixed param never logs the shadow notice.
   *
   * Internal params sit outside the whole exposure/configurable gate; the
   * shadow notice is specifically about an author-facing configured value
   * being overridden, which does not apply to internal parameters.
   *
   * Covers spec-registry: CFG-19 (internal params bypass the shadow gate).
   */
  public function testInternalParamNeverLogsTheShadowNotice(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['__marker__' => ['type' => 'string']],
    ];
    $workflowValues = ['__marker__' => 'configured internal value'];

    $this->logger->debug(Argument::cetera())->shouldBeCalled();
    $this->logger->notice(Argument::cetera())->shouldNotBeCalled();

    $bag = $this->resolveBag($schema, [], $workflowValues, ['__marker__' => '']);
    $this->assertSame('', $bag->get('__marker__'));
  }

}
