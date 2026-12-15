<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ui_components\Service;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Service for generating FlowDrop endpoint configuration.
 *
 * Provides a standardized way to generate API endpoint configurations
 * for the FlowDrop workflow editor and related UI components.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class FlowDropEndpointConfigService {

  /**
   * Constructs a FlowDropEndpointConfigService.
   *
   * @param \Drupal\Core\Access\CsrfTokenGenerator $csrfTokenGenerator
   *   The CSRF token generator service.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler, to tell whether flowdrop_chat is installed.
   */
  public function __construct(
    protected readonly CsrfTokenGenerator $csrfTokenGenerator,
    protected readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Generate endpoint configuration from a site root URL.
   *
   * Appends the FlowDrop API path to the provided site URL and delegates to
   * generateEndpointConfig(). Use this in controllers that obtain the site
   * root via Url::fromRoute('<front>') with absolute = TRUE.
   *
   * @param string $site_url
   *   The absolute site root URL (e.g. 'https://example.com/'). A trailing
   *   slash is stripped before the API path is appended.
   *
   * @return array{
   *   baseUrl: string,
   *   endpoints: array<string, array<string, string>>,
   *   timeout: int,
   *   retry: array{enabled: bool, maxAttempts: int, delay: int,
   *     backoff: string},
   *   auth: array{type: string, headers: array<string, string>},
   *   }
   *   See generateEndpointConfig().
   */
  public function generateAbsoluteEndpointConfig(string $site_url): array {
    $root = rtrim($site_url, '/');
    return $this->generateEndpointConfig($root . '/api/flowdrop');
  }

  /**
   * Generate the default endpoint configuration for FlowDrop.
   *
   * Every group here REPLACES the JS library's same-named default group
   * wholesale — `mountPlayground()` merges one level deep
   * (`{...defaults.endpoints, ...ours.endpoints}`), not recursively. A group
   * declared here must therefore be *complete*: omitting a key does not fall
   * back to the library's value for that key, it removes the key. Adding a
   * partial group is how `workflows.run` and `playground.resetSession` were
   * previously lost.
   *
   * @param string $base_url
   *   The base URL for the API endpoints
   *   (e.g. 'https://example.com/api/flowdrop').
   *
   * @return array{
   *   baseUrl: string,
   *   endpoints: array<string, array<string, string>>,
   *   timeout: int,
   *   retry: array{enabled: bool, maxAttempts: int, delay: int,
   *     backoff: string},
   *   auth: array{type: string, headers: array<string, string>},
   *   }
   *   The endpoint configuration array containing:
   *   - baseUrl: The base URL for API calls.
   *   - endpoints: Nested array of endpoint paths by category.
   *   - timeout: Request timeout in milliseconds.
   *   - retry: Retry configuration settings.
   *   - auth: Authentication configuration with CSRF token.
   */
  public function generateEndpointConfig(string $base_url): array {
    $config = [
      'baseUrl' => $base_url,
      'endpoints' => [
        'nodes' => [
          'list' => '/nodes',
          'get' => '/nodes/{id}',
          'byCategory' => '/nodes?category={category}',
          'metadata' => '/nodes/{id}/metadata',
        ],
        'workflows' => [
          'list' => '/workflows',
          'get' => '/workflows/{id}',
          'create' => '/workflows',
          'update' => '/workflows/{id}',
          'delete' => '/workflows/{id}',
          'validate' => '/workflows/validate',
          'export' => '/workflows/{id}/export',
          'import' => '/workflows/import',
          // Launch a run with schema-resolved inputs and no fabricated chat
          // turn (flowdrop_workflow_executor.api.workflow.run). The singular
          // `workflow` is this API's spelling, not a typo. Gates the client's
          // RUN button and `/run` command via
          // workflowLaunchService.isSupported().
          'run' => '/workflow/{workflowId}/run',
          // Doctor on the editor's draft: problems on the canvas, remedies
          // returned as editor operations (flowdrop_workflow doctor API).
          'diagnose' => '/workflow/{id}/diagnose',
          'remedy' => '/workflow/{id}/remedy',
        ],
        'executions' => [
          'execute' => '/workflows/{id}/execute',
          'status' => '/executions/{id}',
          'cancel' => '/executions/{id}/cancel',
          'logs' => '/executions/{id}/logs',
          'history' => '/executions',
        ],
        'pipelines' => [
          'list' => '/workflow/{workflow_id}/pipelines',
          'get' => '/pipeline/{id}',
          'create' => '/pipeline',
          'update' => '/pipeline/{id}',
          'delete' => '/pipeline/{id}',
          'status' => '/pipeline/{id}/status',
          'logs' => '/pipeline/{id}/logs',
          'execute' => '/pipeline/{id}/execute',
          'stop' => '/pipeline/{id}/stop',
          // Runs list in Test mode (fdnpm 2.12+).
          'rerun' => '/pipeline/{id}/rerun',
          'cancel' => '/pipeline/{id}/cancel',
        ],
        // Canonical, COMPLETE playground group — see the group-replacement
        // note on this method. PlaygroundController overrides individual keys
        // on top of this (it pins listSessions to a single session); it must
        // not restate the whole group, or every key added here goes missing
        // there.
        'playground' => [
          'listSessions' => '/workflows/{id}/playground/sessions',
          'createSession' => '/workflows/{id}/playground/sessions',
          'getSession' => '/playground/sessions/{sessionId}',
          'deleteSession' => '/playground/sessions/{sessionId}',
          'getMessages' => '/playground/sessions/{sessionId}/messages',
          'sendMessage' => '/playground/sessions/{sessionId}/messages',
          'stopExecution' => '/playground/sessions/{sessionId}/stop',
          'resetSession' => '/playground/sessions/{sessionId}/reset',
        ],
        'templates' => [
          'list' => '/templates',
          'get' => '/templates/{id}',
          'create' => '/templates',
          'update' => '/templates/{id}',
          'delete' => '/templates/{id}',
        ],
        'users' => [
          'profile' => '/users/profile',
          'preferences' => '/users/preferences',
        ],
        'system' => [
          'health' => '/system/health',
          'config' => '/system/config',
          'version' => '/system/version',
        ],
      ],
      'timeout' => 30000,
      'retry' => [
        'enabled' => TRUE,
        'maxAttempts' => 3,
        'delay' => 1000,
        'backoff' => 'exponential',
      ],
      'auth' => [
        'type' => 'custom',
        'headers' => [
          'X-CSRF-Token' => $this->csrfTokenGenerator->get('rest'),
        ],
      ],
    ];

    // One session's own HTTP surface, served by flowdrop_session under
    // /sessions/{uuid} (#3592465). The library reads every per-session call
    // from this group once it is present and the matching `playground` keys
    // no longer (listing and creating stay on `playground`); a library that
    // predates the group ignores it and keeps calling the Playground paths,
    // which stay as deprecated aliases until 3.0. Keys and paths are the
    // library's exported `sessionsEndpoints`.
    if ($this->moduleHandler->moduleExists('flowdrop_session')) {
      $config['endpoints']['sessions'] = [
        'get' => '/sessions/{sessionId}',
        'delete' => '/sessions/{sessionId}',
        'messages' => '/sessions/{sessionId}/messages',
        'turn' => '/sessions/{sessionId}/turn',
        'stop' => '/sessions/{sessionId}/stop',
        'reset' => '/sessions/{sessionId}/reset',
        'runs' => '/sessions/{sessionId}/runs',
      ];
    }

    // The AI Assistant's doors, served by flowdrop_chat's ChatApiController.
    // Declared only when that module is installed. Because of the one-level
    // merge described in the test, an absent group here does NOT remove the
    // library preset's own `chat` group — so hiding the tab is not left to
    // the library: editor.js reads this config before the merge and turns the
    // assistant feature off when the group is missing. Omitting it here is
    // still what keeps the truth in one place, and what stops a host that
    // reads the config directly from calling routes that do not exist.
    if ($this->moduleHandler->moduleExists('flowdrop_chat')) {
      $config['endpoints']['chat'] = [
        'sendMessage' => '/workflows/{id}/chat/messages',
        'getHistory' => '/workflows/{id}/chat/messages',
        'clearHistory' => '/workflows/{id}/chat/messages',
        'toolResults' => '/workflows/{id}/chat/turns/{turnId}/tool-results',
      ];
    }

    // Operator signals INTO a running pipeline (pause / resume / cancel),
    // served by flowdrop_interrupt's PipelineSignalController under the API
    // base like every other group. The group is declared without a `baseUrl`
    // key on purpose: it replaces the library's default group wholesale, and
    // that default carries `baseUrl: '/flowdrop/api'` for the deprecated
    // pre-move paths (still served as `.legacy` routes until 3.0). Leaving the
    // key out makes the client fall back to this config's own `baseUrl`.
    $config['endpoints']['signals'] = [
      'pause' => '/pipeline/{pipelineId}/pause',
      'resume' => '/pipeline/{pipelineId}/resume',
      'cancel' => '/pipeline/{pipelineId}/cancel',
    ];

    return $config;
  }

}
