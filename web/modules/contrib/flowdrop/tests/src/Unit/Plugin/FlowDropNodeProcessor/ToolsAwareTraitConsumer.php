<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\DTO\Tool\ToolCollectionInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareTrait;

/**
 * A processor-like ToolsAwareTrait consumer exposing its protected accessors.
 *
 * A named class rather than an anonymous one so the test can declare the
 * subject's type and reach these methods through it.
 *
 * @see \Drupal\Tests\flowdrop\Unit\Plugin\FlowDropNodeProcessor\ToolsAwareTraitTest
 */
final class ToolsAwareTraitConsumer {

  use ToolsAwareTrait;

  /**
   * Exposes the protected tool collection accessor.
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolCollectionInterface
   *   The injected tool collection, or an empty one.
   */
  public function tools(): ToolCollectionInterface {
    return $this->getTools();
  }

  /**
   * Exposes the protected connected-tools accessor.
   *
   * @return array<int, \Drupal\flowdrop\DTO\Tool\ToolBindingInterface>
   *   The connected tool bindings.
   */
  public function connected(): array {
    return $this->getConnectedTools();
  }

}
