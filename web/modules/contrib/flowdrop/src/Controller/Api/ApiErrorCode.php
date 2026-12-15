<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Controller\Api;

/**
 * The `error_code` vocabulary shared by every FlowDrop API door (API-8).
 *
 * API-8 requires each refusal to name *why* it was refused in a way a client
 * can branch on, so no consumer has to classify a refusal by matching
 * substrings of the human `error` text. `@flowdrop/flowdrop`'s
 * `classifyRefusal()` did exactly that against the signal API's three 409s,
 * which made the wording load-bearing: a reword that dropped a substring
 * silently reclassified the refusal and nothing errored (INT-16). Those three
 * codes were the first answer; this class is where the answer stops being
 * per-door.
 *
 * WHAT LIVES HERE. Only refusal reasons that mean the same thing at every
 * door. A door keeps its own constants for anything specific to it — as
 * `PipelineSignalController` does for `PIPELINE_TERMINAL`,
 * `INWARD_SIGNAL_ALREADY_PENDING` and `NO_ACTIVE_PAUSE` — because a code
 * naming one door's state has nothing to say at another's. Centralising those
 * would grow a registry no door owns; centralising these stops ten doors from
 * minting ten spellings of "not found".
 *
 * WHAT A CODE PROMISES. Once published, a code's meaning never changes and it
 * is never re-pointed at a different refusal. Adding one is additive; renaming
 * one is a break, and there is no deprecation path for a string a client
 * compares with `===`. Prefer a new code over widening an existing one.
 *
 * WHAT A CODE DOES NOT PROMISE. It does not identify the resource — the route
 * already does that, so `NOT_FOUND` on `/workflows/{id}` needs no
 * `WORKFLOW_NOT_FOUND` spelling. It carries no field locator either: a 422
 * names its per-error causes in `details[{code, message, locator}]` (STORE-5),
 * and the envelope code says only that validation is what failed.
 *
 * CASE. Screaming snake, matching the three published codes. The
 * `details[].code` vocabulary is a different key with its own history and is
 * NOT unified here — `ValidationResult` publishes `version_mismatch` while
 * `BundleImporter` publishes `BUNDLE_FLOW_ID_INVALID`, and both are already on
 * the wire.
 *
 * @internal
 *   The CLASS is ours to restructure, on the same footing as the shipped
 *   response trait. The code STRINGS are what clients and tests depend on, and
 *   those are covered by the served-payload rules, not by this annotation.
 */
final class ApiErrorCode {

  /**
   * The addressed resource does not exist, or is not visible to the caller.
   *
   * Deliberately not split by resource type: the route names the resource. A
   * door addressing several resources in one route (a message inside a
   * session) needs its own codes to tell them apart, and mints them itself.
   */
  public const NOT_FOUND = 'NOT_FOUND';

  /**
   * The resource exists and the caller may not act on it.
   *
   * Distinct from NOT_FOUND on purpose. A door that hides existence from an
   * unauthorised caller answers NOT_FOUND and says so at the call site.
   */
  public const ACCESS_DENIED = 'ACCESS_DENIED';

  /**
   * The request body is malformed, undecodable, or missing a required field.
   *
   * The body never reached a state worth validating. A body that decoded and
   * then failed the rules is VALIDATION_FAILED.
   */
  public const INVALID_REQUEST_BODY = 'INVALID_REQUEST_BODY';

  /**
   * A query parameter is malformed or carries the wrong type.
   *
   * The API-7 refusal: an array-valued `?search[]=x` where a scalar is
   * declared. Separate from INVALID_REQUEST_BODY because a client fixes it in
   * a different place.
   */
  public const INVALID_QUERY_PARAMETER = 'INVALID_QUERY_PARAMETER';

  /**
   * The payload decoded and was refused by the rules that govern it.
   *
   * Always a 422, and always alongside `details[]` naming the individual
   * causes. The envelope code says which stage refused; `details[].code` says
   * what about the payload was wrong.
   */
  public const VALIDATION_FAILED = 'VALIDATION_FAILED';

  /**
   * The supplied inputs don't match the workflow's declared manifest.
   *
   * Covers the same three reasons at every door that carries it: an
   * undeclared key, a missing required one, or a value that violates the
   * published schema for one it did declare. Distinct from
   * INVALID_REQUEST_BODY, which is a body that never reached a state worth
   * validating against anything — this one did, and the manifest is what it
   * failed.
   */
  public const INVALID_INPUTS = 'INVALID_INPUTS';

  /**
   * The route exists but does not accept the request's HTTP method.
   *
   * Always a 405, raised by the router before any door runs, and always
   * alongside the `Allow` header listing the methods the path does accept.
   * The remedy (use one of those) is the same at every door.
   */
  public const METHOD_NOT_ALLOWED = 'METHOD_NOT_ALLOWED';

  /**
   * The caller is over a flood-control rate limit.
   *
   * The remedy (wait and retry) and the meaning are the same wherever a
   * door gates on request rate, so a door mints no code of its own for it.
   */
  public const RATE_LIMITED = 'RATE_LIMITED';

  /**
   * An unexpected failure. Deliberately opaque.
   *
   * The one code that says nothing actionable, because the accompanying 500
   * has nothing actionable to say: the cause is logged, not published. A
   * refusal a client could have avoided is never this code.
   */
  public const INTERNAL_ERROR = 'INTERNAL_ERROR';

  /**
   * Not instantiable: a constant holder, not a service.
   */
  private function __construct() {}

}
