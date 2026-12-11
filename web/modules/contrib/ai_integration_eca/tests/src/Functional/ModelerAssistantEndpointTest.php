<?php

namespace Drupal\Tests\ai_integration_eca\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\BrowserTestBase;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests the endpoint behind the AI assistant panel of the modeler.
 *
 * The endpoint accepts a prompt and a snapshot of the model, so the checks
 * that keep it from being abused are worth covering explicitly.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ModelerAssistantEndpointTest extends BrowserTestBase {

  /**
   * The path of the endpoint under test.
   */
  protected const PATH = '/ai-integration-eca/modeler-assistant/chat';

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_integration_eca',
    'eca',
    'file',
    'key',
    'modeler_api',
  ];

  /**
   * Tests that the endpoint is closed to users without the permission.
   */
  public function testAnonymousAccessIsDenied(): void {
    $this->drupalGet('<front>');

    $response = $this->post(['prompt' => 'What does this model do?'], NULL);

    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * Tests that an authenticated user without the permission is denied.
   */
  public function testPermissionIsRequired(): void {
    $this->drupalLogin($this->drupalCreateUser([]));

    $response = $this->post(['prompt' => 'What does this model do?'], $this->csrfToken());

    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * Tests that a request without the CSRF request header is denied.
   */
  public function testCsrfTokenIsRequired(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai modeler assistant']));

    $response = $this->post(['prompt' => 'What does this model do?'], NULL);

    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * Tests that an invalid CSRF request header is denied.
   */
  public function testInvalidCsrfTokenIsDenied(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai modeler assistant']));

    $response = $this->post(['prompt' => 'What does this model do?'], 'not-a-token');

    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * Tests that a request without a question is rejected.
   */
  public function testEmptyPromptIsRejected(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai modeler assistant']));

    $response = $this->post(['prompt' => '   '], $this->csrfToken());

    $this->assertSame(400, $response->getStatusCode());
  }

  /**
   * Tests the answer given when the site has no chat provider configured.
   *
   * This is the state of a site that installed the AI module but never picked
   * a provider, which must produce a message the user can act on rather than
   * an error page.
   */
  public function testMissingChatProviderIsReported(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai modeler assistant']));

    $response = $this->post([
      'prompt' => 'What does this model do?',
      'snapshot' => [
        'nodes' => [
          [
            'id' => 'n1',
            'data' => ['label' => 'Article is published', 'componentType' => 1],
          ],
        ],
      ],
    ], $this->csrfToken());

    $this->assertSame(503, $response->getStatusCode());
    $data = json_decode((string) $response->getBody(), TRUE);
    $this->assertStringContainsString('no default chat provider', $data['error']);
  }

  /**
   * Posts a payload to the endpoint.
   *
   * @param array $payload
   *   The payload to send.
   * @param string|null $csrfToken
   *   The CSRF token to send, or NULL to omit the header.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   The response.
   */
  protected function post(array $payload, ?string $csrfToken): ResponseInterface {
    $headers = ['Content-Type' => 'application/json'];
    if ($csrfToken !== NULL) {
      $headers['X-CSRF-Token'] = $csrfToken;
    }

    return $this->getHttpClient()->post($this->getAbsoluteUrl(self::PATH), [
      'headers' => $headers,
      'body' => json_encode($payload),
      'cookies' => $this->getSessionCookies(),
      'http_errors' => FALSE,
    ]);
  }

  /**
   * Reads the CSRF token of the current session.
   *
   * @return string
   *   The token.
   */
  protected function csrfToken(): string {
    $response = $this->getHttpClient()->get($this->getAbsoluteUrl('/session/token'), [
      'cookies' => $this->getSessionCookies(),
      'http_errors' => FALSE,
    ]);

    return (string) $response->getBody();
  }

}
