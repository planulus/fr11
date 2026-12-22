<?php

declare(strict_types=1);

namespace Drupal\ai\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;
use Symfony\Component\Validator\Exception\InvalidOptionsException;

/**
 * Validates a JSON Schema structure.
 */
#[Constraint(
  id: 'ValidJsonSchemaStructure',
  label: new TranslatableMarkup('Valid JSON Schema Structure', [], ['context' => 'Validation']),
  type: [
    'array',
    'string',
  ]
)]
class ValidJsonSchemaStructure extends SymfonyConstraint {

  /**
   * The validation message.
   *
   * @var string
   */
  public string $message = 'Invalid JSON Schema: @errors';

  /**
   * Whether to check AI provider-specific constraints.
   *
   * When TRUE, validates constraints like:
   * - All fields must be required
   * - Root must be an object (not anyOf)
   * - No unsupported features.
   *
   * @var bool
   */
  public bool $checkAiConstraints = TRUE;

  /**
   * {@inheritdoc}
   */
  #[HasNamedArguments]
  public function __construct(
    ?array $options = NULL,
    ?string $message = NULL,
    ?bool $checkAiConstraints = NULL,
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    $options ??= [];
    $invalid_options = array_diff(array_keys($options), ['message', 'checkAiConstraints', 'groups', 'payload']);
    if ($invalid_options) {
      throw new InvalidOptionsException('Unknown constraint options.', $invalid_options);
    }
    parent::__construct(NULL, $groups ?? $options['groups'] ?? NULL, $payload ?? $options['payload'] ?? NULL);
    $this->message = $message ?? $options['message'] ?? $this->message;
    $this->checkAiConstraints = $checkAiConstraints ?? $options['checkAiConstraints'] ?? $this->checkAiConstraints;
  }

}
