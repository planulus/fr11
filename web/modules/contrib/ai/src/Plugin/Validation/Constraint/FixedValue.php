<?php

declare(strict_types=1);

namespace Drupal\ai\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;
use Symfony\Component\Validator\Exception\InvalidOptionsException;
use Symfony\Component\Validator\Exception\MissingOptionsException;

/**
 * Custom constraint to set constants in tool calling.
 */
#[Constraint(
  id: 'FixedValue',
  label: new TranslatableMarkup('Fixed value', [], ['context' => 'Validation']),
)]
class FixedValue extends SymfonyConstraint {

  /**
   * The fixed value that must be used.
   *
   * @var mixed
   */
  public $value;

  /**
   * The message to show when validation fails.
   *
   * @var string
   */
  public $message = 'The value must be %value';

  /**
   * {@inheritdoc}
   */
  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    mixed $value = ConstraintValue::NotProvided,
    ?string $message = NULL,
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    // Preserve the legacy default-option shorthand as well as options arrays.
    if ($options !== NULL && (!is_array($options) || ($options !== [] && !is_string(array_key_first($options))))) {
      $options = ['value' => $options];
    }
    $options ??= [];
    $invalid_options = array_diff(array_keys($options), ['value', 'message', 'groups', 'payload']);
    if ($invalid_options) {
      throw new InvalidOptionsException('Unknown constraint options.', $invalid_options);
    }
    if ($value === ConstraintValue::NotProvided) {
      if (!array_key_exists('value', $options)) {
        throw new MissingOptionsException('The "value" option must be set.', ['value']);
      }
      $value = $options['value'];
    }
    parent::__construct(NULL, $groups ?? $options['groups'] ?? NULL, $payload ?? $options['payload'] ?? NULL);
    $this->value = $value;
    $this->message = $message ?? $options['message'] ?? $this->message;
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultOption(): string {
    return 'value';
  }

}
