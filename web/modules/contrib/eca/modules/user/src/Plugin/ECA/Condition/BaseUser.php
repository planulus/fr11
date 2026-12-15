<?php

namespace Drupal\eca_user\Plugin\ECA\Condition;

use Drupal\Core\Cache\Cache;
use Drupal\eca\Plugin\ECA\Condition\ConditionBase;

/**
 * Base class for ECA condition plugins on current user.
 */
abstract class BaseUser extends ConditionBase {

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return Cache::mergeContexts(parent::getCacheContexts(), $this->getCurrentUserCacheContexts());
  }

  /**
   * Returns cache contexts for what the condition reads from the current user.
   *
   * @return string[]
   *   The cache contexts.
   */
  protected function getCurrentUserCacheContexts(): array {
    return [];
  }

}
