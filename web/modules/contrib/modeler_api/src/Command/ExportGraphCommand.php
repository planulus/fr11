<?php

namespace Drupal\modeler_api\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\modeler_api\Api;
use Drupal\modeler_api\Plugin\ModelOwnerPluginManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Exports a model as a standalone graph artifact.
 */
#[AsCommand(
  name: 'modeler-api:model:export-graph',
  description: 'Export a model as a standalone graph artifact.',
)]
class ExportGraphCommand {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModelOwnerPluginManager $modelOwnerPluginManager,
    protected Api $api,
  ) {}

  /**
   * Runs the command.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Argument(description: 'The owner of the model.')] string $owner_id,
    #[Argument(description: 'The ID of the model.')] string $id,
    #[Option(description: 'The file where to store the graph artifact.')] ?string $destination = NULL,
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

    $modeler = $owner->getModeler($model);
    $graph = $this->api->exportModelGraph($owner, $model);
    if ($modeler === NULL || $graph === NULL) {
      $io->error('The modeler does not support standalone graph exports.');
      return Command::FAILURE;
    }

    if ($destination === NULL) {
      $destination = $id . '.' . ($modeler->getRawFileExtension() ?? 'data');
    }
    if (file_put_contents($destination, $graph) === FALSE) {
      $io->error('The graph artifact could not be written.');
      return Command::FAILURE;
    }
    $io->success(sprintf('The graph artifact was written to %s.', $destination));
    return Command::SUCCESS;
  }

}
