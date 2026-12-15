<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Http\ClientFactory;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ResumableNodeProcessorInterface;
use Drupal\flowdrop\Utility\OutboundUrlSafetyTrait;
use Drupal\flowdrop_interrupt\DTO\ExecutionStamp;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Message\ExternalCallMessage;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface;
use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;
use GuzzleHttp\Client;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Calls an external system and pauses until it calls back.
 *
 * The inverse of the orchestration connector's inbound trigger: instead of
 * an external platform starting a FlowDrop run, a FlowDrop run starts work
 * elsewhere and waits for the result. Fire-and-forget is what an HTTP node
 * already does; this node is for the case where the answer matters and
 * arrives later.
 *
 * The interrupt is created BEFORE the call goes out, because its UUID is
 * what the callback URL is built from — the remote system cannot be told
 * where to answer until there is something to answer. That ordering also
 * closes the race where a very fast remote calls back before the local
 * request returns: the interrupt already exists, so the callback resolves
 * it normally.
 *
 * Failure of the outbound call cancels the interrupt before rethrowing. A
 * pause whose call never left is a run waiting on a message nobody was
 * asked to send.
 *
 * Every wait is bounded. `expires_in` is not optional and expiry is not
 * cosmetic: an expired outward interrupt ends its pipeline, so a remote
 * system that goes silent produces a cancelled run rather than one paused
 * forever.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "call_and_wait",
  label: new TranslatableMarkup("Call and Wait"),
  description: "Calls an external system and pauses the workflow until it calls back",
  version: "1.0.0"
)]
class CallAndWaitNode extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface, ResumableNodeProcessorInterface, HasSideEffectsInterface {

  use OutboundUrlSafetyTrait;

  /**
   * Default seconds to wait for the callback before giving up.
   */
  private const DEFAULT_EXPIRES_IN = 3600;

  /**
   * Default seconds to wait for the outbound request itself.
   */
  private const DEFAULT_TIMEOUT = 30;

  /**
   * The execution context.
   */
  protected ?ExecutionContextDTO $executionContext = NULL;

  /**
   * The HTTP client.
   */
  protected Client $httpClient;

  /**
   * Constructs a CallAndWaitNode.
   *
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface $messageBus
   *   Creates the interrupt entity.
   * @param \Drupal\flowdrop_interrupt\Service\InterruptManagerInterface $interruptManager
   *   Used to cancel the interrupt when the call fails to go out.
   * @param \Drupal\Core\Http\ClientFactory $clientFactory
   *   The HTTP client factory.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected InterruptMessageBusInterface $messageBus,
    protected InterruptManagerInterface $interruptManager,
    ClientFactory $clientFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->httpClient = $clientFactory->fromOptions();
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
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
      $container->get("flowdrop_interrupt.message_bus"),
      $container->get("flowdrop_interrupt.manager"),
      $container->get("http_client_factory"),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function setExecutionContext(ExecutionContextDTO $context): void {
    $this->executionContext = $context;
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $url = trim($params->getString("url", ""));
    if ($url === "") {
      throw new InvalidNodeConfigurationException("Call and Wait: no URL configured.");
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
      throw new InvalidNodeConfigurationException("Call and Wait: invalid URL: " . $url);
    }

    // Validate before creating anything: a URL we will refuse to call should
    // not leave a pending interrupt behind.
    $allowInternal = (bool) $params->get("allow_internal_requests", FALSE);
    $resolvedIp = $this->validateUrlSafety($url, $allowInternal);

    $expiresIn = $params->getInt("expires_in", self::DEFAULT_EXPIRES_IN);
    if ($expiresIn <= 0) {
      throw new InvalidNodeConfigurationException(
        "Call and Wait: expires_in must be a positive number of seconds — an unbounded wait cannot be resumed if the remote never answers."
      );
    }

    $raw = $params->get("payload", []);
    if (!is_array($raw)) {
      $raw = ["value" => $raw];
    }
    $payload = [];
    foreach ($raw as $key => $value) {
      $payload[(string) $key] = $value;
    }

    $interrupt = $this->createInterrupt($expiresIn, $url);
    $interruptId = (string) ($interrupt->uuid() ?? "");

    try {
      $this->dispatchCall($url, $resolvedIp, $allowInternal, $interruptId, $payload, $params);
    }
    catch (\Throwable $e) {
      // Nobody was asked to answer, so nothing will. Release the pause
      // rather than leaving the run waiting out its full TTL.
      $this->interruptManager->cancelInterrupt($interruptId);
      throw new \RuntimeException(
        "Call and Wait: outbound call to " . $url . " failed: " . $e->getMessage(),
        0,
        $e,
      );
    }

    throw new InterruptRequiredException(
      $interrupt,
      $this->buildContext($url, $interruptId),
      "Workflow paused awaiting an external callback",
    );
  }

  /**
   * {@inheritdoc}
   *
   * Hands the callback body to downstream nodes as-is. The remote system's
   * payload is this node's whole value; reshaping it here would mean
   * guessing at a contract only the workflow author knows.
   */
  public function resume(
    ResolvedInterruptInterface $interrupt,
    ParameterBagInterface $params,
  ): array {
    return [
      "response" => $interrupt->getResponseData(),
      "interrupt_id" => $interrupt->getInterruptId(),
      "response_time" => $interrupt->getResolvedAt() ?? time(),
    ];
  }

