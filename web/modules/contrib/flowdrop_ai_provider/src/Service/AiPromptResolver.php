<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Service;

use Drupal\ai\Entity\AiPromptInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Resolves AI prompt references to their text content.
 *
 * Handles two value patterns:
 * - Plain text: returned as-is.
 * - Entity reference: "ai_prompt:<entity_id>" loads the AiPrompt config entity.
 */
class AiPromptResolver {

  /**
   * Prefix that identifies an AiPrompt entity reference.
   */
  protected const REFERENCE_PREFIX = 'ai_prompt:';

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Resolves a prompt value to its text content.
   *
   * @param string $value
   *   Either plain text or an "ai_prompt:<entity_id>" reference.
   * @param array<string, string> $variables
   *   Variables to substitute into the prompt text (e.g. {message}).
   *
   * @return string
   *   The resolved prompt text with variables replaced.
   *
   * @throws \RuntimeException
   *   When the referenced AiPrompt entity does not exist.
   */
  public function resolve(string $value, array $variables = []): string {
    if (!$this->isReference($value)) {
      return $this->replaceVariables($value, $variables);
    }

    $entity_id = substr($value, strlen(static::REFERENCE_PREFIX));
    $prompt = $this->entityTypeManager
      ->getStorage('ai_prompt')
      ->load($entity_id);

    if (!$prompt instanceof AiPromptInterface) {
      throw new \RuntimeException("AI prompt entity '{$entity_id}' not found.");
    }

    return $this->replaceVariables($prompt->getPrompt(), $variables);
  }

  /**
   * Checks whether a value is an AiPrompt entity reference.
   *
   * @param string $value
   *   The value to check.
   *
   * @return bool
   *   TRUE if the value starts with the "ai_prompt:" prefix.
   */
  public function isReference(string $value): bool {
    return str_starts_with($value, static::REFERENCE_PREFIX);
  }

  /**
   * Replaces {variable} placeholders in the prompt text.
   *
   * @param string $text
   *   The prompt text with optional {variable} placeholders.
   * @param array<string, string> $variables
   *   Variable name-value pairs to substitute.
   *
   * @return string
   *   The text with variables replaced.
   */
  protected function replaceVariables(string $text, array $variables): string {
    if (empty($variables)) {
      return $text;
    }

    $replacements = [];
    foreach ($variables as $name => $value) {
      $replacements['{' . $name . '}'] = $value;
    }

    return str_replace(array_keys($replacements), array_values($replacements), $text);
  }

}
