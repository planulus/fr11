<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Http\ClientFactory;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\HttpRequest;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Tests the HttpRequest node processor SSRF protection and DNS resolution.
 *
 * Uses a TestableHttpRequest subclass to stub out DNS resolution, allowing
 * tests to exercise the validation and CURLOPT_RESOLVE logic without network
 * calls.
 *
 * spec-registry: NET-1, NET-2
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(HttpRequest::class)]
class HttpRequestTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Creates a testable processor with DNS resolution stubbed to return $ip.
   *
   * @param string|null $mockedIp
   *   IP to return from resolveHostname(), or NULL to simulate
   *   resolution failure.
   *
   * @return array{0: \Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor\TestableHttpRequest, 1: \Prophecy\Prophecy\ObjectProphecy<\GuzzleHttp\Client>}
   *   A tuple of TestableHttpRequest and ObjectProphecy.
   */
  private function createProcessor(?string $mockedIp): array {
    $clientProphecy = $this->prophesize(Client::class);
    $factoryProphecy = $this->prophesize(ClientFactory::class);
    $factoryProphecy->fromOptions(Argument::any())->willReturn($clientProphecy->reveal());

    $processor = new TestableHttpRequest(
      [], 'http_request', ['id' => 'http_request'],
      $factoryProphecy->reveal()
    );
    $processor->mockedIp = $mockedIp;

    return [$processor, $clientProphecy];
  }

  /**
   * Stubs all ParameterBagInterface::get() calls used by process().
   *
   * @param \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface> $params
   *   The (unrevealed) parameter bag prophecy to stub.
   * @param string $url
   *   The `url` input value.
   * @param string $method
   *   The `method` input value.
   * @param bool $allowInternal
   *   The `allow_internal_requests` input value.
   */
  private function stubParams(
    ObjectProphecy $params,
    string $url,
    string $method = 'GET',
    bool $allowInternal = FALSE,
  ): void {
    $params->get('url')->willReturn($url);
    $params->get('method')->willReturn($method);
    $params->get('headers', [])->willReturn([]);
    $params->get('body')->willReturn('');
    $params->get('timeout', 30)->willReturn(30);
    $params->get('allow_internal_requests', FALSE)->willReturn($allowInternal);
  }

  /**
   * Asserts the first CURLOPT_RESOLVE entry in captured request options.
   *
   * @param array<mixed> $options
   *   The request options captured from the Guzzle client call.
   *
   * @return mixed
   *   The first CURLOPT_RESOLVE entry.
   */
  private function firstCurlResolveEntry(array $options): mixed {
    $this->assertArrayHasKey('curl', $options);
    $curl = $options['curl'];
    $this->assertIsArray($curl);
    $this->assertArrayHasKey(\CURLOPT_RESOLVE, $curl);
    $resolve = $curl[\CURLOPT_RESOLVE];
    $this->assertIsArray($resolve);
    $this->assertArrayHasKey(0, $resolve);
    return $resolve[0];
  }

  /**
   * Tests validateUrlSafety().
   */
  public function testDisallowedSchemeThrows(): void {
    [$processor] = $this->createProcessor('1.2.3.4');
    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'ftp://example.com/path');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessageMatches('/scheme not allowed/');
    $processor->process($params->reveal());
  }

  /**
   * Tests validateUrlSafety() and resolveHostname().
   */
  public function testUnresolvableHostThrows(): void {
    [$processor] = $this->createProcessor(NULL);
    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://unresolvable.example.invalid');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessageMatches('/Unable to resolve hostname/');
    $processor->process($params->reveal());
  }

  /**
   * Tests validateUrlSafety().
   */
  public function testPrivateIpv4Blocked(): void {
    [$processor] = $this->createProcessor('192.168.1.1');
    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://internal.example.com');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessageMatches('/SSRF protection/');
    $processor->process($params->reveal());
  }

  /**
   * Tests validateUrlSafety().
   */
  public function testPrivateIpv6Blocked(): void {
    [$processor] = $this->createProcessor('::1');
    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://ipv6-loopback.example.com');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessageMatches('/SSRF protection/');
    $processor->process($params->reveal());
  }

  /**
   * IPv4 resolved addresses must not be bracketed in CURLOPT_RESOLVE.
   */
  public function testIpv4AddressNotBracketedInCurlResolve(): void {
    [$processor, $clientProphecy] = $this->createProcessor('93.184.216.34');

    $capturedOptions = [];
    $clientProphecy
      ->request('GET', 'https://example.com', Argument::that(
        function (array $opts) use (&$capturedOptions): bool {
          $capturedOptions = $opts;
          return TRUE;
        }
      ))
      ->willReturn(new Response(200, ['Content-Type' => ['text/plain']], 'ok'));

    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://example.com');
    $processor->process($params->reveal());

    $this->assertSame(
      'example.com:443:93.184.216.34',
      $this->firstCurlResolveEntry($capturedOptions)
    );
  }

  /**
   * IPv6 resolved addresses must be wrapped in brackets in CURLOPT_RESOLVE.
   *
   * Curl requires the [addr] bracket notation for IPv6 in CURLOPT_RESOLVE
   * entries so it can distinguish the address from the port separator colon.
   */
  public function testIpv6AddressBracketedInCurlResolve(): void {
    $ipv6 = '2606:2800:220:1:248:1893:25c8:1946';
    [$processor, $clientProphecy] = $this->createProcessor($ipv6);

    $capturedOptions = [];
    $clientProphecy
      ->request('GET', 'https://example.com', Argument::that(
        function (array $opts) use (&$capturedOptions): bool {
          $capturedOptions = $opts;
          return TRUE;
        }
      ))
      ->willReturn(new Response(200, ['Content-Type' => ['text/plain']], 'ok'));

    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://example.com');
    $processor->process($params->reveal());

    $this->assertSame(
      "example.com:443:[{$ipv6}]",
      $this->firstCurlResolveEntry($capturedOptions)
    );
  }

  /**
   * Internal requests skip SSRF check and CURLOPT_RESOLVE pinning.
   */
  public function testAllowInternalRequestsSkipsSsrfCheckAndPinning(): void {
    // mockedIp=NULL simulates a host that would fail DNS — but with
    // allow_internal_requests TRUE, resolveHostname() is never called.
    [$processor, $clientProphecy] = $this->createProcessor(NULL);

    $capturedOptions = [];
    $clientProphecy
      ->request('GET', 'https://internal.corp', Argument::that(
        function (array $opts) use (&$capturedOptions): bool {
          $capturedOptions = $opts;
          return TRUE;
        }
      ))
      ->willReturn(new Response(200, ['Content-Type' => ['text/plain']], 'ok'));

    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://internal.corp', allowInternal: TRUE);
    $result = $processor->process($params->reveal());

    $this->assertSame(200, $result['status_code']);
    $this->assertArrayNotHasKey('curl', $capturedOptions);
  }

  /**
   * Non-default port is used in CURLOPT_RESOLVE entry.
   */
  public function testCustomPortUsedInCurlResolve(): void {
    [$processor, $clientProphecy] = $this->createProcessor('93.184.216.34');

    $capturedOptions = [];
    $clientProphecy
      ->request('GET', 'https://example.com:8443/path', Argument::that(
        function (array $opts) use (&$capturedOptions): bool {
          $capturedOptions = $opts;
          return TRUE;
        }
      ))
      ->willReturn(new Response(200, ['Content-Type' => ['text/plain']], 'ok'));

    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://example.com:8443/path');
    $processor->process($params->reveal());

    $this->assertSame(
      'example.com:8443:93.184.216.34',
      $this->firstCurlResolveEntry($capturedOptions)
    );
  }

  /**
   * A 302 into the metadata service is refused, not followed.
   *
   * The pre-flight check and CURLOPT_RESOLVE both bind the original host, so
   * before the per-hop check a public host could redirect the node onto
   * 169.254.169.254 and the guard would have already reported success.
   *
   * Covers spec-registry: NET-2 (every hop is re-validated).
   */
  public function testRedirectIntoLinkLocalRangeIsRefused(): void {
    $processor = $this->createProcessorWithResponses(
      [
        new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        new Response(200, ['Content-Type' => ['text/plain']], 'credentials'),
      ],
      [
        'public.example.com' => '93.184.216.34',
        '169.254.169.254' => '169.254.169.254',
      ],
    );

    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://public.example.com/start');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessageMatches('/refused to follow a redirect/');
    $processor->process($params->reveal());
  }

  /**
   * A redirect between public hosts is still followed.
   *
   * Covers spec-registry: NET-2 (public hops keep working).
   */
  public function testRedirectBetweenPublicHostsIsFollowed(): void {
    $processor = $this->createProcessorWithResponses(
      [
        new Response(302, ['Location' => 'https://target.example.com/real']),
        new Response(200, ['Content-Type' => ['text/plain']], 'arrived'),
      ],
      [
        'short.example.com' => '93.184.216.34',
        'target.example.com' => '93.184.216.35',
      ],
    );

    $params = $this->prophesize(ParameterBagInterface::class);
    $this->stubParams($params, 'https://short.example.com/x');
    $result = $processor->process($params->reveal());

    $this->assertSame(200, $result['status_code']);
    $this->assertSame('arrived', $result['body']);
  }

  /**
   * Creates a processor backed by a real client over queued responses.
   *
   * The prophesized client used elsewhere never runs Guzzle's redirect
   * middleware, which is precisely the code under test here.
   *
   * @param array<int, mixed> $responses
   *   Queued Guzzle responses.
   * @param array<string, string> $hosts
   *   Hostname => IP resolution table.
   */
  private function createProcessorWithResponses(array $responses, array $hosts): TestableHttpRequest {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    $factoryProphecy = $this->prophesize(ClientFactory::class);
    $factoryProphecy->fromOptions(Argument::any())->willReturn($client);

    $processor = new TestableHttpRequest(
      [], 'http_request', ['id' => 'http_request'],
      $factoryProphecy->reveal()
    );
    $processor->mockedIps = $hosts;

    return $processor;
  }

}

/**
 * Test double that stubs DNS resolution to avoid real network lookups.
 */
class TestableHttpRequest extends HttpRequest {

  /**
   * The IP address returned by resolveHostname(), or NULL to simulate failure.
   */
  public ?string $mockedIp = NULL;

  /**
   * Per-host resolution table, consulted before $mockedIp.
   *
   * @var array<string, string>
   */
  public array $mockedIps = [];

  /**
   * {@inheritdoc}
   */
  protected function resolveHostname(string $host): ?string {
    return $this->mockedIps[$host] ?? $this->mockedIp;
  }

}
