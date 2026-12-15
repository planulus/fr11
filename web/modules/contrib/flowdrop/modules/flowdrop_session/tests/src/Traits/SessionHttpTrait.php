<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Traits;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Calls the session HTTP surface through the real kernel, as one account.
 *
 * Routing, parameter conversion, `_entity_access`, `_permission` and the
 * API exception subscriber all run, so a test sees what a client sees.
 * For use in kernel tests that use UserCreationTrait.
 */
trait SessionHttpTrait {

  /**
   * Sends one request to the HTTP kernel as the given account.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path, e.g. `/api/flowdrop/sessions/<uuid>`.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The caller; NULL for anonymous.
   * @param string $body
   *   The JSON body, '' for none.
   */
  protected function callSessionApi(string $method, string $path, ?AccountInterface $account, string $body = ''): Response {
    $this->setCurrentUser($account ?? new AnonymousUserSession());
    $request = Request::create($path, $method, server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get('rest'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Decodes a response body.
   *
   * @return array<string, mixed>
   *   The decoded JSON object.
   */
  protected function decodeSessionApi(Response $response): array {
    $decoded = json_decode((string) $response->getContent(), TRUE);
    self::assertIsArray($decoded, (string) $response->getContent());
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

}
