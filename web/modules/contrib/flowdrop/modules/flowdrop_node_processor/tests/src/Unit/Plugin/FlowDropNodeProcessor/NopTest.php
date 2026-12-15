<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Nop;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Nop (no-operation) node processor.
 *
 * At 7 statements, the coverage-program plan (W1c) explicitly judges Nop
 * "not worth a dedicated class — fold it into a shared smoke test", but no
 * existing shared node-processor smoke test exists in this module to fold
 * it into (each sibling processor already gets its own class, and building
 * a new shared file just for this one plugin would cost more structure
 * than the 3 assertions below buy back). So this stays a small dedicated
 * class matching the module's established one-class-per-processor
 * convention, kept intentionally minimal rather than padded to match its
 * siblings' depth. No throw path, no error-edge contract to bind to RT-ERR.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(Nop::class)]
class NopTest extends TestCase {

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = Nop::create($container, [], 'nop', ['id' => 'nop']);
    $this->assertInstanceOf(Nop::class, $processor);
  }

  /**
   * Tests process() always returns an empty array, regardless of input.
   */
  public function testProcessAlwaysReturnsEmptyArray(): void {
    $processor = new Nop([], 'nop', ['id' => 'nop']);

    $this->assertSame([], $processor->process(new ParameterBag([])));
    $this->assertSame([], $processor->process(new ParameterBag(['anything' => 'ignored'])));
  }

  /**
   * Tests the parameter schema is an empty-properties object.
   */
  public function testParameterSchemaIsEmpty(): void {
    $processor = new Nop([], 'nop', ['id' => 'nop']);

    $this->assertSame(['type' => 'object', 'properties' => []], $processor->getParameterSchema());
  }

  /**
   * Tests the output schema is a well-formed empty-properties object.
   *
   * The override used to return a bare `[]`, omitting "type" and
   * "properties" entirely — the only processor in the module whose output
   * schema was not the ["type" => "object", "properties" => [...]] shape
   * every consumer reads. The override itself stays, because the parent
   * default declares a "data" output Nop never emits.
   */
  public function testOutputSchemaIsEmptyPropertiesObject(): void {
    $processor = new Nop([], 'nop', ['id' => 'nop']);

    $this->assertSame(['type' => 'object', 'properties' => []], $processor->getOutputSchema());
  }

}
