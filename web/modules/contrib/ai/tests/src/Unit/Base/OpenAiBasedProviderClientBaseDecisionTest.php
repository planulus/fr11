<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Base;

use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Base\OpenAiBasedProviderClientBase;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\Exception\AiQuotaException;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\Exception\AiSetupFailureException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionInterface;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests the decision operation of OpenAiBasedProviderClientBase.
 *
 * The Decision provider contract covers the payload and answer mapping, see
 * \Drupal\Tests\ai\Kernel\OperationType\Decision\OpenAiBasedDecisionContractTest.
 * This covers the opt-in and the transport.
 *
 * @group ai
 * @coversDefaultClass \Drupal\ai\Base\OpenAiBasedProviderClientBase
 */
#[Group('ai')]
#[CoversMethod(OpenAiBasedProviderClientBase::class, 'decision')]
#[CoversMethod(OpenAiBasedProviderClientBase::class, 'getDecisionCapabilities')]
#[CoversMethod(OpenAiBasedProviderClientBase::class, 'sendDecisionRequest')]
#[CoversMethod(OpenAiBasedProviderClientBase::class, 'buildDecisionOutput')]
class OpenAiBasedProviderClientBaseDecisionTest extends TestCase {

  /**
   * The fake HTTP client the providers send their requests to.
   *
   * @var \Drupal\Tests\ai\Unit\Base\DecisionStubHttpClient
   */
  protected DecisionStubHttpClient $httpClient;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->httpClient = new DecisionStubHttpClient();
  }

  /**
   * Tests that a provider that does not opt in has no decision operation.
   *
   * @covers ::decision
   * @covers ::getDecisionCapabilities
   */
  #[Test]
  public function testDecisionIsOptIn(): void {
    $provider = $this->createProvider(DecisionOptOutStubProvider::class);

    $this->assertNotInstanceOf(DecisionInterface::class, $provider);
    $this->assertTrue($provider->isUsable('chat'));
    $this->assertFalse($provider->isUsable('decision'));
    try {
      $provider->getDecisionCapabilities('stub-model');
      $this->fail('A provider without decision models must not declare decision capabilities.');
    }
    catch (AiMissingFeatureException) {
    }
    try {
      $provider->decision($this->createInput(), 'stub-model');
      $this->fail('A provider without decision models must not make decisions.');
    }
    catch (AiMissingFeatureException) {
    }
    $this->assertSame([], $this->httpClient->requests);
  }

  /**
   * Tests the default capabilities of the models a provider lists.
   *
   * @covers ::getDecisionCapabilities
   */
  #[Test]
  public function testDefaultDecisionCapabilities(): void {
    $provider = $this->createProvider(DecisionOptInStubProvider::class);

    $this->assertInstanceOf(DecisionInterface::class, $provider);
    $this->assertTrue($provider->isUsable('decision'));
    $capabilities = $provider->getDecisionCapabilities('stub-model');
    $this->assertSame(255, $capabilities->maxChoiceOptions);
    $this->assertSame(10, $capabilities->maxScoreLevels);
    $this->assertSame(400, $capabilities->maxQuestions);
    $this->assertSame(2, $capabilities->minChoiceOptions);
    $this->assertNull($capabilities->maxFiles);

    $this->expectException(AiMissingFeatureException::class);
    $provider->getDecisionCapabilities('other-model');
  }

  /**
   * Tests the URL, headers and body of a decision request.
   *
   * @param string $endpoint
   *   The custom endpoint of the provider, or an empty string for none.
   * @param string $expected_url
   *   The expected request URL.
   *
   * @covers ::decision
   * @covers ::sendDecisionRequest
   */
  #[Test]
  #[DataProvider('providerEndpoints')]
  public function testDecisionRequest(string $endpoint, string $expected_url): void {
    $provider = $this->createProvider(DecisionOptInStubProvider::class, endpoint: $endpoint);
    $this->httpClient->responses[] = $this->jsonResponse($this->successBody());

    $provider->decision($this->createInput(), 'stub-model');

    $this->assertCount(1, $this->httpClient->requests);
    $request = $this->httpClient->requests[0];
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame($expected_url, (string) $request->getUri());
    $this->assertSame('Bearer secret', $request->getHeaderLine('Authorization'));
    $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
    $this->assertSame([
      'model' => 'stub-model',
      'input' => 'The text',
      'questions' => [
        ['type' => 'predicate', 'name' => 'ok', 'instructions' => 'Is it fine?'],
      ],
    ], json_decode((string) $request->getBody(), TRUE));
  }

  /**
   * Provides custom endpoints and the request URLs they lead to.
   *
   * @return array
   *   The test cases.
   */
  public static function providerEndpoints(): array {
    return [
      'default endpoint' => ['', 'https://api.openai.com/v1/decisions'],
      'endpoint without scheme' => ['example.com/v1/', 'https://example.com/v1/decisions'],
      'endpoint with scheme' => ['http://localhost:11434/v1', 'http://localhost:11434/v1/decisions'],
    ];
  }

  /**
   * Tests that a provider without authentication sends no API key.
   *
   * @covers ::sendDecisionRequest
   */
  #[Test]
  public function testProviderWithoutAuthenticationSendsNoApiKey(): void {
    $provider = $this->createProvider(DecisionOptInStubProvider::class, api_key: '', authentication: FALSE);
    $this->httpClient->responses[] = $this->jsonResponse($this->successBody());

    $provider->decision($this->createInput(), 'stub-model');

    $this->assertCount(1, $this->httpClient->requests);
    $this->assertFalse($this->httpClient->requests[0]->hasHeader('Authorization'));
  }

  /**
   * Tests that a missing API key fails before the request is sent.
   *
   * @covers ::sendDecisionRequest
   */
  #[Test]
  public function testMissingApiKeyFailsBeforeTheRequest(): void {
    $provider = $this->createProvider(DecisionOptInStubProvider::class, api_key: '');

    try {
      $provider->decision($this->createInput(), 'stub-model');
      $this->fail('A provider that needs an API key must not send a request without one.');
    }
    catch (AiSetupFailureException) {
    }
    $this->assertSame([], $this->httpClient->requests);
  }

  /**
   * Tests the exceptions that failed responses map to.
   *
   * @param int $status
   *   The HTTP status code.
   * @param string $body
   *   The response body.
   * @param class-string<\Throwable> $exception
   *   The expected exception class.
   *
   * @covers ::sendDecisionRequest
   */
  #[Test]
  #[DataProvider('providerFailedResponses')]
  public function testFailedResponses(int $status, string $body, string $exception): void {
    $provider = $this->createProvider(DecisionOptInStubProvider::class);
    $this->httpClient->responses[] = new Response($status, ['Content-Type' => 'application/json'], $body);

    $this->expectException($exception);
    $provider->decision($this->createInput(), 'stub-model');
  }

  /**
   * Provides failed responses and the exceptions they map to.
   *
   * @return array
   *   The test cases.
   */
  public static function providerFailedResponses(): array {
    return [
      'exhausted quota' => [
        429,
        '{"error":{"message":"No quota.","code":"insufficient_quota"}}',
        AiQuotaException::class,
      ],
      'rate limit' => [
        429,
        '{"error":{"message":"Slow down.","code":"rate_limit_exceeded"}}',
        AiRateLimitException::class,
      ],
      'bad request' => [400, '{"error":{"message":"Bad question."}}', AiBadRequestException::class],
      'server error' => [500, 'Internal error', AiResponseErrorException::class],
      'not a JSON object' => [200, 'Not JSON', AiBrokenOutputException::class],
      'missing answer' => [200, '{"model":"stub-model","answers":[]}', AiBrokenOutputException::class],
    ];
  }

  /**
   * Tests that a transport failure is wrapped in an AI exception.
   *
   * @covers ::sendDecisionRequest
   */
  #[Test]
  public function testTransportFailure(): void {
    $provider = $this->createProvider(DecisionOptInStubProvider::class);
    $failure = new class('Connection refused') extends \RuntimeException implements ClientExceptionInterface {};
    $this->httpClient->responses[] = $failure;

    try {
      $provider->decision($this->createInput(), 'stub-model');
      $this->fail('A transport failure must be reported.');
    }
    catch (AiResponseErrorException $e) {
      $this->assertSame($failure, $e->getPrevious());
    }
  }

  /**
   * Tests that the served model and the token usage reach the output.
   *
   * @covers ::buildDecisionOutput
   */
  #[Test]
  public function testModelAndTokenUsage(): void {
    $provider = $this->createProvider(DecisionOptInStubProvider::class);
    $this->httpClient->responses[] = $this->jsonResponse($this->successBody() + [
      'model' => 'stub-model-2026',
      'usage' => ['input_tokens' => 7, 'output_tokens' => 3],
    ]);
    $this->httpClient->responses[] = $this->jsonResponse($this->successBody());

    $output = $provider->decision($this->createInput(), 'stub-model');
    $this->assertSame('stub-model-2026', $output->getNormalized()->getModel());
    $this->assertSame(0.9, $output->getNormalized()->getNoul('ok')->getProbability());
    $usage = $output->getTokenUsage();
    $this->assertSame(7, $usage->input);
    $this->assertSame(3, $usage->output);
    // A missing total is derived from the input and output tokens.
    $this->assertSame(10, $usage->total);

    // Without a model or usage, the requested model is used and the usage is
    // unknown.
    $output = $provider->decision($this->createInput(), 'stub-model');
    $this->assertSame('stub-model', $output->getNormalized()->getModel());
    $usage = $output->getTokenUsage();
    $this->assertNull($usage->input);
    $this->assertNull($usage->output);
    $this->assertNull($usage->total);
  }

  /**
   * Creates a provider that sends its requests to the fake HTTP client.
   *
   * @param class-string<\Drupal\Tests\ai\Unit\Base\DecisionOptOutStubProvider> $class
   *   The provider class.
   * @param string $api_key
   *   The API key.
   * @param bool $authentication
   *   Whether the provider needs an API key.
   * @param string $endpoint
   *   The custom endpoint, or an empty string for none.
   *
   * @return \Drupal\Tests\ai\Unit\Base\DecisionOptOutStubProvider
   *   The provider.
   */
  protected function createProvider(string $class, string $api_key = 'secret', bool $authentication = TRUE, string $endpoint = ''): DecisionOptOutStubProvider {
    /** @var \Drupal\Tests\ai\Unit\Base\DecisionOptOutStubProvider $provider */
    $provider = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    $provider->requiresAuthentication = $authentication;
    (new \ReflectionProperty(AiProviderClientBase::class, 'pluginId'))->setValue($provider, 'decision_stub');
    (new \ReflectionProperty(AiProviderClientBase::class, 'httpClient'))->setValue($provider, $this->httpClient);
    (new \ReflectionProperty(OpenAiBasedProviderClientBase::class, 'apiKey'))->setValue($provider, $api_key);
    (new \ReflectionProperty(OpenAiBasedProviderClientBase::class, 'endpoint'))->setValue($provider, $endpoint);
    // A loaded SDK client, which the decision operation does not use.
    (new \ReflectionProperty(OpenAiBasedProviderClientBase::class, 'client'))->setValue($provider, new \stdClass());
    return $provider;
  }

  /**
   * Creates a decision input with one noul question.
   *
   * @return \Drupal\ai\OperationType\Decision\DecisionInput
   *   The decision input.
   */
  protected function createInput(): DecisionInput {
    return new DecisionInput('The text', ['ok' => new NoulQuestion('Is it fine?')]);
  }

  /**
   * Builds the body of a response that answers the input.
   *
   * @return array
   *   The response body.
   */
  protected function successBody(): array {
    return [
      'answers' => [
        ['name' => 'ok', 'type' => 'predicate', 'probability' => 0.9],
      ],
    ];
  }

  /**
   * Builds a JSON response.
   *
   * @param array $body
   *   The response body.
   *
   * @return \GuzzleHttp\Psr7\Response
   *   The response.
   */
  protected function jsonResponse(array $body): Response {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
  }

}

