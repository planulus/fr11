<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Http\ClientFactory;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Exception\NodeProcessingException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop\Utility\OutboundUrlSafetyTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for HTTP Request nodes.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "http_request",
  label: new TranslatableMarkup("HTTP Request"),
  description: "HTTP request operations",
  version: "1.0.0"
)]
class HttpRequest extends AbstractFlowDropNodeProcessor implements HasSideEffectsInterface {

  use OutboundUrlSafetyTrait;
  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\Client
   */
  protected Client $httpClient;

  /**
   * Constructs an HttpRequest object.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Http\ClientFactory $clientFactory
   *   The HTTP client factory.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected ClientFactory $clientFactory,
  ) {
    $this->httpClient = $this->clientFactory->fromOptions([
      "timeout" => 30,
      "connect_timeout" => 10,
    ]);
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get("http_client_factory")
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $url = $params->get("url") ?? $params->get("url", "");
    $rawMethod = $params->get("method") ?? $params->get("method", "GET");
    $method = strtoupper(is_string($rawMethod) ? $rawMethod : "GET");

    // Merge config headers with runtime headers.
    $configHeaders = $params->get("headers", []);
    $runtimeHeaders = $params->get("headers", []);
    $headers = array_merge(
      is_array($configHeaders) ? $configHeaders : [],
      is_array($runtimeHeaders) ? $runtimeHeaders : [],
    );

    $body = $params->get("body") ?? $params->get("body", "");
    $timeout = $params->get("timeout", 30);

    if (empty($url)) {
      throw new InvalidNodeConfigurationException("No URL provided for HTTP request");
    }

    // Validate URL.
    if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
      $urlLabel = is_scalar($url) ? (string) $url : get_debug_type($url);
      throw new InvalidNodeConfigurationException("Invalid URL provided: " . $urlLabel);
    }

    // SSRF protection: validate URL safety and obtain the pinned IP.
    $allowInternalRequests = (bool) $params->get("allow_internal_requests", FALSE);
    $resolvedIp = $this->validateUrlSafety($url, $allowInternalRequests);

    try {
      // Prepare request options.
      $options = [
        "timeout" => $timeout,
        "headers" => $headers,
      ];

      // Pin curl to the already-validated IP to prevent DNS rebinding
      // (TOCTOU): re-resolving the name would let a hostile DNS server
      // answer publicly for the check and privately for the request.
      $options = array_merge($options, $this->dnsPinningOptions($url, $resolvedIp));

      // The pinning above binds the original host only. Re-run the same
      // safety check on every redirect target, or one 302 into the metadata
      // service walks past the guard entirely.
      $options = array_merge($options, $this->redirectSafetyOptions($allowInternalRequests));

      // Add body for POST/PUT requests.
      if (in_array($method, ["POST", "PUT", "PATCH"]) && !empty($body)) {
        $options["body"] = $body;
      }

      // Make the request.
      $response = $this->httpClient->request($method, $url, $options);

      // Get response data.
      $statusCode = $response->getStatusCode();
      $responseHeaders = $response->getHeaders();
      $responseBody = $response->getBody()->getContents();

      // Try to parse JSON response.
      $jsonData = NULL;
      if (str_contains($responseHeaders["Content-Type"][0] ?? "", "application/json")) {
        $jsonData = JSON::decode($responseBody);
      }

      return [
        "status_code" => $statusCode,
        "headers" => $responseHeaders,
        "body" => $responseBody,
        "json" => $jsonData,
        "url" => $url,
        "method" => $method,
        "request_time" => microtime(TRUE),
      ];
    }
    catch (RequestException $e) {
      throw new NodeProcessingException("HTTP request failed: " . $e->getMessage(), 0, $e);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "url" => [
          "type" => "string",
          "title" => "URL",
          "description" => "The URL to request",
          "default" => "",
        ],
        "method" => [
          "type" => "string",
          "title" => "HTTP Method",
          "description" => "The HTTP method to use",
          "default" => "GET",
          "enum" => ["GET", "POST", "PUT", "DELETE", "PATCH", "HEAD", "OPTIONS"],
        ],
        "headers" => [
          "type" => "object",
          "format" => "json",
          "title" => "Headers",
          "description" => "HTTP headers to send",
          "default" => [],
        ],
        "body" => [
          "type" => "string",
          "format" => "multiline",
          "title" => "Request Body",
          "description" => "Request body for POST/PUT requests",
          "default" => "",
        ],
        "timeout" => [
          "type" => "integer",
          "title" => "Timeout",
          "description" => "Request timeout in seconds",
          "default" => 30,
          "minimum" => 1,
          "maximum" => 300,
        ],
        "follow_redirects" => [
          "type" => "boolean",
          "title" => "Follow Redirects",
          "description" => "Whether to follow HTTP redirects",
          "default" => TRUE,
        ],
        "allow_internal_requests" => [
          "type" => "boolean",
          "title" => "Allow Internal Requests",
          "description" => "Allow requests to internal/private IP addresses. WARNING: Enabling this may expose internal services to SSRF attacks.",
          "default" => FALSE,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "status_code" => [
          "type" => "integer",
          "description" => "HTTP response status code",
        ],
        "headers" => [
          "type" => "array",
          "description" => "HTTP response headers",
        ],
        "body" => [
          "type" => "string",
          "description" => "HTTP response body",
        ],
        "json" => [
          "type" => "array",
          "description" => "Parsed JSON response (if applicable)",
        ],
        "url" => [
          "type" => "string",
          "description" => "The URL that was requested",
        ],
        "method" => [
          "type" => "string",
          "description" => "The HTTP method used",
        ],
        "request_time" => [
          // JSON Schema has no `float`: fractional values are `number`.
          // microtime(TRUE) returns one, so the port was a `string` lane on
          // a float payload until SCH-34 covered output schemas.
          "type" => "number",
          "description" => "Timestamp when request was made",
        ],
      ],
    ];
  }

  /**
   * Test connection to a URL.
   *
   * @param string $url
   *   The URL to test.
   * @param int $timeout
   *   Connection timeout.
   *
   * @return array{reachable: bool, status_code?: int, response_time?: float, url: string, error?: string}
   *   Test results.
   */
  protected function testConnection(string $url, int $timeout): array {
    try {
      $startTime = microtime(TRUE);

      // Use HEAD request for faster connection test.
      $response = $this->httpClient->request("HEAD", $url, [
        "timeout" => $timeout,
        "connect_timeout" => $timeout,
      ]);

      $responseTime = microtime(TRUE) - $startTime;

      return [
        "reachable" => TRUE,
        "status_code" => $response->getStatusCode(),
        "response_time" => $responseTime,
        "url" => $url,
      ];
    }
    catch (\Exception $e) {
      return [
        "reachable" => FALSE,
        "error" => $e->getMessage(),
        "url" => $url,
      ];
    }
  }

}
