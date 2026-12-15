<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Compiler\Fixtures;

use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolPassthroughInterface;

/**
 * A stub processor that forwards tools (ToolBox-like).
 *
 * Used to exercise class-based passthrough detection in the tool-graph
 * flattener and the tool-consumer validator.
 */
class ToolPassthroughStub implements ToolPassthroughInterface {

}
