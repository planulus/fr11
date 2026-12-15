<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service;

/**
 * Seals a payload so that only this site could have produced it.
 *
 * For data that crosses a storage boundary the writer controls but a later
 * reader cannot attribute — a record on a message entity, a queue item — a
 * seal lets the reader prove the record was written by trusted code and not
 * planted by whoever else can write that storage. It is integrity, not
 * secrecy: the payload stays readable.
 *
 * @internal
 */
interface PayloadSealerInterface {

  /**
   * Seals a payload.
   *
   * @param array<string, mixed> $payload
   *   The JSON-safe payload.
   *
   * @return array{payload: array<string, mixed>, seal: string}
   *   The payload with its seal.
   */
  public function seal(array $payload): array;

  /**
   * Verifies a sealed record and returns its payload.
   *
   * @param mixed $sealed
   *   Whatever was read back; anything but a record this sealer produced
   *   fails verification.
   *
   * @return array<string, mixed>|null
   *   The payload, or NULL when the seal is missing or does not match.
   */
  public function unseal(mixed $sealed): ?array;

}
