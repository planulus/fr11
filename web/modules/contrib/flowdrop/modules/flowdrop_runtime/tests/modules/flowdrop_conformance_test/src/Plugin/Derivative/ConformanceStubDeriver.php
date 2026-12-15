<?php

declare(strict_types=1);

namespace Drupal\flowdrop_conformance_test\Plugin\Derivative;

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;
use Drupal\Core\State\StateInterface;
use Drupal\flowdrop_conformance_test\ConformanceStateKeys;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Mints one stub processor derivative per fixture-declared node type.
 *
 * The conformance harness writes the fixture's `node_types` block to state
 * (ConformanceStateKeys::TYPES) and clears the processor plugin manager's
 * cached definitions; this deriver then produces `conformance_stub:{type}`
 * (or `conformance_branching_stub:{type}` for branching types) so each
 * fixture type gets its own parameter schema through a distinct plugin id —
 * the runtime resolves schemas per plugin, not per node-type entity.
 */
final class ConformanceStubDeriver extends DeriverBase implements ContainerDeriverInterface {

  public function __construct(
    private readonly StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, $base_plugin_id): static {
    return new static($container->get('state'));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $base_plugin_definition
   *   The base plugin definition.
   *
   * @return array<string, array<string, mixed>>
   *   The derivative definitions keyed by fixture type id.
   */
  public function getDerivativeDefinitions($base_plugin_definition): array {
    $types = $this->state->get(ConformanceStateKeys::TYPES, []);
    if (!is_array($types)) {
      return [];
    }
    $baseId = $base_plugin_definition['id'] ?? '';
    $wantBranching = $baseId === 'conformance_branching_stub';

    $this->derivatives = [];
    foreach ($types as $typeId => $declaration) {
      $branching = (bool) (is_array($declaration) ? ($declaration['branching'] ?? FALSE) : FALSE);
      if ($branching === $wantBranching) {
        $this->derivatives[(string) $typeId] = $base_plugin_definition;
      }
    }
    return $this->derivatives;
  }

}