/**
 * Fixture: an OpenAI-based provider that does not opt in to decisions.
 */
// phpcs:disable Drupal.Classes.ClassFileName.NoMatch
class DecisionOptOutStubProvider extends OpenAiBasedProviderClientBase {

  /**
   * Whether the provider needs an API key.
   *
   * @var bool
   */
  public bool $requiresAuthentication = TRUE;

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['chat'];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function hasAuthentication(): bool {
    return $this->requiresAuthentication;
  }

}

/**
 * Fixture: an OpenAI-based provider that opts in to decisions.
 */
final class DecisionOptInStubProvider extends DecisionOptOutStubProvider implements DecisionInterface {

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['chat', 'decision'];
  }

  /**
   * {@inheritdoc}
   */
  protected function getDecisionModelIds(): array {
    return ['stub-model'];
  }

}

/**
 * Fixture: a PSR-18 client that records requests and returns queued results.
 */
final class DecisionStubHttpClient implements ClientInterface {

  /**
   * The requests sent so far.
   *
   * @var \Psr\Http\Message\RequestInterface[]
   */
  public array $requests = [];

  /**
   * The queued responses, or exceptions to throw instead.
   *
   * @var array<\Psr\Http\Message\ResponseInterface|\Psr\Http\Client\ClientExceptionInterface>
   */
  public array $responses = [];

  /**
   * {@inheritdoc}
   */
  public function sendRequest(RequestInterface $request): ResponseInterface {
    $this->requests[] = $request;
    $response = array_shift($this->responses);
    if ($response instanceof ClientExceptionInterface) {
      throw $response;
    }
    if (!$response instanceof ResponseInterface) {
      throw new \LogicException('Unexpected request without a queued response.');
    }
    return $response;
  }

}

// phpcs:enable Drupal.Classes.ClassFileName.NoMatch
