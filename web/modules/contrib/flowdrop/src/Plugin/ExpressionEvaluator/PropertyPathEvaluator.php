<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Plugin\ExpressionEvaluator;

use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\ExpressionEvaluator;
use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\PropertyAccess\Exception\InvalidPropertyPathException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyAccess\PropertyPath;

/**
 * PropertyPath expression evaluator using Symfony PropertyAccessor.
 *
 * Supports bracket notation ([user][address][city]) and dot notation
 * (user.address.city) for extracting values from nested data structures.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
#[ExpressionEvaluator(
  id: "property_path",
  label: new TranslatableMarkup("Property Path"),
  description: "Extract values using Symfony PropertyAccessor syntax (e.g., [user][address][city])",
)]
class PropertyPathEvaluator extends PluginBase implements ExpressionEvaluatorInterface {

  /**
   * The property accessor instance.
   */
  protected PropertyAccessorInterface $propertyAccessor;

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->propertyAccessor = PropertyAccess::createPropertyAccessor();
  }

  /**
   * {@inheritdoc}
   */
  public function evaluate(string $expression, mixed $context): mixed {
    if ($expression === "") {
      return $context;
    }

    if (!is_array($context) && !is_object($context)) {
      return NULL;
    }

    $normalizedPath = $this->normalizePropertyPath($expression);

    try {
      if ($this->propertyAccessor->isReadable($context, $normalizedPath)) {
        return $this->propertyAccessor->getValue($context, $normalizedPath);
      }
    }
    catch (AccessException | UnexpectedTypeException) {
      // Path not accessible.
    }

    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function validate(string $expression): bool {
    if ($expression === "") {
      return TRUE;
    }

    try {
      // Delegate to the same parser evaluate() feeds: any path that
      // PropertyAccess can parse after dot->bracket normalization is valid,
      // so validate() never rejects a path evaluate() can resolve.
      new PropertyPath($this->normalizePropertyPath($expression));
      return TRUE;
    }
    catch (InvalidPropertyPathException) {
      return FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getSyntaxHint(): string {
    return "[user][address][city] or user.address.city";
  }

  /**
   * Normalize a property path to Symfony PropertyAccess format.
   *
   * Converts dot notation (user.name) to bracket notation ([user][name]).
   *
   * @param string $path
   *   The property path.
   *
   * @return string
   *   The normalized path.
   */
  protected function normalizePropertyPath(string $path): string {
    if (str_starts_with($path, "[")) {
      return $path;
    }

    $parts = explode(".", $path);
    return implode("", array_map(
      static fn(string $part): string => "[{$part}]",
      $parts
    ));
  }

}
