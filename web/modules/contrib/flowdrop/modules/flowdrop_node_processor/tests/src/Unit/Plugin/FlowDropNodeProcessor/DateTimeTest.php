<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DateTime;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DateTime node processor.
 *
 * DateTime has NO throw statements of its own: an unrecognised "operation"
 * simply falls through the switch, leaving the primary "datetime" result at
 * its initial empty string while "timestamp"/"iso" are still populated from
 * the same $now instance. There is no error-edge contract to bind to RT-ERR
 * here. The one throw path it does have is the timezone: \DateTimeZone
 * rejects an unrecognised identifier with a plain \Exception, which
 * process() rewraps as the \RuntimeException the error-edge channel routes
 * on (see testInvalidTimezoneThrowsRuntimeException()).
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(DateTime::class)]
class DateTimeTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a DateTime processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DateTime
   *   The processor instance.
   */
  private function createProcessor(): DateTime {
    return new DateTime([], 'date_time', ['id' => 'date_time']);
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
    $processor = DateTime::create($container, [], 'date_time', ['id' => 'date_time']);
    $this->assertInstanceOf(DateTime::class, $processor);
  }

  /**
   * Tests the "current" operation (the default) formats "now".
   */
  public function testCurrentIsDefaultOperationAndFormatsNow(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame('current', $result['operation']);
    $this->assertSame('UTC', $result['timezone']);
    $this->assertSame('Y-m-d H:i:s', $result['format']);
    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $this->stringOf($result, 'datetime'));
  }

  /**
   * Tests "current" honours a custom format string.
   */
  public function testCurrentHonoursCustomFormat(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['operation' => 'current', 'format' => 'Y']));

    $this->assertMatchesRegularExpression('/^\d{4}$/', $this->stringOf($result, 'datetime'));
    $this->assertSame('Y', $result['format']);
  }

  /**
   * Tests the "timestamp" operation returns the same integer twice.
   *
   * The switch case reads $now->getTimestamp() into "datetime", and the
   * unconditional trailing "timestamp" key reads it again from the same
   * (never-mutated) $now instance, so the two must agree exactly.
   */
  public function testTimestampOperationMatchesTrailingTimestampKey(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['operation' => 'timestamp']));

    $this->assertIsInt($result['datetime']);
    $this->assertSame($result['timestamp'], $result['datetime']);
  }

  /**
   * Tests the "iso" operation returns the same string twice.
   *
   * Same reasoning as the timestamp case: the switch case and the trailing
   * "iso" key both format the same $now with "c".
   */
  public function testIsoOperationMatchesTrailingIsoKey(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['operation' => 'iso']));

    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $this->stringOf($result, 'datetime'));
    $this->assertSame($result['iso'], $result['datetime']);
  }

  /**
   * Tests the "unix" operation returns the current Unix timestamp.
   */
  public function testUnixOperationReturnsUnixTimestamp(): void {
    $processor = $this->createProcessor();
    $before = time();
    $result = $processor->process(new ParameterBag(['operation' => 'unix']));
    $after = time();

    $this->assertIsInt($result['datetime']);
    $this->assertGreaterThanOrEqual($before, $result['datetime']);
    $this->assertLessThanOrEqual($after, $result['datetime']);
  }

  /**
   * Tests an unrecognised operation leaves "datetime" at its initial "".
   *
   * The switch has no default arm, so an unmatched operation string never
   * assigns $result — it stays the empty string the variable started as,
   * while "timestamp"/"iso" are still populated unconditionally.
   */
  public function testUnknownOperationLeavesDatetimeEmpty(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['operation' => 'not_a_real_operation']));

    $this->assertSame('', $result['datetime']);
    $this->assertSame('not_a_real_operation', $result['operation']);
    $this->assertIsInt($result['timestamp']);
    $this->assertIsString($result['iso']);
  }

  /**
   * Tests a custom timezone is honoured and echoed back.
   */
  public function testCustomTimezoneIsHonoured(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'iso',
      'timezone' => 'Asia/Tokyo',
    ]));

    $this->assertSame('Asia/Tokyo', $result['timezone']);
    // Tokyo is UTC+9 with no DST, so the offset is always "+09:00".
    $this->assertStringEndsWith('+09:00', $this->stringOf($result, 'iso'));
  }

  /**
   * Tests an invalid timezone takes the error edge instead of failing the run.
   *
   * \DateTimeZone's constructor throws a plain \Exception on an unrecognised
   * identifier. Left unrewrapped that failed the whole run (ERR-3) rather
   * than routing to the node's error edge; process() now converts it, and
   * keeps the native exception as the cause.
   *
   * spec-registry: ERR-1
   */
  public function testInvalidTimezoneThrowsRuntimeException(): void {
    $processor = $this->createProcessor();

    try {
      $processor->process(new ParameterBag(['timezone' => 'Not/A_Real_Zone']));
      $this->fail('Expected a \RuntimeException for an unknown timezone.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('Not/A_Real_Zone', $exception->getMessage());
      $this->assertNotNull($exception->getPrevious());
    }
  }

  /**
   * Tests the parameter schema declares the operation enum and defaults.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame(
      ['current', 'timestamp', 'iso', 'unix'],
      $this->assertArrayPath($schema, 'properties.operation.enum'),
    );
    $this->assertSame('current', $this->assertArrayPath($schema, 'properties.operation.default'));
    $this->assertSame('Y-m-d H:i:s', $this->assertArrayPath($schema, 'properties.format.default'));
    $this->assertSame('UTC', $this->assertArrayPath($schema, 'properties.timezone.default'));
  }

  /**
   * Tests the output schema declares all six output keys.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    foreach (['datetime', 'timestamp', 'format', 'timezone', 'operation', 'iso'] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
    $this->assertSame('integer', $this->assertArrayPath($schema, 'properties.timestamp.type'));
  }

}
