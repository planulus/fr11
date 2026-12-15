<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorage;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManager;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Core\Entity\EntityViewBuilderInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Wrap the entity type manager service to collect loaded and rendered entities.
 */
class EntityTypeManagerWrapper extends EntityTypeManager implements EntityTypeManagerInterface {

  /**
   * Loaded entities.
   *
   * @var array<string, array<string, \Drupal\Core\Entity\EntityStorageInterface>>
   */
  private array $loaded;

  /**
   * Rendered entities.
   *
   * @var array<string, \Drupal\Core\Entity\EntityViewBuilderInterface>
   */
  private array $rendered;

  /**
   * The original entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  private EntityTypeManagerInterface $entityManager;

  /**
   * EntityTypeManagerWrapper constructor.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_manager
   *   The original entity manager service.
   * @param \Traversable<string, string|string[]> $namespaces
   *   An object that implements \Traversable which contains the root paths
   *   keyed by the corresponding namespace to look for plugin implementations.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend to use.
   * @param \Drupal\Core\StringTranslation\TranslationInterface $string_translation
   *   The string translation.
   * @param \Drupal\Core\DependencyInjection\ClassResolverInterface $class_resolver
   *   The class resolver.
   * @param \Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface $entity_last_installed_schema_repository
   *   The entity last installed schema repository.
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_manager,
    \Traversable $namespaces,
    ModuleHandlerInterface $module_handler,
    CacheBackendInterface $cache,
    TranslationInterface $string_translation,
    ClassResolverInterface $class_resolver,
    EntityLastInstalledSchemaRepositoryInterface $entity_last_installed_schema_repository,
    ContainerInterface $container,
  ) {
    $this->entityManager = $entity_manager;

    $this->setCacheBackend($cache, 'entity_type', ['entity_types']);
    $this->alterInfo('entity_type');

    parent::__construct(
      $namespaces,
      $module_handler,
      $cache,
      $string_translation,
      $class_resolver,
      $entity_last_installed_schema_repository,
      $container,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getStorage($entity_type_id): EntityStorageInterface {
    /** @var \Drupal\Core\Entity\EntityStorageInterface $handler */
    $handler = $this->entityManager->getHandler($entity_type_id, 'storage');
    $entity_kind = ($handler instanceof ConfigEntityStorageInterface) ? 'config' : 'content';

    if (!isset($this->loaded[$entity_kind][$entity_type_id])) {
      $handler = $this->getStorageDecorator($entity_type_id, $handler);
      $this->loaded[$entity_kind][$entity_type_id] = $handler;
    }
    else {
      $handler = $this->loaded[$entity_kind][$entity_type_id];
    }

