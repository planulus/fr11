<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\ParameterResolverInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Pins secret redaction at the gate-request boundary.
 *
 * The promptArgs are persisted verbatim in the interrupt message body, so every
 * parameter a secret was substituted into must arrive there as '<secret>' —
 * the WHOLE value, because substitution may be partial ("Bearer <token>")
 * or nested inside an array. consentArgs must keep the real values: the
 * consent hash binds to the exact call and only the digest is persisted.
 *
 * Covers spec-registry: RT-GATE-12 (resolved secrets never persist in the
 * gate prompt; the consent hash still binds to the real values).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(NodeRuntimeService::class)]
class NodeRuntimeServiceGateRedactionTest extends UnitTestCase {

  use ProphecyTrait;

  private const SECRET = 'sk_live_do_not_leak';

  /**
   * Calls the protected buildGateRequest() with a prepared fixture.
   *
   * @param \Drupal\flowdrop\DTO\ParameterBag $bag
   *   The resolved parameter bag under test.
   *
   * @return \Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest
   *   The built gate request.
   */
  private function buildWith(ParameterBag $bag): ConfirmationGateRequest {
    $service = new NodeRuntimeService(
      $this->prophesize(ExecutionLoggerInterface::class)->reveal(),
      $this->prophesize(EventDispatcherInterface::class)->reveal(),
      $this->prophesize(FlowDropNodeProcessorPluginManager::class)->reveal(),
      $this->prophesize(RealTimeManagerInterface::class)->reveal(),
      $this->prophesize(ParameterResolverInterface::class)->reveal(),
      $this->prophesize(EntityTypeManagerInterface::class)->reveal(),
    );

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getConfirmation()->willReturn(ConfirmationSettings::defaults());
    // `token` is config-only (not connectable): excluded from the prompt by
    // the fillable ceiling regardless of redaction. The rest are fillable.
    $nodeType->getParameters()->willReturn([
      'url' => ['connectable' => TRUE],
      'auth' => ['connectable' => TRUE],
      'headers' => ['connectable' => TRUE],
      'token' => ['connectable' => FALSE],
    ]);
    $nodeType->getLabel()->willReturn('HTTP Request');

    $method = new \ReflectionMethod(NodeRuntimeService::class, 'buildGateRequest');
    $request = $method->invoke(
      $service,
      'exec-1',
      'call',
      42,
      $nodeType->reveal(),
      $bag,
      [],
      [],
    );
    $this->assertInstanceOf(ConfirmationGateRequest::class, $request);
    return $request;
  }

  /**
   * Secret-bearing values are '<secret>' in the prompt, real in the consent.
   *
   * Both the partial (string) and the nested (array) substitution shapes
   * are redacted wholesale by top-level name.
   */
  public function testSecretBearingValuesAreRedactedInThePromptOnly(): void {
    $request = $this->buildWith(new ParameterBag(
      [
        'url' => 'https://example.com/hook',
        'auth' => 'Bearer ' . self::SECRET,
        'headers' => ['Authorization' => 'Bearer ' . self::SECRET],
        'token' => self::SECRET,
        '__interrupt_id__' => 'plumbing',
      ],
      ['auth', 'headers', 'token'],
    ));

    // The consent hash input keeps the real values (internal params out).
    $this->assertSame([
      'url' => 'https://example.com/hook',
      'auth' => 'Bearer ' . self::SECRET,
      'headers' => ['Authorization' => 'Bearer ' . self::SECRET],
      'token' => self::SECRET,
    ], $request->consentArgs);

    // The prompt redacts whole values by name: the partial and the nested
    // substitution alike; a non-secret value survives untouched.
    $this->assertSame([
      'url' => 'https://example.com/hook',
      'auth' => '<secret>',
      'headers' => '<secret>',
    ], $request->promptArgs);
  }

  /**
   * A bag without secrets passes through unredacted.
   */
  public function testSecretFreeBagIsUntouched(): void {
    $request = $this->buildWith(new ParameterBag(
      ['url' => 'https://example.com/hook'],
    ));

    $this->assertSame(['url' => 'https://example.com/hook'], $request->promptArgs);
  }

}
