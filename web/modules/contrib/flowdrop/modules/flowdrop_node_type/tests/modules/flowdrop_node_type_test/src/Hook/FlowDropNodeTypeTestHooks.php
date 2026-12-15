<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Hook implementations for the flowdrop_node_type test support module.
 */
class FlowDropNodeTypeTestHooks {

  public function __construct(
    protected readonly StateInterface $state,
  ) {}

  /**
   * Implements hook_flowdrop_node_processor_info_alter().
   *
   * Injects a processor definition whose class does not exist — the shape a
   * site is left with when a provider module's code is removed while its
   * definition is still referenced — so tests can pin the confirmation
   * gate's fail-closed derivation against an unresolvable CLASS (a missing
   * DEFINITION needs no fixture). Gated behind state so the broken
   * definition never leaks into unrelated tests.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The processor definitions, keyed by namespaced plugin ID.
   */
  #[Hook('flowdrop_node_processor_info_alter')]
  public function processorInfoAlter(array &$definitions): void {
    if (!$this->state->get('flowdrop_node_type_test.vanished_probe')) {
      return;
    }
    $definitions['flowdrop_node_type_test:vanished_probe'] = [
      'id' => 'flowdrop_node_type_test:vanished_probe',
      'original_id' => 'vanished_probe',
      'provider' => 'flowdrop_node_type_test',
      'class' => 'Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor\VanishedProbe',
      'label' => 'Vanished Probe',
    ];
  }

}
