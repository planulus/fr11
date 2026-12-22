<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Entity;

/**
 * The status of an explorer run.
 */
enum ExplorerRunStatus: string {

  // The run is in flight.
  case Running = 'running';

  // The run finished.
  case Success = 'success';

  // The run failed.
  case Error = 'error';

  // The run was cancelled.
  case Cancelled = 'cancelled';

}
