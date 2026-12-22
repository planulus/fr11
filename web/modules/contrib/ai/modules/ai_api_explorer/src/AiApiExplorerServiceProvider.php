<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\MediaLibrary\ExplorerFileOpener;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the media library opener of the input picker when it can be.
 */
class AiApiExplorerServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    if (isset($container->getParameter('container.modules')['media_library'])) {
      $container->register(ExplorerFile::MEDIA_LIBRARY_OPENER, ExplorerFileOpener::class)
        ->addArgument(new Reference('entity_type.manager'))
        ->addTag('media_library.opener');
    }
  }

}
