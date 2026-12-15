<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * SSRF guard for node processors that call a caller-supplied URL.
 *
 * Any node that lets a workflow author name the host it talks to can be
 * pointed at the site's own metadata service, an internal admin port, or a
 * neighbour on the private network. The check is the same wherever it
 * appears, so it lives once, here, rather than being copied per node — a
 * second copy is a second thing to forget to fix.
 *
 * The returned IP is the second half of the guard: resolving a name and then
 * handing the NAME to curl re-resolves it, so a hostile DNS server can
 * answer with a public address for the check and a private one for the
 * request. Callers MUST pin the request to the returned IP via
 * `CURLOPT_RESOLVE`, which closes the DNS-rebinding window — that window
 * only, not every way the request can end up somewhere else.
 *
 * The third half is redirects. Pinning binds the ORIGINAL host, so a public
 * host that answers `302 Location: http://169.254.169.254/` walks the
 * request straight past a guard that has already run. Callers MUST therefore
 * also merge `redirectSafetyOptions()`, which re-runs the same validation on
 * every hop.
 *
 * Residual window, stated rather than papered over: the per-hop check
 * resolves the hop's hostname and then lets Guzzle resolve it again for the
 * actual request, because a redirect is followed inside the client and there
 * is no per-hop `CURLOPT_RESOLVE` to set. A hostile DNS server that answers
 * differently between those two lookups can still land a redirect on a
 * private address. The initial request does not have this hole; the hops do.
 *
 * @internal
 */
trait OutboundUrlSafetyTrait {

  /**
   * Validates that a URL is safe from SSRF attacks.
   *
   * Ensures the URL uses an allowed scheme (http/https) and, unless internal
   * requests are explicitly allowed, verifies the resolved IP address is not
   * in a private or reserved range.
   *
   * @param string $url
   *   The URL to validate.
   * @param bool $allowInternal
   *   Whether to skip the private/reserved IP range check.
   *
   * @return string|null
   *   The validated, resolved IP address to pin the request to, or NULL when
   *   internal requests are allowed and no pinning is needed.
   *
   * @throws \Drupal\flowdrop\Exception\InvalidNodeConfigurationException
   *   If the URL fails safety validation.
   */
  protected function validateUrlSafety(string $url, bool $allowInternal = FALSE): ?string {
    // Validate URL scheme — only http and https are allowed.
    $scheme = parse_url($url, PHP_URL_SCHEME);
    if (!in_array(strtolower((string) $scheme), ['http', 'https'], TRUE)) {
      throw new InvalidNodeConfigurationException(
        "URL scheme not allowed: " . $scheme . ". Only http and https are permitted."
      );
    }

    // If internal requests are explicitly allowed, skip IP range validation.
    // Return NULL to indicate no DNS pinning is required.
    if ($allowInternal) {
      return NULL;
    }

    // Resolve the hostname to an IP address.
    $host = parse_url($url, PHP_URL_HOST);
    if ($host === NULL || $host === FALSE) {
      throw new InvalidNodeConfigurationException(
        "Unable to parse hostname from URL: " . $url
      );
    }

    $ip = $this->resolveHostname($host);
    if ($ip === NULL) {
      throw new InvalidNodeConfigurationException(
        "Unable to resolve hostname: " . $host
      );
    }

    // Check if the resolved IP is in a private or reserved range.
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
      throw new InvalidNodeConfigurationException(
        "SSRF protection: requests to private or reserved IP addresses are not allowed. "
        . "Host " . $host . " resolved to " . $ip . "."
      );
    }

