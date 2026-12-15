<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Messenger\MessengerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Messenger;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Messenger node processor.
 *
 * Messenger has NO throw statements: message coercion (numeric/array/
 * object/bool/null) always degrades to a displayable string in-band, and an
 * unrecognised "type" simply falls to the switch's "status" default arm —
 * there is no error-edge contract to bind to RT-ERR here.
 *
 * Messenger implements HasSideEffectsInterface (it mutates the session
 * message queue). Per spec-registry RT-GATE-15, a shipped side-effecting
 * node type must state its confirmation policy rather than leave it to the
 * gate's fail-safe derivation, and `messenger` is one of the types whose
 * `config/install` declares `confirmation.policy: skip` for exactly that
 * reason — asserted here as a marker-interface contract, not re-exercising
 * the gate runtime itself (that lives in ShippedConfirmationPolicyTest /
 * ShippedConfirmationGovernanceTest).
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(Messenger::class)]
class MessengerTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a Messenger processor instance wired to a mock messenger.
   *
   * @param \Drupal\Core\Messenger\MessengerInterface|null $messenger
   *   An explicit messenger mock, or NULL to create a fresh one.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Messenger
   *   The processor instance.
   */
  private function createProcessor(?MessengerInterface $messenger = NULL): Messenger {
    $processor = new Messenger([], 'messenger', ['id' => 'messenger']);
    $processor->setMessenger($messenger ?? $this->createMock(MessengerInterface::class));
    return $processor;
  }

  /**
   * Type-narrows a string-valued key of a process() payload.
   *
   * @param array<string, mixed> $result
   *   The process() return value.
   * @param string $key
   *   The key to narrow.
   *
   * @return string
   *   The narrowed value.
   */
  private function stringOf(array $result, string $key): string {
    $value = $result[$key];
    $this->assertIsString($value);
    return $value;
  }

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = Messenger::create($container, [], 'messenger', ['id' => 'messenger']);
    $this->assertInstanceOf(Messenger::class, $processor);
  }

  /**
   * Tests Messenger declares the shipped HasSideEffectsInterface marker.
   */
  public function testImplementsHasSideEffectsInterface(): void {
    $this->assertInstanceOf(HasSideEffectsInterface::class, $this->createProcessor());
  }

  /**
   * Tests the "status" type (the default) calls addStatus() exactly once.
   */
  public function testStatusIsDefaultTypeAndCallsAddStatus(): void {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addStatus')->with('hello');
    $messenger->expects($this->never())->method('addWarning');
    $messenger->expects($this->never())->method('addError');

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag(['message' => 'hello']));

    $this->assertSame('hello', $result['message']);
    $this->assertSame('status', $result['type']);
    $this->assertTrue($result['displayed']);
  }

  /**
   * Tests the "warning" type calls addWarning() exactly once.
   */
  public function testWarningTypeCallsAddWarning(): void {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addWarning')->with('careful');
    $messenger->expects($this->never())->method('addStatus');
    $messenger->expects($this->never())->method('addError');

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag(['message' => 'careful', 'type' => 'warning']));

    $this->assertSame('warning', $result['type']);
    $this->assertTrue($result['displayed']);
  }

  /**
   * Tests the "error" type calls addError() exactly once.
   */
  public function testErrorTypeCallsAddError(): void {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addError')->with('bad');
    $messenger->expects($this->never())->method('addStatus');
    $messenger->expects($this->never())->method('addWarning');

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag(['message' => 'bad', 'type' => 'error']));

    $this->assertSame('error', $result['type']);
  }

  /**
   * Tests an unrecognised "type" falls to the switch's default (status) arm.
   *
   * The returned "type" key still echoes the raw unrecognised value even
   * though addStatus() (not some "unknown" handler) is what actually fires.
   */
  public function testUnknownTypeFallsThroughToStatusButEchoesRawType(): void {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addStatus');

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag(['message' => 'x', 'type' => 'not_a_real_type']));

    $this->assertSame('not_a_real_type', $result['type']);
  }

  /**
   * Tests a missing "message" defaults to an empty string and still displays.
   */
  public function testMissingMessageDefaultsToEmptyString(): void {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addStatus')->with('');

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame('', $result['message']);
  }

  /**
   * Tests a numeric message is coerced to its string representation.
   */
  public function testNumericMessageCoercedToString(): void {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addStatus')->with('42');

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag(['message' => 42]));

    $this->assertSame('42', $result['message']);
  }

  /**
   * Tests a boolean message is coerced via its scalar string cast.
   *
   * (bool) TRUE casts to "1"; (bool) FALSE casts to "" — both are scalar,
   * so they take the trailing is_scalar($message) branch, not the
   * array/object JSON path.
   */
  public function testBooleanMessageCoercedToScalarString(): void {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addStatus')->with('1');

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag(['message' => TRUE]));

    $this->assertSame('1', $result['message']);
  }

  /**
   * Tests an array message is pretty-printed as JSON.
   */
  public function testArrayMessageEncodesToPrettyJson(): void {
    $messenger = $this->createMock(MessengerInterface::class);

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag(['message' => ['a' => 1]]));

    $this->assertIsString($result['message']);
    $this->assertSame(['a' => 1], json_decode($result['message'], TRUE));
    // JSON_PRETTY_PRINT means the encoded string spans multiple lines.
    $this->assertStringContainsString("\n", $result['message']);
  }

  /**
   * Tests an object message is also routed through the JSON-encode branch.
   */
  public function testObjectMessageEncodesToJson(): void {
    $processor = $this->createProcessor();
    $object = new \stdClass();
    $object->greeting = 'hi';

    $result = $processor->process(new ParameterBag(['message' => $object]));

    $this->assertSame(['greeting' => 'hi'], json_decode($this->stringOf($result, 'message'), TRUE));
  }

  /**
   * Tests a value json_encode() cannot serialize degrades to a named label.
   *
   * An array containing NAN fails json_encode() (JSON_ERROR_INF_OR_NAN), so
   * the fallback sprintf("<unencodable %s>", get_debug_type($message)) fires
   * instead of silently emitting an empty message.
   */
  public function testUnencodableArrayDegradesToNamedLabel(): void {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addStatus')->with('<unencodable array>');

    $processor = $this->createProcessor($messenger);
    $result = $processor->process(new ParameterBag(['message' => ['x' => NAN]]));

    $this->assertSame('<unencodable array>', $result['message']);
  }

  /**
   * Tests the parameter schema marks "message" required with a type enum.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertTrue($this->assertArrayPath($schema, 'properties.message.required'));
    $this->assertSame(['status', 'warning', 'error'], $this->assertArrayPath($schema, 'properties.type.enum'));
    $this->assertSame('status', $this->assertArrayPath($schema, 'properties.type.default'));
  }

  /**
   * Tests the output schema declares the three output keys.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('message', $properties);
    $this->assertArrayHasKey('type', $properties);
    $this->assertArrayHasKey('displayed', $properties);
    $this->assertSame('boolean', $this->assertArrayPath($schema, 'properties.displayed.type'));
  }

}
