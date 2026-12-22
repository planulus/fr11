<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_property_test\Plugin\AiApiExplorer;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Declares an untyped $entityTypeManager and sets it in create().
 */
#[AiApiExplorer(
  id: 'property_test_untyped',
  title: new TranslatableMarkup('Untyped property test'),
  description: new TranslatableMarkup('Declares an untyped $entityTypeManager and sets it in create().'),
)]
final class UntypedPropertyExplorer extends AiApiExplorerPluginBase {

  use PropertyTestExplorerTrait;

  /**
   * The entity type manager, untyped as in older contrib code.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

}
