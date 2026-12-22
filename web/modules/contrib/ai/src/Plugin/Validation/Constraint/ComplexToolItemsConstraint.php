<?php

namespace Drupal\ai\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;
use Symfony\Component\Validator\Exception\InvalidOptionsException;
use Symfony\Component\Validator\Exception\MissingOptionsException;

/**
 * Custom constraint to add lists of items in tool calling.
 */
#[Constraint(
  id: 'ComplexToolItems',
  label: new TranslatableMarkup('Tool Items', [], ['context' => 'Validation']),
  // We might need to add some types there.
  type: [
    'list',
    'map',
  ],
)]
class ComplexToolItemsConstraint extends SymfonyConstraint {

  /**
   * The object value that must be used.
   *
   * @var mixed
   */
  public $value;

  /**
   * The error message.
   *
   * @var string
   */
  public $message = "The value '%value' has to be an class or array of classes that implements the FunctionCallInterface or the output value.";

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
