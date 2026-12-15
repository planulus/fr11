<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Compiler;

use Drupal\webprofiler\StringTranslation\LocaleTranslationManagerWrapper;
use Drupal\webprofiler\StringTranslation\TranslationManagerWrapper;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Replaces the string_translation service with a traceable one.
 *
 * The pass runs after every service provider has altered the container, so it
 * sees the class Locale sets on Drupal 11.5 and later whatever the module
 * order, and keeps the plural forms of Locale.
 */
class TranslationManagerPass implements CompilerPassInterface {

  /**
   * {@inheritdoc}
   */
  public function process(ContainerBuilder $container): void {
    if (!$container->hasDefinition('string_translation')) {
      return;
    }

    $definition = $container->getDefinition('string_translation');
    $definition->setClass(
      $definition->getClass() === 'Drupal\locale\TranslationManager'
        ? LocaleTranslationManagerWrapper::class
        : TranslationManagerWrapper::class,
    );
  }

}
