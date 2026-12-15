<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Exception;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A 400 that carries the API-8 code naming why the request was refused.
 *
 * A drop-in for `BadRequestHttpException` wherever an API door refuses a
 * request it cannot answer. Everything that catches the Symfony class keeps
 * catching this — `catch (BadRequestHttpException)`, `catch
 * (HttpExceptionInterface)`, the door-level rethrow — so adopting it changes
 * nothing about control flow. What it adds is the one thing a caught
 * `BadRequestHttpException` cannot tell you: which 400 this is.
 *
 * 400 is the status that needs it. A 403 and a 404 mean one thing each and the
 * subscriber maps them from the status alone; a 400 covers an empty body, an
 * oversized body, undecodable JSON, a body that is not an object, and a query
 * parameter of the wrong type — five refusals, five remedies, one status.
 *
 * @see RefusalCodeInterface
 * @see \Drupal\flowdrop\Controller\Api\ApiErrorCode
 *
 * @internal Not `@api` yet. One of ten API doors is migrated, so the shape this
 *   marker publishes is still being tested against the doors that follow.
 *   Promoted in the minor that finishes the API-8 migration; a patch release is
 *   not where this module freezes a public contract (see
 *   `docs/reference/api/bc-policy.md`).
 */
class ApiBadRequestException extends BadRequestHttpException implements RefusalCodeInterface {

  /**
   * Constructs an ApiBadRequestException.
   *
   * @param string $message
   *   The human-readable refusal. Never contract — the code is.
   * @param string $errorCode
   *   The API-8 code naming the reason.
   * @param \Throwable|null $previous
   *   The underlying failure, when there is one.
   */
  public function __construct(
    string $message,
    private readonly string $errorCode,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, $previous);
  }

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return $this->errorCode;
  }

}
