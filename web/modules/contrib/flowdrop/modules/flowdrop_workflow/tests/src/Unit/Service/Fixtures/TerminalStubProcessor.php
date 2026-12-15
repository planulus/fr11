<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Service\Fixtures;

use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TerminalNodeProcessorInterface;

/**
 * A terminal-node stub used to exercise WorkflowValidator reachability checks.
 *
 * The validator reads terminal-ness from the plugin definition's class via
 * is_subclass_of (no instantiation), so a bare marker implementation suffices.
 */
final class TerminalStubProcessor implements TerminalNodeProcessorInterface {
}
