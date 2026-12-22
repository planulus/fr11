<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * A typed question sent to a Decision model.
 *
 * Questions are pure value objects with no Drupal dependencies so they can be
 * built, validated and serialized anywhere. The question id is not part of
 * the object: it is the key under which the question is sent and answered.
 */
interface QuestionInterface extends \JsonSerializable {

  /**
   * A true/false judgment answered with the probability of true.
   *
   * SystemOne calls this type "noul".
   */
  public const TYPE_NOUL = 'noul';

  /**
   * A selection among a defined set of options.
   */
  public const TYPE_CHOICE = 'choice';

  /**
   * A position on an ordered scale of described levels.
   */
  public const TYPE_SCORE = 'score';

  /**
   * The location of one target in an image file, answered with its edges.
   *
   * Box questions take no criteria and need at least one image file.
   */
  public const TYPE_BOX = 'box';

  /**
   * Gets the question type.
   *
   * @return string
   *   One of the TYPE_* constants.
   */
  public function getType(): string;

  /**
   * Gets the instructions: the complete question the model should answer.
   *
   * @return string|array
   *   A string, or a structured array (for example with "question", "focus"
   *   and "examples" keys).
   */
  public function getInstructions(): string|array;

  /**
   * Gets the criteria that define the possible answers.
   *
   * @return array|null
   *   The criteria, or NULL when the question type has none.
   */
  public function getCriteria(): ?array;

  /**
   * Returns the question as a plain PHP array.
   *
   * @return array
   *   An array with "type", "instructions" and optionally "criteria".
   */
  public function toArray(): array;

  /**
   * Returns the wire representation for json_encode().
   *
   * Implementations force associative criteria to encode as JSON objects,
   * because PHP arrays with sequential integer keys would otherwise encode
   * as JSON lists.
   *
   * @return array
   *   The JSON-ready structure.
   */
  public function jsonSerialize(): array;

}
