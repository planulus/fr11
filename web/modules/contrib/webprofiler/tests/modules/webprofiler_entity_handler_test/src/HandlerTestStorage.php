<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test;

use Drupal\Core\Config\Entity\ConfigEntityStorage;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A storage that builds its instances through its own static factory.
 *
 * It lists EntityHandlerInterface first, as the Drupal Canvas asset storage
 * does.
 */
class HandlerTestStorage extends ConfigEntityStorage implements EntityHandlerInterface {

  /**
   * Whether createInstance() built this storage.
   */
  public bool $builtByFactory = FALSE;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->builtByFactory = TRUE;

    return $instance;
  }

}
