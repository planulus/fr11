<?php

namespace Drupal\modeler_api\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\modeler_api\ExportRecipe;
use Drupal\modeler_api\Plugin\ModelOwnerPluginManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Exports a model as a recipe.
 */
#[AsCommand(
  name: 'modeler-api:model:export',
  description: 'Export a model as a recipe.',
)]
class ExportCommand {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModelOwnerPluginManager $modelOwnerPluginManager,
    protected ExportRecipe $exportRecipe,
  ) {}

  /**
   * Runs the command.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Argument(description: 'The owner of the models.')] string $owner_id,
    #[Argument(description: 'The ID of the model.')] string $id,
    #[Option(description: 'The namespace of the composer package.')] ?string $namespace = NULL,
    #[Option(description: 'The directory where to store the recipe.')] ?string $destination = NULL,
  ): int {
    $io = new SymfonyStyle($input, $output);
    $owner_id = mb_strtolower($owner_id);
    $id = mb_strtolower($id);
    /** @var \Drupal\modeler_api\Plugin\ModelerApiModelOwner\ModelOwnerInterface $owner */
    $owner = $this->modelOwnerPluginManager->createInstance($owner_id);
    /** @var \Drupal\Core\Config\Entity\ConfigEntityInterface|null $model */
    $model = $this->entityTypeManager->getStorage($owner->configEntityTypeId())->load($id);
    if ($model === NULL) {
      $io->error('The given model does not exist!');
      return Command::FAILURE;
    }
    $this->exportRecipe->doExport($owner, $model, NULL, $namespace ?? ExportRecipe::DEFAULT_NAMESPACE, $destination ?? ExportRecipe::DEFAULT_DESTINATION);
    return Command::SUCCESS;
  }

}
