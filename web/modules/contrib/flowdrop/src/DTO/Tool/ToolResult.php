<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\Tool;

/**
 * Immutable {@see ToolResultInterface} value object.
 *
 * Construct via the {@see self::success()} and {@see self::error()} factories
 * rather than the constructor directly.
 *
 * @api
 */
final class ToolResult implements ToolResultInterface, ToolResultWithArtifactsInterface {

  /**
   * Constructs a ToolResult.
   *
   * @param bool $success
   *   Whether the tool ran successfully.
   * @param array<string, mixed> $data
   *   The tool's output data.
   * @param string|null $error
   *   The error message, when not successful.
   * @param list<array{type: string, payload: array<string, mixed>}> $artifacts
   *   The attached artifacts, in attachment order.
   */
  private function __construct(
    private readonly bool $success,
    private readonly array $data,
    private readonly ?string $error,
    private readonly array $artifacts = [],
  ) {}

  /**
   * Creates a successful result.
   *
   * @param array<string, mixed> $data
   *   The tool's output data.
   *
   * @return self
   *   The result.
   */
  public static function success(array $data): self {
    return new self(TRUE, $data, NULL);
  }

  /**
   * Creates a failed result.
   *
   * @param string $message
   *   The error message.
   *
   * @return self
   *   The result.
   */
  public static function error(string $message): self {
    return new self(FALSE, [], $message);
  }

  /**
   * Returns a clone with one more artifact attached.
   *
   * Immutable-style: the receiver is unchanged, a new instance is returned.
   * Attaching to a failed result is a no-op contract-wise (there is no
   * failure-path caller for this today), but is not itself rejected — the
   * caller is expected to only attach on a successful result.
   *
   * @param string $type
   *   The artifact type (a non-empty, consumer-defined discriminator).
   * @param array<string, mixed> $payload
   *   The artifact payload.
   *
   * @return static
   *   A clone carrying the additional artifact.
   *
   * @throws \InvalidArgumentException
   *   When $type is empty. The type is the consumer's only discriminator —
   *   an untyped artifact is undeliverable, and every read path drops it,
   *   so it is rejected at the point it can still be attributed to a
   *   caller rather than silently vanishing later.
   */
  public function withArtifact(string $type, array $payload): static {
    if ($type === '') {
      throw new \InvalidArgumentException('A tool artifact requires a non-empty type.');
    }
    // Readonly properties cannot be reassigned on a clone, so the "clone"
    // is built via the private constructor instead — still returns a new
    // instance, the receiver is unchanged.
    return new self(
      $this->success,
      $this->data,
      $this->error,
      [...$this->artifacts, ['type' => $type, 'payload' => $payload]],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getArtifacts(): array {
    return $this->artifacts;
  }

  /**
   * {@inheritdoc}
   */
  public function isSuccess(): bool {
    return $this->success;
  }

  /**
   * {@inheritdoc}
   */
  public function getData(): array {
    return $this->data;
  }

  /**
   * {@inheritdoc}
   */
  public function getError(): ?string {
    return $this->error;
  }

  /**
   * {@inheritdoc}
   */
  public function toArray(): array {
    $result = [
      "success" => $this->success,
      "data" => $this->data,
      "error" => $this->error,
    ];
    // The `artifacts` key is added only when non-empty, so the pinned
    // 3-key shape stays true for every artifact-free result — the common
    // case, and every result today besides a tool that opts in.
    if ($this->artifacts !== []) {
      $result["artifacts"] = $this->artifacts;
    }
    return $result;
  }

}
