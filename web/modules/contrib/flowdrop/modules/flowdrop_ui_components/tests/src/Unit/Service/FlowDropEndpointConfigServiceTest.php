<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Unit\Service;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\flowdrop_ui_components\Service\FlowDropEndpointConfigService;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the endpoint configuration handed to the JS library.
 *
 * These assertions exist because the library merges endpoint groups ONE level
 * deep — `{...defaults.endpoints, ...ours.endpoints}` — so any group this
 * service declares replaces the library's same-named group wholesale. A group
 * that is missing a key does not inherit that key from the library default;
 * the key simply disappears, the client's presence check fails, and the
 * feature goes silently unavailable with no error anywhere. That is exactly
 * how `workflows.run` and `playground.resetSession` were lost.
 *
 * @group flowdrop_ui_components
 */
#[Group('flowdrop_ui_components')]
#[CoversClass(FlowDropEndpointConfigService::class)]
class FlowDropEndpointConfigServiceTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The service under test.
   */
  protected FlowDropEndpointConfigService $service;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->service = $this->createService(TRUE);
  }

  /**
   * Builds the service against a site with or without flowdrop_chat.
   *
   * The flowdrop_session module decides the `sessions` group the same way.
   */
  private function createService(bool $chat_installed, bool $session_installed = TRUE): FlowDropEndpointConfigService {
    $csrf = $this->prophesize(CsrfTokenGenerator::class);
    $csrf->get('rest')->willReturn('test-csrf-token');
    $modules = $this->prophesize(ModuleHandlerInterface::class);
    $modules->moduleExists('flowdrop_chat')->willReturn($chat_installed);
    $modules->moduleExists('flowdrop_session')->willReturn($session_installed);
    return new FlowDropEndpointConfigService($csrf->reveal(), $modules->reveal());
  }

  /**
   * The chat group is complete when flowdrop_chat is installed.
   *
   * The AI Assistant needs all four doors; tools mode in particular checks
   * for `toolResults` and silently falls back to the text mode without it.
   */
  public function testChatGroupIsCompleteWithChatModule(): void {
    $config = $this->service->generateEndpointConfig('/api/flowdrop');

    $this->assertSame([
      'sendMessage' => '/workflows/{id}/chat/messages',
      'getHistory' => '/workflows/{id}/chat/messages',
      'clearHistory' => '/workflows/{id}/chat/messages',
      'toolResults' => '/workflows/{id}/chat/turns/{turnId}/tool-results',
    ], $config['endpoints']['chat']);
  }

  /**
   * The chat group is omitted without flowdrop_chat.
   *
   * The library offers the AI Assistant tab on the presence of this group, so
   * omitting it is what hides the tab — and what stops every send from
   * hitting routes that do not exist.
   */
  public function testChatGroupOmittedWithoutChatModule(): void {
    $config = $this->createService(FALSE)->generateEndpointConfig('/api/flowdrop');

    $this->assertArrayNotHasKey('chat', $config['endpoints']);
  }

  /**
   * The signal group hangs off the API base and carries no base of its own.
   *
   * The signal routes moved under `/api/flowdrop/pipeline/{id}/…` (API-8), so
   * the group is relative to `baseUrl` like every other one. It must NOT
   * declare `baseUrl`: the library's default group carries
   * `baseUrl: '/flowdrop/api'` for the deprecated paths, and since this group
   * replaces that one wholesale, omitting the key is what makes the client
   * use the config's own base.
   */
  public function testSignalGroupHangsOffTheApiBase(): void {
    $config = $this->service->generateAbsoluteEndpointConfig('https://example.com/subdir/');

    $this->assertSame('https://example.com/subdir/api/flowdrop', $config['baseUrl']);
    $this->assertSame([
      'pause' => '/pipeline/{pipelineId}/pause',
      'resume' => '/pipeline/{pipelineId}/resume',
      'cancel' => '/pipeline/{pipelineId}/cancel',
    ], $config['endpoints']['signals']);
  }

  /**
   * The signal group is declared even without an absolute root.
   *
   * It no longer needs one: the paths are relative to the API base.
   */
  public function testSignalGroupDeclaredWithoutAbsoluteRoot(): void {
    $config = $this->service->generateEndpointConfig('/api/flowdrop');

    $this->assertArrayHasKey('signals', $config['endpoints']);
    $this->assertArrayNotHasKey('baseUrl', $config['endpoints']['signals']);
  }

  /**
   * The run key is present, gating the client's RUN button and `/run`.
   *
   * The client enables launching only when this key exists
   * (`workflowLaunchService.isSupported()`), so omitting it disables the
   * feature rather than erroring.
   */
  public function testWorkflowsGroupDeclaresRun(): void {
    $config = $this->service->generateAbsoluteEndpointConfig('https://example.com');

    $this->assertSame(
      '/workflow/{workflowId}/run',
      $config['endpoints']['workflows']['run'],
    );
  }

  /**
   * The playground group is complete, including `resetSession`.
   *
   * Group replacement means every key the client may ask for has to be here.
   */
  public function testPlaygroundGroupIsComplete(): void {
    $config = $this->service->generateAbsoluteEndpointConfig('https://example.com');

    $this->assertSame(
      [
        'listSessions',
        'createSession',
        'getSession',
        'deleteSession',
        'getMessages',
        'sendMessage',
        'stopExecution',
        'resetSession',
      ],
      array_keys($config['endpoints']['playground']),
    );
    $this->assertSame(
      '/playground/sessions/{sessionId}/reset',
      $config['endpoints']['playground']['resetSession'],
    );
  }

  /**
   * The sessions group carries the library's `sessionsEndpoints`, exactly.
   *
   * The library reads every per-session call from this group once it is
   * present, so a key missing here is a capability the client loses, and a
   * path differing from the library's own `sessionsEndpoints` is a client
   * calling a route this server does not serve.
   */
  public function testSessionsGroupMatchesTheLibrary(): void {
    $config = $this->service->generateAbsoluteEndpointConfig('https://example.com');

    $this->assertSame([
      'get' => '/sessions/{sessionId}',
      'delete' => '/sessions/{sessionId}',
      'messages' => '/sessions/{sessionId}/messages',
      'turn' => '/sessions/{sessionId}/turn',
      'stop' => '/sessions/{sessionId}/stop',
      'reset' => '/sessions/{sessionId}/reset',
      'runs' => '/sessions/{sessionId}/runs',
    ], $config['endpoints']['sessions']);
  }

  /**
   * Without flowdrop_session there is no sessions group to opt into.
   */
  public function testSessionsGroupOmittedWithoutSessionModule(): void {
    $config = $this->createService(TRUE, FALSE)->generateAbsoluteEndpointConfig('https://example.com');

    $this->assertArrayNotHasKey('sessions', $config['endpoints']);
  }

  /**
   * Placeholders match the tokens the client actually substitutes.
   *
   * The client replaces `{pipelineId}`, `{workflowId}` and `{sessionId}`. A
   * differently-spelled placeholder is not substituted and is sent literally,
   * producing a 404 that looks like a routing bug rather than a config typo.
   */
  public function testPlaceholderTokensMatchClientSubstitutions(): void {
    $endpoints = $this->service->generateAbsoluteEndpointConfig('https://example.com')['endpoints'];

    foreach ($endpoints['signals'] as $path) {
      $this->assertStringContainsString('{pipelineId}', $path);
    }
    $this->assertStringContainsString('{workflowId}', $endpoints['workflows']['run']);
    $this->assertStringContainsString('{sessionId}', $endpoints['playground']['resetSession']);
  }

}
