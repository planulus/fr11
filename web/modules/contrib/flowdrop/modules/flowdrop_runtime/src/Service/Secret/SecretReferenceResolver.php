<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Secret;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop_runtime\Exception\SecretResolutionException;
use Drupal\key\KeyRepositoryInterface;

/**
 * Resolves `${{ secrets.NAME }}` references against the Key module.
 *
 * Storage is deliberately not owned here. The Key module already solves
 * secrets-at-rest across config, file, and environment providers, so this only
 * maps a reference to a key and reads its value. Key is a soft dependency: with
 * the module absent the repository is NULL, a reference is left as written, and
 * the node still runs — a site that never opted in behaves exactly as before.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SecretReferenceResolver implements SecretReferenceResolverInterface {

  /**
   * Matches a single reference, e.g. `${{ secrets.STRIPE_KEY }}`.
   *
   * The `${{` prefix is what separates this from PromptTemplate's `{{ var }}`
   * interpolation, so the `$` is not optional. The `secrets.` namespace is
   * required too, leaving room for a scoped `environments.prod.NAME` form later
   * without invalidating references authors have already written.
   */
  private const PATTERN = '/\$\{\{\s*secrets\.([A-Za-z0-9_-]+)\s*\}\}/';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ResolvedSecretRegistry $registry,
    private readonly ?KeyRepositoryInterface $keyRepository = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function substitute(mixed $value): mixed {
    if (is_array($value)) {
      return array_map(fn(mixed $item): mixed => $this->substitute($item), $value);
    }

    // Cheap reject before the regex: most config values contain no reference.
    if (!is_string($value) || !str_contains($value, '${{')) {
      return $value;
    }

    // Without the Key module there is nothing to resolve against. Leaving the
    // reference intact is the only non-destructive option: failing would break
    // every site that never opted in, and substituting empty would silently
    // send a half-formed credential to a third party.
    if ($this->keyRepository === NULL) {
      return $value;
    }

    $result = preg_replace_callback(
      self::PATTERN,
      function (array $matches): string {
        $secret = $this->readSecret((string) $matches[1]);
        $this->registry->record($secret);
        return $secret;
      },
      $value,
    );

    return $result ?? $value;
  }

  /**
   * {@inheritdoc}
   */
  public function containsReference(mixed $value): bool {
    if (is_array($value)) {
      foreach ($value as $item) {
        if ($this->containsReference($item)) {
          return TRUE;
        }
      }
      return FALSE;
    }

    return is_string($value) && preg_match(self::PATTERN, $value) === 1;
  }

  /**
   * Reads one secret by name, enforcing the allowlist.
   *
   * @param string $name
   *   The key id named by the reference.
   *
   * @return string
   *   The plaintext secret value.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\SecretResolutionException
   *   When the key is not allowlisted, does not exist, or holds no value. All
   *   three fail identically on purpose — see the exception's docblock.
   */
  private function readSecret(string $name): string {
    if (!in_array($name, $this->allowedKeys(), TRUE)) {
      throw new SecretResolutionException($name);
    }

    $key = $this->keyRepository?->getKey($name);
    if ($key === NULL) {
      throw new SecretResolutionException($name);
    }

    $secret = $key->getKeyValue();
    if (!is_string($secret) || $secret === '') {
      throw new SecretResolutionException($name);
    }

    return $secret;
  }

  /**
   * The key ids an administrator has allowed FlowDrop to resolve.
   *
   * Defaults to none. Reference indirection lets an author who cannot *read* a
   * key still *use* it, so without an explicit allowlist "can edit a workflow"
   * would quietly mean "can spend any credential the site holds".
   *
   * @return list<string>
   *   The allowed key ids.
   */
  private function allowedKeys(): array {
    $configured = $this->configFactory
      ->get('flowdrop_runtime.settings')
      ->get('secrets.allowed_keys');

    if (!is_array($configured)) {
      return [];
    }

    return array_values(array_filter($configured, 'is_string'));
  }

}
