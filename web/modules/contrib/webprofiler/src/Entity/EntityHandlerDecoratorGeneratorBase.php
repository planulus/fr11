<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\PhpStorage\PhpStorageFactory;
use Drupal\webprofiler\DecoratorGeneratorInterface;
use PhpParser\BuilderFactory;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\FindingVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * Base class for the generators of entity handler decorators.
 *
 * A generated decorator extends the handler class of an entity type and uses
 * a trait that records the entities the handler manages.
 *
 * @phpstan-type ClassInfo array{id: string, namespace: string, class: string, decoratorClass: string}
 */
abstract class EntityHandlerDecoratorGeneratorBase implements DecoratorGeneratorInterface {

  /**
   * The decorator classes, keyed by entity type ID, once they are built.
   *
   * @var array<string, string>|null
   */
  private ?array $decorators = NULL;

  /**
   * EntityHandlerDecoratorGeneratorBase constructor.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The Entity type manager service.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Return the handler class of every entity type that has this handler.
   *
   * @return array<string, string>
   *   The handler classes, keyed by entity type ID.
   */
  abstract protected function getHandlerClasses(): array;

  /**
   * Return the short name of the class a decorated handler class extends.
   *
   * @return string
   *   The short name of the parent class, for example "ConfigEntityStorage".
   */
  abstract protected function getHandlerBaseClass(): string;

  /**
   * Return the trait a generated decorator uses.
   *
   * @return string
   *   The fully qualified name of the trait.
   */
  abstract protected function getDecoratorTrait(): string;

  /**
   * Return the cache ID of the information about the handler classes.
   *
   * @return string
   *   The cache ID.
   */
  abstract protected function getCacheId(): string;

  /**
   * Return the name of the file of a decorator in the PHP storage.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   *
   * @return string
   *   The name of the file.
   */
  abstract protected function getStorageName(string $entity_type_id): string;

