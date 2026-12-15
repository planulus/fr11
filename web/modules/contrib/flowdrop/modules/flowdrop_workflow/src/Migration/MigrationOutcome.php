<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Migration;

/**
 * The outcome of a single workflow migration operation.
 *
 * @api
 */
enum MigrationOutcome: string {

  // The operation mutated the workflow, validated, and was saved.
  case Applied = 'applied';

  // The operation was refused before mutating anything; nothing was saved.
  case Refused = 'refused';

  // The operation found nothing to do (already migrated) and saved nothing.
  case Noop = 'noop';

}
