<?php

namespace Drupal\eca\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

/**
 * Rebuilds the state of subscribed events.
 *
 * @see \Drupal\eca\Drush\Commands\EcaCommands::rebuildSubscribedEvents()
 */
#[AsCommand(
  name: 'eca:subscriber:rebuild',
  description: 'Rebuild the state of subscribed events.',
)]
final class SubscriberRebuildCommand {

  /**
   * Constructs a SubscriberRebuildCommand object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Rebuilds the state of subscribed events.
   */
  public function __invoke(): int {
    /** @var \Drupal\eca\Entity\EcaStorage $storage */
    $storage = $this->entityTypeManager->getStorage('eca');
    $storage->rebuildSubscribedEvents();
    return Command::SUCCESS;
  }

}
