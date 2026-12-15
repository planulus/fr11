<?php

namespace Drupal\eca_base\Command;

use Drupal\eca_base\BaseEvents;
use Drupal\eca_base\Event\CustomEvent;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Triggers a custom event with a given event ID.
 *
 * @see \Drupal\eca_base\Drush\Commands\EcaBaseCommands::triggerCustomEvent()
 */
#[AsCommand(
  name: 'eca:trigger:custom_event',
  description: 'Trigger custom event with given event ID.',
  usages: ['eca:trigger:custom_event myevent'],
)]
final class TriggerCustomEventCommand {

  /**
   * Constructs a TriggerCustomEventCommand object.
   *
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   */
  public function __construct(
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Triggers the custom event with the given event ID.
   */
  public function __invoke(
    #[Argument(description: 'The id of the custom event to be triggered.')]
    string $id,
  ): int {
    $this->eventDispatcher->dispatch(new CustomEvent($id, []), BaseEvents::CUSTOM);
    return Command::SUCCESS;
  }

}