  /**
   * Creates the pending interrupt this node will wait on.
   *
   * @param int $expiresIn
   *   TTL in seconds.
   * @param string $url
   *   The URL being called, recorded for operators reading the interrupt.
   */
  private function createInterrupt(int $expiresIn, string $url): FlowDropInterruptInterface {
    $nodeId = $this->executionContext?->getMetadata()["node_id"] ?? "call_and_wait";

    return $this->messageBus->dispatch(
      new ExternalCallMessage(
        message: "Awaiting callback from " . $url,
        expiresIn: $expiresIn,
        context: ["target_url" => $url],
      ),
      new ExecutionStamp(
        workflowId: $this->executionContext?->getWorkflowId() ?? "",
        nodeId: is_string($nodeId) ? $nodeId : "call_and_wait",
        pipelineId: $this->executionContext?->getPipelineId(),
      ),
    );
  }

  /**
   * Sends the outbound request telling the remote where to call back.
   *
   * @param string $url
   *   The validated target URL.
   * @param string|null $resolvedIp
   *   The IP to pin the request to, from validateUrlSafety().
   * @param bool $allowInternal
   *   Whether the node permits internal targets, applied to redirects too.
   * @param string $interruptId
   *   The interrupt UUID the callback must carry.
   * @param array<string, mixed> $payload
   *   The caller-supplied body content.
   * @param \Drupal\flowdrop\DTO\ParameterBagInterface $params
   *   The node parameters.
   *
   * @throws \GuzzleHttp\Exception\GuzzleException
   *   If the request fails.
   */
  private function dispatchCall(
    string $url,
    ?string $resolvedIp,
    bool $allowInternal,
    string $interruptId,
    array $payload,
    ParameterBagInterface $params,
  ): void {
    $headers = $params->get("headers", []);
    $options = [
      "timeout" => $params->getInt("timeout", self::DEFAULT_TIMEOUT),
      "headers" => array_merge(
        ["Content-Type" => "application/json"],
        is_array($headers) ? $headers : [],
      ),
      "json" => [
        "callback_url" => $this->callbackUrl($interruptId),
        "interrupt_id" => $interruptId,
        "payload" => $payload,
      ],
    ];

    // Pinning binds the first host only, so the hops get the same check.
    $this->httpClient->request(
      "POST",
      $url,
      array_merge(
        $options,
        $this->dnsPinningOptions($url, $resolvedIp),
        $this->redirectSafetyOptions($allowInternal),
      ),
    );
  }

  /**
   * Builds the absolute URL the remote system posts its answer to.
   */
  private function callbackUrl(string $interruptId): string {
    return Url::fromRoute(
      "flowdrop_interrupt.api.callback",
      ["interrupt_id" => $interruptId],
      ["absolute" => TRUE],
    )->toString();
  }

  /**
   * Builds the interrupt context carried on the exception.
   *
   * @return array<string, mixed>
   *   The context array.
   */
  private function buildContext(string $url, string $interruptId): array {
    return [
      "target_url" => $url,
      "interrupt_id" => $interruptId,
      "workflow_id" => $this->executionContext?->getWorkflowId() ?? "",
      "pipeline_id" => $this->executionContext?->getPipelineId(),
    ];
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
          "title" => "Callback Target URL",
          "description" => "The endpoint to call. It receives callback_url, interrupt_id and payload, and is expected to POST its answer back to callback_url.",
        ],
        "payload" => [
          "type" => "object",
          "title" => "Payload",
          "description" => "Data to send to the external system.",
          "default" => [],
        ],
        "headers" => [
          "type" => "object",
          "title" => "Request Headers",
          "description" => "Extra headers for the outbound call (for example an API key).",
          "default" => [],
          "connectable" => FALSE,
        ],
        "expires_in" => [
          "type" => "integer",
          "title" => "Wait Timeout (seconds)",
          "description" => "How long to wait for the callback. If it never comes the interrupt expires and the run is cancelled — an unbounded wait is not offered.",
          "default" => self::DEFAULT_EXPIRES_IN,
          "minimum" => 1,
          "connectable" => FALSE,
        ],
        "timeout" => [
          "type" => "integer",
          "title" => "Request Timeout (seconds)",
          "description" => "How long to wait for the outbound call itself to be accepted. Unrelated to the callback wait.",
          "default" => self::DEFAULT_TIMEOUT,
          "connectable" => FALSE,
        ],
        "allow_internal_requests" => [
          "type" => "boolean",
          "title" => "Allow Internal Requests",
          "description" => "Permit calls to private or reserved IP ranges. Leave off unless the target really is on the internal network.",
          "default" => FALSE,
          "connectable" => FALSE,
        ],
        "__interrupt_id__" => [
          "type" => "string",
          "description" => "Internal: Interrupt ID for resume operations",
          "connectable" => FALSE,
          "configurable" => FALSE,
        ],
      ],
      "required" => ["url"],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "response" => [
          "type" => "object",
          "description" => "The body the external system posted back, unmodified",
        ],
        "interrupt_id" => [
          "type" => "string",
          "description" => "UUID of the interrupt that was resolved",
        ],
        "response_time" => [
          "type" => "integer",
          "description" => "Unix timestamp when the callback arrived",
        ],
      ],
    ];
  }

}
