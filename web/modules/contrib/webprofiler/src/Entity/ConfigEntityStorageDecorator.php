<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

use Drupal\Core\Config\Entity\ConfigEntityStorage;

/**
 * Base class for a decorator of a config entity storage class.
 *
 * @package Drupal\webprofiler\Entity
 * phpcs:disable Drupal.Classes.ClassFileName.NoMatch
 */
class ConfigEntityStorageDecorator extends ConfigEntityStorage implements EntitiesCollectionDecoratorInterface {

  use EntityStorageDecoratorTrait;

}
