<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Base class for dashboard cards.
 *
 * Reads everything it can from the plugin definition, so a subclass only has to
 * override the parts it actually computes. Cacheability defaults are
 * deliberately conservative rather than empty: a subclass that forgets to
 * declare a dependency gets a card that is merely cached too little.
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardCardInterface
 */
abstract class DashboardCardBase extends PluginBase implements DashboardCardInterface {

  use StringTranslationTrait;

  /**
   * {@inheritdoc}
   */
  public function label(): string|TranslatableMarkup {
    return $this->text('title');
  }

  /**
   * {@inheritdoc}
   */
  public function description(): string|TranslatableMarkup {
    return $this->text('description');
  }

  /**
   * {@inheritdoc}
   */
  public function url(): ?Url {
    $routeName = $this->definition()['route_name'] ?? NULL;
    if (!is_string($routeName) || $routeName === '') {
      return NULL;
    }

    $parameters = $this->definition()['route_parameters'] ?? [];

    return Url::fromRoute($routeName, is_array($parameters) ? $parameters : []);
  }

  /**
   * {@inheritdoc}
   */
  public function icon(): ?string {
    $icon = $this->definition()['icon'] ?? NULL;

    return is_string($icon) && $icon !== '' ? $icon : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function count(): ?int {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function variant(): string {
    $variant = $this->definition()['variant'] ?? 'default';

    return is_string($variant) && $variant !== '' ? $variant : 'default';
  }

  /**
   * {@inheritdoc}
   */
  public function access(AccountInterface $account): AccessResultInterface {
    $url = $this->url();
    if ($url === NULL) {
      return AccessResult::forbidden('Card has no destination.');
    }

    // Route access is the card's access. A card the user could not follow has
    // no business being rendered, and expressing that here means each card
    // inherits whatever requirements its own route already declares.
    return $url->access($account, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function weight(): int {
    $weight = $this->definition()['weight'] ?? 0;

    return is_numeric($weight) ? (int) $weight : 0;
  }

  /**
   * {@inheritdoc}
   */
  public function weightInSection(string $sectionId): int {
    $weight = $this->sectionWeights()[$sectionId] ?? NULL;

    return $weight ?? $this->weight();
  }

  /**
   * {@inheritdoc}
   */
  public function sections(): array {
    return array_keys($this->sectionWeights());
  }

  /**
   * Returns this card's sections mapped to their weights.
   *
   * Accepts both declaration shapes. A list assigns every section the card's
   * own weight; a mapping overrides it per section.
   *
   * @code
   * sections: [flowdrop.stats, flowdrop.manage]
   * sections: {flowdrop.stats: 80, flowdrop.configure: 10}
   * @endcode
   *
   * @return array<string, int|null>
   *   Weights keyed by section ID; NULL means "use the card's own weight".
   */
  protected function sectionWeights(): array {
    $sections = $this->definition()['sections'] ?? [];
    if (!is_array($sections)) {
      return [];
    }

    $weights = [];
    foreach ($sections as $key => $value) {
      // List shape: the value is the section ID.
      if (is_int($key)) {
        if (is_string($value) && $value !== '') {
          $weights[$value] = NULL;
        }
        continue;
      }
      // Mapping shape: the key is the section ID, the value is the weight.
      if (is_string($key) && $key !== '') {
        $weights[$key] = is_numeric($value) ? (int) $value : NULL;
      }
    }

    return $weights;
  }

  /**
   * Returns the plugin definition as an array.
   *
   * PluginBase types the definition as mixed. Narrowing it once here keeps
   * every accessor above free of repeated guards.
   *
   * @return array<string, mixed>
   *   The definition.
   */
  protected function definition(): array {
    if (!is_array($this->pluginDefinition)) {
      return [];
    }

    /** @var array<string, mixed> $definition */
    $definition = $this->pluginDefinition;

    return $definition;
  }

  /**
   * Reads a renderable text member of the definition.
   *
   * @param string $key
   *   The definition key.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup
   *   The text, or an empty string when absent or not text.
   */
  private function text(string $key): string|TranslatableMarkup {
    $value = $this->definition()[$key] ?? '';
    if ($value instanceof TranslatableMarkup) {
      return $value;
    }

    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    // Every card's visibility runs through route access, which is permission
    // dependent. Declaring it on the base means no subclass can forget it.
    return ['user.permissions'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return Cache::PERMANENT;
  }

}
