<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Drush\Commands;

use Drupal\flowdrop_playground\PlaygroundSessionMarker;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Drush\Log\DrushLoggerManager;

/**
 * Drush commands for the sessions the Playground created.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PlaygroundSessionCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs a PlaygroundSessionCommands object.
   *
   * @param \Drupal\flowdrop_playground\PlaygroundSessionMarker $marker
   *   Marks the sessions that hold Playground messages.
   */
  public function __construct(
    private readonly PlaygroundSessionMarker $marker,
  ) {
    parent::__construct();
  }

  /**
   * Returns the Drush logger.
   *
   * DrushCommands::logger() is nullable, but Drush always injects the
   * logger before a command method runs; a missing logger is a wiring bug.
   *
   * @return \Drush\Log\DrushLoggerManager
   *   The Drush logger.
   */
  private function log(): DrushLoggerManager {
    $logger = $this->logger();
    if ($logger === NULL) {
      throw new \LogicException("Drush logger is not initialized.");
    }
    return $logger;
  }

  /**
   * Mark the sessions that hold Playground messages as Playground sessions.
   *
   * The 2.7.0 update marks them once, but skips the sessions whose message
   * origins were not backfilled yet (it says how many). Run this after
   * `drush updb` to mark those too. Sessions already marked are left alone,
   * so it is safe to run any number of times. Only the Playground's mark is
   * written; `changed` keeps its value.
   *
   * @return int
   *   The exit code.
   */
  #[CLI\Command(name: "flowdrop:playground:mark-sessions", aliases: ["fd:pg:mark-sessions"])]
  #[CLI\Usage(name: "flowdrop:playground:mark-sessions", description: "Mark every session with a Playground message that is not marked yet.")]
  public function markSessions(): int {
    $marked = $this->marker->markAll();
    $this->log()->success(sprintf("Marked %d Playground session(s).", $marked));
    $unchecked = $this->marker->uncheckedCount();
    if ($unchecked > 0) {
      $this->log()->warning(sprintf(
        "%d session(s) not checked: their message origins are not backfilled yet. Run `drush updb` first, then this command again.",
        $unchecked,
      ));
    }
    return self::EXIT_SUCCESS;
  }

}
