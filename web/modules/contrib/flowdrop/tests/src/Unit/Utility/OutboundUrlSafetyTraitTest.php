<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Utility\OutboundUrlSafetyTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests that the shared SSRF guard survives a redirect.
 *
 * The pre-flight check plus `CURLOPT_RESOLVE` only ever bind the host the
 * workflow author typed. A public host answering `302 Location:
 * http://169.254.169.254/` used to walk the request straight past a guard
 * that had already run and reported success, which made
 * `allow_internal_requests: false` a promise the module could not keep.
 *
 * spec-registry: NET-2, NET-3
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class OutboundUrlSafetyTraitTest extends TestCase {

  /**
   * Redirect targets are re-validated, and a private hop is refused.
   *
   * Covers spec-registry: NET-2 (every hop is re-validated).
   */
  public function testRedirectIntoLinkLocalRangeIsRefused(): void {
    $caller = new OutboundUrlSafetyTestCaller([
      'public.example.com' => '93.184.216.34',
      '169.254.169.254' => '169.254.169.254',
    ]);

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessageMatches('/refused to follow a redirect/');
    $caller->call('https://public.example.com/start', [
      new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
      new Response(200, [], 'secrets'),
    ]);
  }

  /**
   * A hop onto an RFC1918 address is refused just as the first host would be.
   *
   * Covers spec-registry: NET-2 (every hop is re-validated).
   */
  public function testRedirectIntoPrivateRangeIsRefused(): void {
    $caller = new OutboundUrlSafetyTestCaller([
      'public.example.com' => '93.184.216.34',
      'internal.example.com' => '10.0.0.5',
    ]);

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessageMatches('/private or reserved/');
    $caller->call('https://public.example.com/start', [
      new Response(302, ['Location' => 'https://internal.example.com/admin']),
      new Response(200, [], 'secrets'),
    ]);
  }

  /**
   * A hop whose scheme is not http/https is refused.
   *
   * The declared `protocols` list turns this one away inside Guzzle before
   * `on_redirect` is reached, so the exception type differs from the other
   * refusals — what is pinned is that the hop is not taken.
   *
   * Covers spec-registry: NET-3 (hop protocols are held to http/https).
   */
  public function testRedirectToDisallowedSchemeIsRefused(): void {
    $caller = new OutboundUrlSafetyTestCaller([
      'public.example.com' => '93.184.216.34',
    ]);

    $this->expectException(BadResponseException::class);
    $this->expectExceptionMessageMatches('/allowed redirect protocols/');
    $caller->call('https://public.example.com/start', [
      new Response(302, ['Location' => 'ftp://public.example.com/etc']),
      new Response(200, [], 'secrets'),
    ]);
  }

  /**
   * A redirect between public hosts is still followed.
   *
   * Re-validating rather than refusing is the whole point: shorteners and
   * canonical-host bounces are ordinary workflow traffic.
   *
   * Covers spec-registry: NET-2 (public hops keep working).
   */
  public function testRedirectBetweenPublicHostsIsFollowed(): void {
    $caller = new OutboundUrlSafetyTestCaller([
      'short.example.com' => '93.184.216.34',
      'target.example.com' => '93.184.216.35',
    ]);

    $response = $caller->call('https://short.example.com/x', [
      new Response(302, ['Location' => 'https://target.example.com/real']),
      new Response(200, [], 'arrived'),
    ]);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('arrived', (string) $response->getBody());
  }

  /**
   * Nodes allowed internal targets may be redirected within them.
   *
   * Covers spec-registry: NET-3 (allow_internal_requests covers hops too).
   */
  public function testAllowInternalPermitsPrivateRedirectTarget(): void {
    $caller = new OutboundUrlSafetyTestCaller([]);

    $response = $caller->call(
      'https://internal.corp/start',
      [
        new Response(302, ['Location' => 'http://10.0.0.5/next']),
        new Response(200, [], 'internal'),
      ],
      allowInternal: TRUE,
    );

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('internal', (string) $response->getBody());
  }

  /**
   * The redirect posture is stated, not inherited.
   *
   * Covers spec-registry: NET-3 (bounded, non-strict, referer-free hops).
   */
  public function testRedirectPostureIsBoundedAndDoesNotLeakTheOrigin(): void {
    $caller = new OutboundUrlSafetyTestCaller([]);

    $guarded = $caller->options(FALSE)['allow_redirects'];
    $this->assertIsArray($guarded);
    $this->assertSame(5, $guarded['max']);
    $this->assertFalse($guarded['strict']);
    $this->assertFalse($guarded['referer']);
    $this->assertSame(['http', 'https'], $guarded['protocols']);
    $this->assertArrayHasKey('on_redirect', $guarded);

    $permissive = $caller->options(TRUE)['allow_redirects'];
    $this->assertIsArray($permissive);
    $this->assertArrayNotHasKey('on_redirect', $permissive);
    $this->assertSame(5, $permissive['max'], 'Hops stay bounded either way.');
  }

}

/**
 * Minimal trait consumer with DNS stubbed out.
 */
class OutboundUrlSafetyTestCaller {

  use OutboundUrlSafetyTrait;

  /**
   * Hostname => IP, standing in for DNS.
   *
   * @param array<string, string> $hosts
   *   The resolution table.
   */
  public function __construct(private readonly array $hosts) {}

  /**
   * Issues a request through the real redirect middleware.
   *
   * @param string $url
   *   The URL to call.
   * @param array<int, mixed> $responses
   *   Queued Guzzle responses.
   * @param bool $allowInternal
   *   Whether internal targets are permitted.
   */
  public function call(string $url, array $responses, bool $allowInternal = FALSE): ResponseInterface {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    return $client->request('GET', $url, $this->redirectSafetyOptions($allowInternal));
  }

  /**
   * Exposes the built options for direct inspection.
   *
   * @return array<string, mixed>
   *   The Guzzle options.
   */
  public function options(bool $allowInternal): array {
    return $this->redirectSafetyOptions($allowInternal);
  }

  /**
   * {@inheritdoc}
   */
  protected function resolveHostname(string $host): ?string {
    return $this->hosts[$host] ?? NULL;
  }

}
