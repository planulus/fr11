<?php

namespace Drupal\eca_development\Drush\Commands;

use Drupal\eca_development\DocsGenerator;
use Drush\Attributes\Command;
use Drush\Attributes\Usage;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * ECA documentation Drush command file.
 *
 * Drush 13 counterpart of the Drupal core console commands, both delegate to
 * the documentation generator.
 *
 * @see \Drupal\eca_development\Command\DocPluginsCommand
 * @see \Drupal\eca_development\Command\DocModelsCommand
 */
final class DocsCommands extends DrushCommands {

  /**
   * Constructs a DocsCommands object.
   */
  public function __construct(
    private readonly DocsGenerator $docsGenerator,
  ) {
    parent::__construct();
  }

  /**
   * Return an instance of these Drush commands.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   *
   * @return \Drupal\eca_development\Drush\Commands\DocsCommands
   *   The instance of Drush commands.
   */
  public static function create(ContainerInterface $container): DocsCommands {
    return new DocsCommands(DocsGenerator::create($container));
  }

  /**
   * Export documentation for all plugins.
   */
  #[Command(name: 'eca:doc:plugins', aliases: [])]
  #[Usage(name: 'eca:doc:plugins', description: 'Export documentation for all plugins.')]
  public function plugins(): void {
    $this->generator()->plugins();
  }

  /**
   * Export documentation for all models.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   */
  #[Command(name: 'eca:doc:models', aliases: [])]
  #[Usage(name: 'eca:doc:models', description: 'Export documentation for all models.')]
  public function models(): void {
    $this->generator()->models();
  }

  /**
   * Returns the documentation generator, logging through Drush.
   *
   * @return \Drupal\eca_development\DocsGenerator
   *   The documentation generator.
   */
  private function generator(): DocsGenerator {
    // Drush sets its logger after the command handler got constructed.
    $logger = $this->logger();
    if ($logger !== NULL) {
      $this->docsGenerator->setLogger($logger);
    }
    return $this->docsGenerator;
  }

}
