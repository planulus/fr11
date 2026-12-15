<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Compiler\Fixtures;

use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareTrait;

/**
 * A stub consumer that implements the tool capability.
 *
 * Used to exercise ToolConsumerValidator's class-based capability detection.
 */
class ToolsAwareConsumerStub implements ToolsAwareInterface {

  use ToolsAwareTrait;

}
