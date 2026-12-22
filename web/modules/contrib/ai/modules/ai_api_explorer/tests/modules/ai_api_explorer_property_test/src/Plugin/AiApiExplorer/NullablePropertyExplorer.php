<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_property_test\Plugin\AiApiExplorer;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Declares a nullable $entityTypeManager and sets it in create().
 */
#[AiApiExplorer(
  id: 'property_test_nullable',
  title: new TranslatableMarkup('Nullable property test'),
  description: new TranslatableMarkup('Declares a nullable $entityTypeManager and sets it in create().'),
)]
final class NullablePropertyExplorer extends AiApiExplorerPluginBase {

  use PropertyTestExplorerTrait;

  /**
   * The entity type manager.
   */
  protected ?EntityTypeManagerInterface $entityTypeManager = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

}
