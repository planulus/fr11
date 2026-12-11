<?php

namespace Drupal\modeler_api\Drush\Commands;

use Drupal\modeler_api\Command\ExportCommand as BaseExportCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Makes the command available to Drush 13.
 */
#[AsCommand(
  name: 'modeler-api:model:export',
  description: 'Export a model as a recipe.',
  aliases: ['modeler_api:model:export'],
)]
final class ExportCommand extends BaseExportCommand {

  /**
   * Creates the command from the container.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('plugin.manager.modeler_api.model_owner'),
      $container->get('modeler_api.export.recipe'),
    );
  }

}
