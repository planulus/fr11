<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test;

use Drupal\Core\Config\Entity\ConfigEntityStorage;

/**
 * A storage class that no class can extend.
 */
final class FinalTestStorage extends ConfigEntityStorage {

}
