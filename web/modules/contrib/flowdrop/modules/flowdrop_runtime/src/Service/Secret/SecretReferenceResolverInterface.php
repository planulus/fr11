<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Secret;

/**
 * Substitutes secret references in author-controlled node configuration.
 *
 * A reference is written `${{ secrets.NAME }}` and may appear anywhere inside a
 * config string, including inside a free-form JSON object such as an
 * HttpRequest's headers. What is stored is always the reference; the plaintext
 * value exists only in memory, for the duration of one node execution.
 *
 * SECURITY: implementations must only ever be handed values whose provenance is
 * the workflow author — stored node config and node-type/schema defaults. A
 * reference arriving in a runtime value (an upstream node's output, a tool
 * parameter chosen by an LLM, a webhook payload) must never be substituted, or
 * anyone who can get a string into the graph can exfiltrate any secret the site
 * holds.
 *
 * @internal This interface is not part of the public API and may change without notice.
 */
interface SecretReferenceResolverInterface {

  /**
   * Substitutes every secret reference in an author-controlled value.
   *
   * Walks arrays recursively so references nested inside JSON-shaped config
   * are found. Non-string scalars are returned untouched.
   *
   * @param mixed $value
   *   The author-controlled value. NEVER pass a runtime-derived value.
   *
   * @return mixed
   *   The value with every reference replaced by its plaintext secret.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\SecretResolutionException
   *   When a reference names a secret that is not resolvable. An author who
   *   wrote a reference meant to use it, so an unresolvable one is an error
   *   rather than an empty string — silently substituting empty turns a local
   *   misconfiguration into a confusing failure from a third-party API.
   */
  public function substitute(mixed $value): mixed;

  /**
   * Whether a value contains at least one secret reference.
   *
   * Used to keep substituted values out of debug logging, and to flag
   * near-miss syntax at the save boundary.
   *
   * @param mixed $value
   *   The value to inspect. Arrays are walked recursively.
   *
   * @return bool
   *   TRUE when a reference is present.
   */
  public function containsReference(mixed $value): bool;

}
