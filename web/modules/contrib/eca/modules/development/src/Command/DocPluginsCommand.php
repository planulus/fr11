<?php

namespace Drupal\eca_development\Command;

use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\eca_development\DocsGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Exports documentation for all ECA plugins.
 *
 * @see \Drupal\eca_development\Drush\Commands\DocsCommands::plugins()
 */
#[AsCommand(
  name: 'eca:doc:plugins',
  description: 'Export documentation for all plugins.',
)]
final class DocPluginsCommand {

  /**
   * Constructs a DocPluginsCommand object.
   *
   * @param \Drupal\Core\DependencyInjection\ClassResolverInterface $classResolver
   *   The class resolver, used to defer the documentation generator and its
   *   Modeler API dependencies until the command runs.
   */
  public function __construct(
    private readonly ClassResolverInterface $classResolver,
  ) {}

  /**
   * Exports documentation for all plugins.
   */
  public function __invoke(OutputInterface $output): int {
    /** @var \Drupal\eca_development\DocsGenerator $generator */
    $generator = $this->classResolver->getInstanceFromDefinition(DocsGenerator::class);
    $generator->setLogger(new ConsoleLogger($output));
    $generator->plugins();
    return Command::SUCCESS;
  }

}
