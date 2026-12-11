<?php

namespace Drupal\modeler_api\Command;

use Drupal\modeler_api\Update;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Updates all existing models calling ::updateModel in their modeler.
 */
#[AsCommand(
  name: 'modeler-api:update',
  description: 'Update all models if plugins got changed.',
)]
class UpdateCommand {

  public function __construct(
    protected Update $update,
  ) {}

  /**
   * Runs the command.
   */
  public function __invoke(InputInterface $input, OutputInterface $output): int {
    $this->update->updateAllModels();
    $infos = $this->update->getInfos();
    $errors = $this->update->getErrors();
    $warnings = $this->update->getWarnings();
    $io = new SymfonyStyle($input, $output);
    if ($infos) {
      $io->info(implode(PHP_EOL, $infos));
    }
    if ($errors) {
      $io->error(implode(PHP_EOL, $errors));
    }
    if ($warnings) {
      $io->warning(implode(PHP_EOL, $warnings));
    }
    $io->info("Models not requiring updates: " . count($infos));
    $io->info("Models updated: " . count($warnings));
    $io->info("Errors reported: " . count($errors));
    return Command::SUCCESS;
  }

}
