<?php

declare(strict_types=1);

namespace Drupal\ai\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;
use Symfony\Component\Validator\Exception\InvalidOptionsException;

/**
 * Validates against a JSON Schema.
 */
#[Constraint(
  id: 'AiValidator',
  label: new TranslatableMarkup('AI Validator', [], ['context' => 'Validation']),
  type: [
    'string',
  ]
)]
class AiJsonSchemaConstraint extends SymfonyConstraint {

  /**
   * The validation message.
   *
   * @var string
   */
  public string $message = 'The content does not match the required schema: @error';

  /**
   * The schema to validate against.
   *
   * @var string|array|object
   */
  public string|array|object $schema;

  /**
   * {@inheritdoc}
   */
  #[HasNamedArguments]
  public function __construct(
    ?array $options = NULL,
    ?string $message = NULL,
    string|array|object|null $schema = NULL,
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    $options ??= [];
    $invalid_options = array_diff(array_keys($options), ['schema', 'message', 'groups', 'payload']);
    if ($invalid_options) {
      throw new InvalidOptionsException('Unknown constraint options.', $invalid_options);
    }
    parent::__construct(NULL, $groups ?? $options['groups'] ?? NULL, $payload ?? $options['payload'] ?? NULL);
    $this->message = $message ?? $options['message'] ?? $this->message;
    if ($schema !== NULL || array_key_exists('schema', $options)) {
      $this->schema = $schema ?? $options['schema'];
    }
  }

}