  /**
   * {@inheritdoc}
   */
  public function generate(): void {
    foreach ($this->getClasses() as $class) {
      try {
        $this->writeDecorator($this->getStorageName($class['id']), $this->createDecorator($class));
      }
      catch (\Exception $e) {
        throw new \Exception('Unable to generate decorator for class ' . $class['class'] . '. ' . $e->getMessage());
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getDecorators(): array {
    if ($this->decorators === NULL) {
      $this->decorators = \array_map(static function ($class) {
        return $class['decoratorClass'];
      }, $this->getClasses());
    }

    return $this->decorators;
  }

  /**
   * Return the decorator class of an entity type, generating it when needed.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   *
   * @return string|null
   *   The decorator class, or NULL when the handler class of the entity type
   *   has no decorator.
   */
  public function getDecoratorClass(string $entity_type_id): ?string {
    $class = $this->getDecorators()[$entity_type_id] ?? NULL;
    if ($class === NULL || \class_exists($class, FALSE)) {
      return $class;
    }

    $storage = PhpStorageFactory::get('webprofiler');
    $name = $this->getStorageName($entity_type_id);
    $storage->load($name);

    if (!\class_exists($class, FALSE)) {
      try {
        $this->generate();
      }
      catch (\Exception) {
        return NULL;
      }

      $storage->load($name);
    }

    return \class_exists($class, FALSE) ? $class : NULL;
  }

  /**
   * Return information about every handler class that can be decorated.
   *
   * @return array<string, ClassInfo>
   *   Information about the handler classes, keyed by entity type ID.
   */
  private function getClasses(): array {
    // @phpstan-ignore-next-line
    $cache_backend = \Drupal::cache('default');

    $cid = $this->getCacheId();
    $cache = $cache_backend->get($cid);
    if ($cache !== FALSE) {
      return $cache->data;
    }

    $classes = [];

    foreach ($this->getHandlerClasses() as $entity_type_id => $handler_class) {
      try {
        $class = $this->getClass($this->getClassPath($handler_class));

        if ($class !== NULL && $this->canOverrideMethods($handler_class)) {
          \assert($class->namespacedName !== NULL && $class->name !== NULL);
          $namespace_name = $class->namespacedName->slice(0, -1);
          \assert($namespace_name !== NULL);
          $namespace = $namespace_name->toString();
          $classes[$entity_type_id] = [
            'id' => $entity_type_id,
            'namespace' => $namespace,
            'class' => $class->name->name,
            'decoratorClass' => $namespace . '\\' . $class->name->name . 'Decorator',
          ];
        }
      }
      catch (Error $error) {
        echo "Parse error: {$error->getMessage()}\n";

        return [];
      }
      catch (\ReflectionException $error) {
        echo "Reflection error: {$error->getMessage()}\n";

        return [];
      }
    }

    $cache_backend->set($cid, $classes, Cache::PERMANENT, [
      'webprofiler',
      'config:core.extension',
    ]);

    return $classes;
  }

  /**
   * Get the filename of the file in which the class has been defined.
   *
   * @param string $class
   *   A class name.
   *
   * @return string
   *   The filename of the file in which the class has been defined.
   *
   * @throws \ReflectionException
   */
  private function getClassPath(string $class): string {
    if (!\class_exists($class)) {
      throw new \ReflectionException(\sprintf('Class "%s" does not exist', $class));
    }

    $reflector = new \ReflectionClass($class);
    $file_name = $reflector->getFileName();
    \assert($file_name !== FALSE);

    return $file_name;
  }

  /**
   * Parses PHP code into a node tree.
   *
   * @param string $classPath
   *   The filename of the file in which a class has been defined.
   *
   * @return \PhpParser\Node\Stmt[]
   *   Array of statements.
   */
  private function getAst(string $classPath): array {
    $code = \file_get_contents($classPath);
    \assert($code !== FALSE);
    $parser = (new ParserFactory())->createForHostVersion();
    $ast = $parser->parse($code);
    \assert($ast !== NULL);

    return $ast;
  }

  /**
   * Return TRUE if a decorator can extend the class this Node represents.
   *
   * @param \PhpParser\Node $node
   *   The Node to check.
   *
   * @return bool
   *   TRUE if the Node is a class that extends the handler base class and is
   *   neither final nor abstract.
   */
  private function canDecorate(Node $node): bool {
    return $node instanceof Class_ &&
      !$node->isFinal() &&
      !$node->isAbstract() &&
      $node->extends !== NULL &&
      $node->extends->getParts()[0] === $this->getHandlerBaseClass();
  }

  /**
   * Return TRUE if the decorator trait can override the methods of a class.
   *
   * PHP stops with a fatal error when it loads a class with a method whose
   * signature the method it overrides does not allow, so a handler class that
   * the trait cannot override keeps its own class.
   *
   * @param string $class
   *   The handler class.
   *
   * @return bool
   *   TRUE if every method of the decorator trait can override the method of
   *   the same name in the class.
   */
  private function canOverrideMethods(string $class): bool {
    $trait = $this->getDecoratorTrait();
    if (!\class_exists($class) || !\trait_exists($trait)) {
      return FALSE;
    }

    $handler = new \ReflectionClass($class);
    foreach ((new \ReflectionClass($trait))->getMethods() as $method) {
      if ($handler->hasMethod($method->getName()) && !$this->canOverride($method, $handler->getMethod($method->getName()))) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Return TRUE if a method of the decorator trait can override a method.
   *
   * The check accepts only signatures that are compatible for sure: each type
   * of the overridden method is missing, the same in both methods, or mixed
   * where the trait method declares a type.
   *
   * @param \ReflectionMethod $method
   *   The method of the decorator trait.
   * @param \ReflectionMethod $overridden
   *   The method of the handler class with the same name.
   *
   * @return bool
   *   TRUE if PHP accepts the trait method as an override.
   */
  private function canOverride(\ReflectionMethod $method, \ReflectionMethod $overridden): bool {
    if ($overridden->isFinal() || $overridden->isPrivate() || $method->isStatic() !== $overridden->isStatic()) {
      return FALSE;
    }

    if (!$this->canReplaceType($method->getReturnType(), $overridden->getReturnType())) {
      return FALSE;
    }

    $parameters = $method->getParameters();
    $overridden_parameters = $overridden->getParameters();
    if (\count($parameters) < \count($overridden_parameters) ||
      $method->getNumberOfRequiredParameters() > $overridden->getNumberOfRequiredParameters()) {
      return FALSE;
    }

    foreach ($overridden_parameters as $position => $overridden_parameter) {
      $parameter = $parameters[$position];
      if ($parameter->isVariadic() || $overridden_parameter->isVariadic() ||
        $parameter->isPassedByReference() !== $overridden_parameter->isPassedByReference()) {
        return FALSE;
      }

      // A parameter of the trait method must accept every value the
      // overridden parameter accepts, so the roles of the types swap.
      if (!$this->canReplaceType($overridden_parameter->getType(), $parameter->getType())) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Return TRUE if a declared type can replace the type it overrides.
   *
   * @param \ReflectionType|null $type
   *   The type declared by the overriding method.
   * @param \ReflectionType|null $overridden
   *   The type declared by the overridden method.
   *
   * @return bool
   *   TRUE if the overridden type is missing, if both types are the same, or
   *   if the overridden type is mixed and the overriding method declares one.
   */
  private function canReplaceType(?\ReflectionType $type, ?\ReflectionType $overridden): bool {
    if ($overridden === NULL) {
      return TRUE;
    }

    if ($type === NULL) {
      return FALSE;
    }

    return (string) $overridden === 'mixed' || (string) $type === (string) $overridden;
  }

  /**
   * Create the decorator from class information.
   *
   * @param ClassInfo $class
   *   The class information.
   *
   * @return string
   *   The decorator class body.
   */
  private function createDecorator(array $class): string {
    $trait = $this->getDecoratorTrait();
    $trait_name = \substr($trait, (int) \strrpos($trait, '\\') + 1);

    $factory = new BuilderFactory();
    $file = $factory
      ->namespace($class['namespace'])
      ->addStmt($factory->use($trait))
      ->addStmt($factory->use(EntitiesCollectionDecoratorInterface::class));

    $generated_class = $factory
      ->class($class['class'] . 'Decorator')
      ->extend($class['class'])
      ->addStmt(new TraitUse([new Name($trait_name)]))
      ->implement('EntitiesCollectionDecoratorInterface')
      ->setDocComment('
/**
 * This file is auto-generated by the Webprofiler module.
 */',
      );

    $file->addStmt($generated_class);

    $stmts = [$file->getNode()];
    $prettyPrinter = new Standard();

    // Add a newline at the end of the file.
    return $prettyPrinter->prettyPrintFile($stmts) . "\n";
  }

  /**
   * Write a decorator class body to file.
   *
   * @param string $name
   *   The name of the file in the PHP storage.
   * @param string $body
   *   The class body.
   */
  private function writeDecorator(string $name, string $body): void {
    $storage = PhpStorageFactory::get('webprofiler');

    if (!$storage->exists($name)) {
      $storage->save($name, $body);
    }
  }

  /**
   * Return the first class in a file that a decorator can extend.
   *
   * @param string $classPath
   *   The filename of the file in which a class has been defined.
   *
   * @return \PhpParser\Node\Stmt\Class_|null
   *   The class, or NULL if the file has none.
   */
  private function getClass(string $classPath): ?Class_ {
    $ast = $this->getAst($classPath);

    $visitor = new FindingVisitor(function (Node $node) {
      return $this->canDecorate($node);
    });

    $traverser = new NodeTraverser();
    $traverser->addVisitor($visitor);
    $traverser->addVisitor(new NameResolver());
    $traverser->traverse($ast);

    $nodes = $visitor->getFoundNodes();
    if (\count($nodes) === 0) {
      return NULL;
    }

    $class = \reset($nodes);
    \assert($class instanceof Class_);

    return $class;
  }

}
