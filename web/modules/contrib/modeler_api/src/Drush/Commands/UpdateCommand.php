<?php

namespace Drupal\modeler_api\Drush\Commands;

use Drupal\modeler_api\Command\UpdateCommand as BaseUpdateCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Makes the command available to Drush 13.
 */
#[AsCommand(
  name: 'modeler-api:update',
  description: 'Update all models if plugins got changed.',
  aliases: ['modeler_api:update'],
)]
final class UpdateCommand extends BaseUpdateCommand {

  /**
   * Creates the command from the container.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('modeler_api.update'),
    );
  }

}
