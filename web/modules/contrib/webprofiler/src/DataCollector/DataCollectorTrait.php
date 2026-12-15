<?php

declare(strict_types=1);

namespace Drupal\webprofiler\DataCollector;

use Drupal\webprofiler\MethodData;

/**
 * Trait with common code for data collectors.
 */
trait DataCollectorTrait {

  /**
   * Return information about a method of a class.
   *
   * @param mixed $class
   *   A class name.
   * @param string $method
   *   A method's name.
   *
   * @return \Drupal\webprofiler\MethodData|null
   *   Array of information about a method of a class.
   */
  public function getMethodData($class, string $method): ?MethodData {
    $class = \is_object($class) ? \get_class($class) : $class;

    try {
      $reflectedMethod = new \ReflectionMethod($class, $method);
    }
    catch (\ReflectionException) {
      return NULL;
    }

    // Methods of internal classes have no file and no line.
    $file = $reflectedMethod->getFileName();
    $line = $reflectedMethod->getStartLine();
    if ($file === FALSE || $line === FALSE) {
      return NULL;
    }

    return new MethodData($class, $method, $file, $line);
  }

  /**
   * Retrieve the context of callable for debugging purposes.
   *
   * @param callable $callable
   *   The callable to retrieve the context for.
   *
   * @return string
   *   The context of the callable.
   */
  private function getCallableContext(callable $callable): string {
    switch (TRUE) {
      case \is_string($callable) && \str_contains($callable, '::'):
        $parts = \explode('::', $callable);
        return \sprintf('class: %s, static method: %s', $parts[0], $parts[1]);

      case \is_string($callable):
        return \sprintf('function: %s', $callable);

      case \is_array($callable) && \is_object($callable[0]):
        return \sprintf('class: %s, method: %s', \get_class($callable[0]), $callable[1]);

      case \is_array($callable):
        return \sprintf('class: %s, static method: %s', $callable[0], $callable[1]);

      case $callable instanceof \Closure:
        try {
          $reflectedFunction = new \ReflectionFunction($callable);
          $closureClass = $reflectedFunction->getClosureScopeClass();
          $closureThis = $reflectedFunction->getClosureThis();
        }
        catch (\ReflectionException $e) {
          return 'closure';
        }

        return \sprintf(
            'closure this: %s, closure scope: %s, static variables: %s',
            $closureThis !== NULL ? \get_class($closureThis) : $reflectedFunction->name,
            $closureClass?->getName() ?? $reflectedFunction->name,
            $this->formatVariablesArray($reflectedFunction->getStaticVariables()),
          );

      case \is_object($callable):
        return \sprintf('invokable: %s', \get_class($callable));

      default:
        return 'unknown';
    }
  }

  /**
   * Retrieve the context of a Twig callable for debugging purposes.
   *
   * Before the introduction of runtime loaders, those callable parameters
   * effectively did have to match the PHP callable type. When the runtime
   * loaders were introduced to allow lazy loading the backing
   * implementation of a function/filter/whatever, that's where the
   * pseudo-callable array syntax became a thing. So the result still has
   * to be callable once the runtime is resolved, but for the purposes of
   * declaring the filter, it doesn't have to immediately pass a
   * is_callable($callable) check.
   *
   * @param callable|array{class-string, string}|null $callable
   *   The callable to retrieve the context for.
   *
   * @return string
   *   The context of the callable.
   *
   * @see https://twig.symfony.com/doc/3.x/advanced.html#definition-vs-runtime
   */
  private function getTwigCallableContext(array|callable|null $callable): string {
    if (\is_callable($callable)) {
      return $this->getCallableContext($callable);
    }

    if ($callable === NULL) {
      // Matches default from `getCallableContext()`.
      return 'unknown';
    }

    // Mostly matches array case for static method call in
    // `getCallableContext()`.
    return \sprintf('class: %s, method: %s', $callable[0], $callable[1]);
  }

  /**
   * Format variables array in order to avoid huge objects dumping.
   *
   * @param array<mixed> $data
   *   The array to format.
   *
   * @return string
   *   The formatted array.
   */
  private function formatVariablesArray(array $data): string {
    foreach ($data as $key => $value) {
      if (\is_object($value)) {
        $data[$key] = \get_class($value);
      }
      elseif (\is_array($value)) {
        $data[$key] = $this->formatVariablesArray($value);
      }
    }

    return \implode(', ', $data);
  }

  /**
   * Convert a numeric value to a human-readable string.
   *
   * @param string $value
   *   The value to convert.
   *
   * @return int
   *   A human-readable string.
   */
  private function convertToBytes(string $value): int {
    if ('-1' === $value) {
      return -1;
    }

    $value = \strtolower($value);
    $max = \strtolower(\ltrim($value, '+'));
    if (\str_starts_with($max, '0x')) {
      $max = \intval($max, 16);
    }
    elseif (\str_starts_with($max, '0')) {
      $max = \intval($max, 8);
    }
    else {
      $max = \intval($max);
    }

    $max *= match (\substr($value, -1)) {
      't' => 1024 * 1024 * 1024 * 1024,
      'g' => 1024 * 1024 * 1024,
      'm' => 1024 * 1024,
      'k' => 1024,
      default => 0,
    };

    return $max;
  }

}