    // Return the validated IP for DNS pinning in the caller.
    return $ip;
  }

  /**
   * Builds the curl option that pins a request to an already-validated IP.
   *
   * @param string $url
   *   The URL the request will be made to.
   * @param string|null $resolvedIp
   *   The IP returned by validateUrlSafety(), or NULL for no pinning.
   *
   * @return array<string, mixed>
   *   Guzzle request options to merge — empty when no pinning applies.
   */
  protected function dnsPinningOptions(string $url, ?string $resolvedIp): array {
    if ($resolvedIp === NULL) {
      return [];
    }
    $host = (string) parse_url($url, PHP_URL_HOST);
    $scheme = (string) parse_url($url, PHP_URL_SCHEME);
    $port = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80);
    // IPv6 addresses need brackets in CURLOPT_RESOLVE.
    $resolveAddr = filter_var($resolvedIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
      ? "[{$resolvedIp}]"
      : $resolvedIp;

    return ['curl' => [\CURLOPT_RESOLVE => ["{$host}:{$port}:{$resolveAddr}"]]];
  }

  /**
   * Builds the Guzzle options that keep redirects inside the guard.
   *
   * `validateUrlSafety()` only ever sees the URL the author typed. Guzzle
   * follows up to five redirects by default and the DNS pinning applies to
   * the first host only, so without this the whole check is one `302` away
   * from being irrelevant.
   *
   * Redirects are re-validated rather than refused: workflows that follow
   * them legitimately (shorteners, canonical-host bounces, HTTP→HTTPS) keep
   * working, and only a hop that lands on a private or reserved address is
   * turned away. Everything else here restates Guzzle's own defaults so the
   * posture is visible instead of inherited — `strict` off (a 301/302 on a
   * POST degrades to GET, as browsers do), `referer` off (the origin URL,
   * query string included, is never handed to the next host), and the hop
   * protocols held to http/https so the scheme check cannot be sidestepped.
   *
   * @param bool $allowInternal
   *   Whether the node explicitly permits internal targets. When TRUE the
   *   per-hop check is skipped, exactly as the initial check is: a node told
   *   it may talk to the internal network may also be redirected within it.
   * @param int $maxRedirects
   *   Maximum hops to follow.
   *
   * @return array<string, mixed>
   *   Guzzle request options to merge.
   */
  protected function redirectSafetyOptions(bool $allowInternal = FALSE, int $maxRedirects = 5): array {
    $config = [
      'max' => $maxRedirects,
      'strict' => FALSE,
      'referer' => FALSE,
      'protocols' => ['http', 'https'],
    ];

    if (!$allowInternal) {
      $config['on_redirect'] = function (
        RequestInterface $request,
        ResponseInterface $response,
        UriInterface $uri,
      ): void {
        try {
          $this->validateUrlSafety((string) $uri, FALSE);
        }
        catch (InvalidNodeConfigurationException $e) {
          throw new InvalidNodeConfigurationException(
            'SSRF protection: refused to follow a redirect from '
            . $request->getUri() . ' to ' . $uri . '. ' . $e->getMessage(),
            0,
            $e,
          );
        }
      };
    }

    return ['allow_redirects' => $config];
  }

  /**
   * Resolves a hostname to an IPv4 or IPv6 address.
   *
   * Tries IPv4 via gethostbyname() first, then falls back to IPv6 via
   * dns_get_record(DNS_AAAA) for IPv6-only hosts. Kept as a separate
   * protected method so tests can override DNS resolution without network
   * calls.
   *
   * @param string $host
   *   The hostname to resolve.
   *
   * @return string|null
   *   The resolved IP address, or NULL if resolution fails.
   */
  protected function resolveHostname(string $host): ?string {
    // gethostbyname() returns the input unchanged on failure.
    $ip = gethostbyname($host);
    if ($ip !== $host || filter_var($host, FILTER_VALIDATE_IP)) {
      return $ip;
    }
    // IPv4 resolution failed — try IPv6 via dns_get_record().
    $aaaaRecords = dns_get_record($host, DNS_AAAA);
    if (!empty($aaaaRecords)) {
      $ipv6 = $aaaaRecords[0]['ipv6'] ?? NULL;
      if (is_string($ipv6)) {
        return $ipv6;
      }
    }
    return NULL;
  }

}