    return $handler;
  }

  /**
   * {@inheritdoc}
   */
  public function getViewBuilder($entity_type_id): EntityViewBuilderInterface {
    $handler = $this->entityManager->getHandler($entity_type_id, 'view_builder');
    \assert($handler instanceof EntityViewBuilderInterface);

    if (!isset($this->rendered[$entity_type_id])) {
      $handler = $this->getViewBuilderDecorator($entity_type_id, $handler);
      $this->rendered[$entity_type_id] = $handler;
    }
    else {
      $handler = $this->rendered[$entity_type_id];
    }

    return $handler;
  }

  /**
   * {@inheritdoc}
   */
  public function getHandler($entity_type_id, $handler_type): object {
    return $this->entityManager->getHandler($entity_type_id, $handler_type);
  }

  /**
   * {@inheritdoc}
   */
  public function createHandlerInstance(
    $class,
    ?EntityTypeInterface $definition = NULL,
  ): object {
    return $this->entityManager->createHandlerInstance($class, $definition);
  }

  /**
   * {@inheritdoc}
   *
   * @return void
   */
  public function clearCachedDefinitions() {
    parent::clearCachedDefinitions();
    $this->entityManager->clearCachedDefinitions();
  }

  /**
   * {@inheritdoc}
   *
   * @return void
   */
  public function useCaches($use_caches = FALSE) {
    parent::useCaches($use_caches);
    $this->entityManager->useCaches($use_caches);
  }

  /**
   * Return loaded entities.
   *
   * @param string $entity_kind
   *   The kind of the entity: config or content.
   * @param string $entity_type
   *   The entity's type.
   *
   * @return \Drupal\webprofiler\Entity\EntitiesCollectionDecoratorInterface|null
   *   Loaded entities.
   */
  public function getLoaded(string $entity_kind, string $entity_type): EntitiesCollectionDecoratorInterface|null {
    $handler = $this->loaded[$entity_kind][$entity_type] ?? NULL;

    return $handler instanceof EntitiesCollectionDecoratorInterface ? $handler : NULL;
  }

  /**
   * Return rendered entities.
   *
   * @param string $entity_type
   *   The entity's type.
   *
   * @return \Drupal\webprofiler\Entity\EntitiesCollectionDecoratorInterface|null
   *   Rendered entities.
   */
  public function getRendered(string $entity_type): EntitiesCollectionDecoratorInterface|null {
    $handler = $this->rendered[$entity_type] ?? NULL;

    return $handler instanceof EntitiesCollectionDecoratorInterface ? $handler : NULL;
  }

  /**
   * Prevents the service container from being serialized.
   *
   * @return string[]
   *   The properties to serialize.
   */
  public function __sleep(): array {
    return ['loaded', 'rendered'];
  }

  /**
   * Restores the inner entity type manager after deserialization.
   *
   * The entity_type.manager service resolves to the live instance of this
   * decorator, whose own inner service is set by the constructor, so
   * delegating calls always end up on the undecorated entity type manager.
   */
  public function __wakeup(): void {
    // @phpstan-ignore-next-line
    $this->entityManager = \Drupal::entityTypeManager();
  }

  /**
   * Restores the service container after serialization.
   */
  public function setContainer(?ContainerInterface $container = NULL): void {
    \assert($container !== NULL);
    $this->container = $container;
  }

  /**
   * Return a decorator for the storage handler.
   *
   * @param string $entity_type_id
   *   The entity's type.
   * @param \Drupal\Core\Entity\EntityStorageInterface $handler
   *   The original storage handler.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   A decorator for the storage handler, or the original handler when its
   *   class cannot be decorated.
   */
  private function getStorageDecorator(string $entity_type_id, EntityStorageInterface $handler): EntityStorageInterface {
    if (!$handler instanceof ConfigEntityStorageInterface) {
      return $handler;
    }

    // Loaded this way to avoid circular references.
    // @phpstan-ignore-next-line
    $generator = \Drupal::service('webprofiler.config_entity_storage_decorator_generator');
    \assert($generator instanceof EntityHandlerDecoratorGeneratorBase);

    $decorator = $this->createDecorator($entity_type_id, $handler, $generator, ConfigEntityStorage::class, ConfigEntityStorageDecorator::class);
    \assert($decorator instanceof EntityStorageInterface);

    return $decorator;
  }

  /**
   * Return a decorator for the view builder handler.
   *
   * @param string $entity_type_id
   *   The entity's type.
   * @param \Drupal\Core\Entity\EntityViewBuilderInterface $handler
   *   The original view builder handler.
   *
   * @return \Drupal\Core\Entity\EntityViewBuilderInterface
   *   A decorator for the view builder handler, or the original handler when
   *   its class cannot be decorated.
   */
  private function getViewBuilderDecorator(string $entity_type_id, EntityViewBuilderInterface $handler): EntityViewBuilderInterface {
    // Loaded this way to avoid circular references.
    // @phpstan-ignore-next-line
    $generator = \Drupal::service('webprofiler.entity_view_builder_decorator_generator');
    \assert($generator instanceof EntityHandlerDecoratorGeneratorBase);

    $decorator = $this->createDecorator($entity_type_id, $handler, $generator, EntityViewBuilder::class, EntityViewBuilderDecorator::class);
    \assert($decorator instanceof EntityViewBuilderInterface);

    return $decorator;
  }

  /**
   * Create a decorator that extends the class of an entity handler.
   *
   * @param string $entity_type_id
   *   The entity's type.
   * @param object $handler
   *   The original handler.
   * @param \Drupal\webprofiler\Entity\EntityHandlerDecoratorGeneratorBase $generator
   *   The generator of the decorators for this kind of handler.
   * @param string $base_class
   *   The core class of this kind of handler.
   * @param string $base_decorator
   *   The decorator of the core class.
   *
   * @return object
   *   A new handler of the decorator class, or the original handler when its
   *   class has no decorator.
   */
  private function createDecorator(string $entity_type_id, object $handler, EntityHandlerDecoratorGeneratorBase $generator, string $base_class, string $base_decorator): object {
    $decorator = $generator->getDecoratorClass($entity_type_id);

    // The decorator of the core class extends exactly that class, so it only
    // replaces handlers of that class.
    if ($decorator === NULL && \get_class($handler) === $base_class) {
      $decorator = $base_decorator;
    }

    if ($decorator === NULL) {
      return $handler;
    }

    return $this->createHandlerInstance($decorator, $this->getDefinition($entity_type_id));
  }

}
