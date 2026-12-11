<?php

namespace Drupal\modeler_api\Drush\Commands;

use Drupal\modeler_api\Command\DisableCommand as BaseDisableCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Makes the command available to Drush 13.
 */
#[AsCommand(
  name: 'modeler-api:disable',
  description: 'Disable all models of an owner plugin.',
  aliases: ['modeler_api:disable'],
)]
final class DisableCommand extends BaseDisableCommand {

  /**
   * Creates the command from the container.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('plugin.manager.modeler_api.model_owner'),
    );
  }

}
