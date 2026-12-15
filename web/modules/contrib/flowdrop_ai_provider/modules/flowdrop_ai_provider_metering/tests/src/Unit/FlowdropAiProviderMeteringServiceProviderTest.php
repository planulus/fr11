<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider_metering\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_ai_provider\Cost\NullCostCalculator;
use Drupal\flowdrop_ai_provider_metering\Cost\AiMeteringCostCalculator;
use Drupal\flowdrop_ai_provider_metering\FlowdropAiProviderMeteringServiceProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests when the AI Metering cost calculator replaces the null one.
 */
#[CoversClass(FlowdropAiProviderMeteringServiceProvider::class)]
#[Group('flowdrop_ai_provider_metering')]
final class FlowdropAiProviderMeteringServiceProviderTest extends UnitTestCase {

  /**
   * Builds a container with the null cost calculator of flowdrop_ai_provider.
   */
  private function container(): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->register('flowdrop_ai_provider.cost_calculator', NullCostCalculator::class);
    return $container;
  }

  /**
   * Tests that the calculator is replaced when AI Metering provides one.
   */
  public function testReplacedWithAiMeteringCostCalculator(): void {
    $container = $this->container();
    $container->register('ai_metering.cost_calculator', \stdClass::class);

    (new FlowdropAiProviderMeteringServiceProvider())->alter($container);

    $definition = $container->getDefinition('flowdrop_ai_provider.cost_calculator');
    $this->assertSame(AiMeteringCostCalculator::class, $definition->getClass());
    $this->assertSame('ai_metering.cost_calculator', (string) $definition->getArgument(0));
  }

  /**
   * Tests that an AI Metering release without the calculator changes nothing.
   */
  public function testKeptWithoutAiMeteringCostCalculator(): void {
    $container = $this->container();

    (new FlowdropAiProviderMeteringServiceProvider())->alter($container);

    $definition = $container->getDefinition('flowdrop_ai_provider.cost_calculator');
    $this->assertSame(NullCostCalculator::class, $definition->getClass());
    $this->assertSame([], $definition->getArguments());
  }

}
