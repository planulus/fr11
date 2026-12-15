<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

use Drupal\Core\Entity\EntityViewBuilder;

/**
 * Base class for a decorator of an entity view builder class.
 *
 * @package Drupal\webprofiler\Entity
 */
class EntityViewBuilderDecorator extends EntityViewBuilder implements EntitiesCollectionDecoratorInterface {

  use EntityViewBuilderDecoratorTrait;

}
