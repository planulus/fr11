<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\PrivateKey;
use Drupal\Core\Site\Settings;

/**
 * Default {@see PayloadSealerInterface}: an HMAC over the JSON encoding.
 *
 * Keyed like core's CSRF tokens — the site's private key plus its hash salt —
 * so the seal is unforgeable without access to the site's own secrets. The
 * key material is read when a seal is made or checked, never at construction,
 * so instantiating the service costs nothing and needs no bootstrapped
 * settings.
 *
 * @internal
 */
final class PayloadSealer implements PayloadSealerInterface {

  /**
   * Constructs a PayloadSealer.
   *
   * @param \Drupal\Core\PrivateKey|null $privateKey
   *   The site's private key. NULL falls back to the hash salt alone.
   */
  public function __construct(
    private readonly ?PrivateKey $privateKey = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function seal(array $payload): array {
    return ['payload' => $payload, 'seal' => $this->sign($payload)];
  }

  /**
   * {@inheritdoc}
   */
  public function unseal(mixed $sealed): ?array {
    if (!is_array($sealed) || !is_array($sealed['payload'] ?? NULL) || !is_string($sealed['seal'] ?? NULL)) {
      return NULL;
    }
    $payload = [];
    foreach ($sealed['payload'] as $key => $value) {
      $payload[(string) $key] = $value;
    }
    return hash_equals($this->sign($payload), $sealed['seal']) ? $payload : NULL;
  }

  /**
   * Signs a payload.
   *
   * @param array<string, mixed> $payload
   *   The payload.
   */
  private function sign(array $payload): string {
    $key = ($this->privateKey?->get() ?? '') . Settings::getHashSalt();
    return Crypt::hmacBase64(Json::encode($payload), $key);
  }

}
