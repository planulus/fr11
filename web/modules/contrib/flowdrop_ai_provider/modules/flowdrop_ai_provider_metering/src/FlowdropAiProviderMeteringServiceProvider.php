<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider_metering;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\flowdrop_ai_provider_metering\Cost\AiMeteringCostCalculator;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Replaces the null cost calculator of flowdrop_ai_provider.
 *
 * The replacement is made in alter(), which runs after every module's
 * services.yml is loaded, so it does not depend on the module load order.
 */
final class FlowdropAiProviderMeteringServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    // The public cost calculator exists from AI Metering 1.1.0. With an older
    // release, keep the null calculator so the container still builds.
    if (!$container->hasDefinition('ai_metering.cost_calculator')) {
      return;
    }
    $container->getDefinition('flowdrop_ai_provider.cost_calculator')
      ->setClass(AiMeteringCostCalculator::class)
      ->setArguments([
        new Reference('ai_metering.cost_calculator'),
      ]);
  }

}
