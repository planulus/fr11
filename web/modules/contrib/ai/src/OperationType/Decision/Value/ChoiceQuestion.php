<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * A question that selects one option from a defined set.
 *
 * The answer carries the chosen option key, a probability distribution over
 * all option keys, and a confidence value.
 */
final class ChoiceQuestion extends QuestionBase {

  /**
   * The options, keyed by option key.
   *
   * @var array
   */
  private array $criteria = [];

  /**
   * Constructs a choice question.
   *
   * @param string|array $instructions
   *   The complete question.
   * @param array $criteria
   *   The options keyed by option key. Each value is a string description, a
   *   structured array (for example "what", "not_for", "examples") or NULL
   *   when the key is self-explanatory.
   *
   * @throws \InvalidArgumentException
   *   When the instructions or options are invalid.
   */
  public function __construct(string|array $instructions, array $criteria) {
    parent::__construct($instructions);
    if ($criteria === []) {
      throw new \InvalidArgumentException('Choice criteria must contain at least one option.');
    }
    foreach ($criteria as $key => $description) {
      $key = (string) $key;
      if (trim($key) === '') {
        throw new \InvalidArgumentException('Choice option keys must not be empty.');
      }
      if ($description !== NULL && !is_string($description) && !is_array($description)) {
        throw new \InvalidArgumentException(sprintf('The description of choice option "%s" must be a string, an array or NULL.', $key));
      }
      $this->criteria[$key] = $description;
    }
  }

  /**
   * Creates a choice question from a plain list of option keys.
   *
   * @param string|array $instructions
   *   The complete question.
   * @param array $option_keys
   *   The option keys. They are sent without descriptions.
   *
   * @return self
   *   The question.
   */
  public static function fromOptions(string|array $instructions, array $option_keys): self {
    $criteria = [];
    foreach ($option_keys as $key) {
      $criteria[(string) $key] = NULL;
    }
    return new self($instructions, $criteria);
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return self::TYPE_CHOICE;
  }

  /**
   * {@inheritdoc}
   */
  public function getCriteria(): array {
    return $this->criteria;
  }

  /**
   * Gets the option keys as strings, in definition order.
   *
   * @return string[]
   *   The option keys.
   */
  public function getOptionKeys(): array {
    return array_map('strval', array_keys($this->criteria));
  }

  /**
   * {@inheritdoc}
   */
  public function jsonSerialize(): array {
    $array = $this->toArray();
    // Force a JSON object even when the keys look like a sequential list.
    $array['criteria'] = (object) $this->criteria;
    return $array;
  }

}
