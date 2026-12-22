<?php

namespace Drupal\entity\Menu;

use Drupal\Core\Menu\LocalActionDefault;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a local action class that redirects to the originating page.
 */
class DestinationLocalAction extends LocalActionDefault {

  /**
   * The redirect destination service.
   *
   * @var \Drupal\Core\Routing\RedirectDestinationInterface
   */
  protected $redirectDestination;

  /**
   * Constructs a destination local action.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $pluginId
   *   The plugin ID.
   * @param mixed $pluginDefinition
   *   The plugin definition.
   * @param \Drupal\Core\Routing\RouteProviderInterface $routeProvider
   *   The route provider to load routes by name.
   * @param \Drupal\Core\Routing\RedirectDestinationInterface $redirectDestination
   *   The redirect destination service.
   */
  public function __construct(array $configuration, $pluginId, $pluginDefinition, RouteProviderInterface $routeProvider, RedirectDestinationInterface $redirectDestination) {
    parent::__construct($configuration, $pluginId, $pluginDefinition, $routeProvider);

    $this->redirectDestination = $redirectDestination;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $pluginId, $pluginDefinition) {
    return new static(
      $configuration,
      $pluginId,
      $pluginDefinition,
      $container->get('router.route_provider'),
      $container->get('redirect.destination')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getOptions(RouteMatchInterface $routeMatch) {
    $options = parent::getOptions($routeMatch);
    // Allow the plugin definition to contain other query parameters but ensure
    // that destination is always set.
    $options += ['query' => []];
    $options['query'] = $this->redirectDestination->getAsArray() + $options['query'];
    return $options;
  }

}
