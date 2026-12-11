<?php

namespace Drupal\modeler_api\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\modeler_api\Plugin\ModelOwnerPluginManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Disables all existing models of an owner.
 */
#[AsCommand(
  name: 'modeler-api:disable',
  description: 'Disable all models of an owner plugin.',
)]
class DisableCommand {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModelOwnerPluginManager $modelOwnerPluginManager,
  ) {}

  /**
   * Runs the command.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Argument(description: 'The owner of the models.')] string $owner_id,
  ): int {
    $owner_id = mb_strtolower($owner_id);
    /** @var \Drupal\modeler_api\Plugin\ModelerApiModelOwner\ModelOwnerInterface $owner */
    $owner = $this->modelOwnerPluginManager->createInstance($owner_id);
    /** @var \Drupal\Core\Config\Entity\ConfigEntityInterface $model */
    foreach ($this->entityTypeManager->getStorage($owner->configEntityTypeId())->loadMultiple() as $model) {
      $owner->disable($model);
    }
    return Command::SUCCESS;
  }

}
