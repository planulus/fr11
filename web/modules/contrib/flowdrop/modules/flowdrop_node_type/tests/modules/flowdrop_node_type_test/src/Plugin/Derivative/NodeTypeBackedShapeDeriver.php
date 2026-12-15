<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\Derivative;

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Derives one port shape per node type entity.
 *
 * The point of the exercise: the shape list follows a source that changes
 * without anybody editing a shape.
 */
final class NodeTypeBackedShapeDeriver extends DeriverBase implements ContainerDeriverInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, $base_plugin_id): static {
    $entityTypeManager = $container->get('entity_type.manager');
    assert($entityTypeManager instanceof EntityTypeManagerInterface);

    return new static($entityTypeManager);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $base_plugin_definition
   *   The base plugin definition.
   *
   * @return array<string, array<string, mixed>>
   *   One derivative per node type entity.
   */
  public function getDerivativeDefinitions($base_plugin_definition): array {
    $derivatives = [];
    foreach ($this->entityTypeManager->getStorage('flowdrop_node_type')->loadMultiple() as $id => $nodeType) {
      $derivatives[(string) $id] = [
        'id' => (string) $id,
        'label' => new TranslatableMarkup('@label payload', ['@label' => (string) $nodeType->label()]),
        'node_type_label' => (string) $nodeType->label(),
      ] + $base_plugin_definition;
    }
    $this->derivatives = $derivatives;

    return $derivatives;
  }

}
