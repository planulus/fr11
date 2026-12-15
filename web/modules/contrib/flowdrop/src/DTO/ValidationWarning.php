<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO;

/**
 * Represents a single validation warning.
 *
 * Used within ValidationResult to provide information about
 * non-critical validation issues that don't block execution.
 *
 * @api
 */
final class ValidationWarning {

  /**
   * Constructs a ValidationWarning.
   *
   * @param string $parameter
   *   The parameter name associated with the warning.
   * @param string $message
   *   Human-readable warning message.
   * @param string|null $code
   *   An optional stable machine code (e.g. a deprecation the validator
   *   reports), NULL for the plain warnings that carry none.
   */
  public function __construct(
    private readonly string $parameter,
    private readonly string $message,
    private readonly ?string $code = NULL,
  ) {}

  /**
   * Get the parameter name.
   *
   * @return string
   *   The parameter associated with this warning.
   */
  public function getParameter(): string {
    return $this->parameter;
  }

  /**
   * Get the warning message.
   *
   * @return string
   *   Human-readable warning message.
   */
  public function getMessage(): string {
    return $this->message;
  }

  /**
   * Get the machine code, when the warning carries one.
   *
   * @return string|null
   *   The code, or NULL.
   */
  public function getCode(): ?string {
    return $this->code;
  }

  /**
   * Convert to array representation.
   *
   * The `code` key is present only on a warning that carries one, so the
   * shape of every other warning is unchanged.
   *
   * @return array{parameter: string, message: string, code?: string}
   *   Array representation of the warning.
   */
  public function toArray(): array {
    $array = [
      "parameter" => $this->parameter,
      "message" => $this->message,
    ];
    if ($this->code !== NULL) {
      $array["code"] = $this->code;
    }
    return $array;
  }

  /**
   * Create from array representation.
   *
   * @param array{parameter: string, message: string, code?: string|null} $data
   *   The array data.
   *
   * @return self
   *   A new ValidationWarning instance.
   */
  public static function fromArray(array $data): self {
    return new self(
      parameter: $data["parameter"],
      message: $data["message"],
      code: $data["code"] ?? NULL,
    );
  }

}
