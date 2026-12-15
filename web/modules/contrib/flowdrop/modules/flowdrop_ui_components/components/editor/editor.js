/**
 * @file
 * FlowDrop Workflow Editor Integration for Drupal
 *
 * @description
 * Provides Drupal behavior for initializing and managing the FlowDrop workflow editor.
 * This script automatically mounts editor instances for elements with the
 * [data-flowdrop-editor] attribute.
 *
 * Requires the shared FlowDrop library (flowdrop_ui_components/flowdrop).
 *
 * @param {Function} once The "once" deduplication library.
 * @param {object} Drupal The Drupal API namespace.
 * @param {object} drupalSettings The Drupal settings object.
 */

((once, Drupal, drupalSettings) => {
  /**
   * What the Drupal admin theme (Gin) is set to, as a colour scheme.
   *
   * Gin publishes its `enable_darkmode` setting as `drupalSettings.gin
   * .darkmode`: '0' is light, '1' is dark and 'auto' follows the system.
   * Without Gin the host is light.
   *
   * @return {'light'|'dark'|'auto'} The host's colour scheme.
   */
  function resolveHostColorScheme() {
    const setting = drupalSettings.gin?.darkmode;
    if (setting === undefined || setting === null) {
      return 'light';
    }
    switch (String(setting)) {
      case '1':
        return 'dark';
      case 'auto':
        return 'auto';
      default:
        return 'light';
    }
  }

  /**
   * Initialize the workflow editor in the given container
   *
   * @param {HTMLElement} editorContainer - The container element for the editor
   */
  function initializeEditor(editorContainer) {
    if (editorContainer.dataset.flowdropInitialized === 'true') {
      return;
    }

    // Apply FlowDrop theme (light/dark/auto) to document so design-tokens
    // [data-theme="dark"] rules apply. Uses initializeSettings() which
    // internally calls initializeTheme() (initializeTheme is tree-shaken
    // from the bundle exports but initializeSettings is available).
    // Do NOT pass `defaults` — that path deep-merges over the user's
    // persisted preference and writes it back, clobbering their choice.
    if (
      typeof window.FlowDrop !== 'undefined' &&
      typeof window.FlowDrop.initializeSettings === 'function'
    ) {
      window.FlowDrop.initializeSettings();
    }

    // Check if shared FlowDrop library is available
    if (typeof window.FlowDrop === 'undefined') {
      showError(
        editorContainer,
        'FlowDrop Library Not Available',
        'The FlowDrop library could not be loaded. Please ensure flowdrop_ui_components module is enabled.',
      );
      return;
    }

    if (typeof window.FlowDrop.mountFlowDropApp !== 'function') {
      showError(
        editorContainer,
        'Editor mount function not available',
        'The mountFlowDropApp function is not available in the FlowDrop library.',
      );
      return;
    }

    // Parse workflow data
    const workflow =
      parseJsonData(editorContainer.dataset.workflow) ||
      drupalSettings.flowdrop?.workflow;

    // Parse endpoint configuration
    let endpointConfig =
      parseJsonData(editorContainer.dataset.endpointConfig) ||
      drupalSettings.flowdrop?.endpointConfig;

    if (!endpointConfig) {
      const baseUrl = drupalSettings.flowdrop?.apiBaseUrl || '/api/flowdrop';
      endpointConfig = createDefaultEndpointConfig(baseUrl);
    }

    // Prepare initial workflow data
    const initialWorkflow = workflow
      ? {
          id: workflow.id,
          name: workflow.label || workflow.name || 'Untitled Workflow',
          description: workflow.description || '',
          nodes: workflow.nodes || [],
          edges: workflow.edges || [],
          metadata: {
            ...(workflow.metadata || {}),
            schemaVersion: '1.0.0',
            created: workflow.created,
            changed: workflow.changed,
          },
          // The declared public contract. This assembly is an explicit key
          // list, so the key must be named here or the panel starts empty
          // and the next save wipes the stored manifest.
          ...(workflow.interface !== undefined && {
            interface: workflow.interface,
          }),
          // The Playground settings (chat binding). Same rule: without it
          // the editor has no Playground tab and a save sends no
          // `playground` key, so the stored binding is never edited.
          ...(workflow.playground !== undefined && {
            playground: workflow.playground,
          }),
          // What the server says the current user may do with this
          // workflow (`can.save`/`can.run`), and which revision was
          // loaded (`revision`, the `changed` stamp). The WebMCP tools
          // read `can` to preempt an unauthorized save/run, and `save`
          // sends `revision` back so a stale write is refused instead of
          // silently winning.
          ...(workflow.can !== undefined && { can: workflow.can }),
          ...(workflow.revision !== undefined && {
            revision: workflow.revision,
          }),
        }
      : {
          id: `workflow_${Date.now()}`,
          name: 'New Workflow',
          description: 'A new FlowDrop workflow',
          nodes: [],
          edges: [],
          metadata: {
            schemaVersion: '1.0.0',
            created: new Date().toISOString(),
            changed: new Date().toISOString(),
          },
        };

    // Parse UI configuration
    const showNavbar = editorContainer.dataset.showNavbar !== 'false';
    const navbarTitle =
      editorContainer.dataset.navbarTitle || initialWorkflow.name;
    const navbarTasks =
      parseJsonData(editorContainer.dataset.navbarTasks) || [];
    const navbarMenuActions =
      parseJsonData(editorContainer.dataset.navbarActions) || [];
    const showSaveButton = editorContainer.dataset.showSaveButton !== 'false';
    const enableKeyboardShortcuts =
      editorContainer.dataset.enableKeyboardShortcuts !== 'false';
    const uiConfig = parseUiConfig(editorContainer.dataset.uiConfig);
    // `test` opens the editor in Test mode; anything else is Edit mode.
    const editorMode =
      editorContainer.dataset.editorMode === 'test' ? 'test' : undefined;

    // Build navbar actions
    const navbarActions = [];

    if (showSaveButton) {
      navbarActions.push({
        label: 'Save',
        href: '#',
        variant: 'primary',
        icon: 'mdi:floppy-disk',
        onclick() {
          handleSave(editorContainer);
        },
      });
    }

    // Workflow settings has its own Workflow button in the library's navbar
    // (fdnpm 2.12), so it is no longer added to the Save menu here.

    // Local-task-derived links (Playground and any contrib-provided tabs).
    navbarTasks.forEach((task) => {
      if (task && task.label && task.href) {
        navbarActions.push({
          label: task.label,
          href: task.href,
          variant: 'secondary',
          group: 'Tasks',
        });
      }
    });

    // Local-action-derived links (Dashboard, Back and any contrib-provided
    // actions) are navigation: the library lists them under the wordmark,
    // not in the Save menu.
    navbarMenuActions.forEach((action) => {
      if (action && action.label && action.href) {
        navbarActions.push({
          label: action.label,
          href: action.href,
          variant: 'outline',
          navigation: true,
        });
      }
    });

    // Clear loading state
    const loadingElement = editorContainer.querySelector('.fd-editor__loading');
    if (loadingElement) {
      loadingElement.style.display = 'none';
    }

    // Mount the editor
    mountEditor(editorContainer, {
      workflow: initialWorkflow,
      endpointConfig,
      showNavbar,
      navbarTitle,
      navbarActions,
      enableKeyboardShortcuts,
      uiConfig,
      editorMode,
    });
  }

  /**
   * Parse JSON data from a string, returning null on failure
   *
   * @param {string} jsonString - JSON string to parse
   * @return {object|null} Parsed object or null
   */
  function parseJsonData(jsonString) {
    if (!jsonString) return null;
    try {
      return JSON.parse(jsonString);
    } catch (error) {
      return null;
    }
  }

  /**
   * Build a FlowDrop AuthProvider from the Drupal-supplied endpoint config.
   *
   * FlowDrop 2.0 no longer reads `endpointConfig.auth`; authentication is a
   * pluggable AuthProvider passed at mount time (defaulting to no auth). The
   * Drupal endpoint config service still ships the CSRF header in
   * `endpointConfig.auth.headers` — translate it into a provider so write
   * requests (PUT/POST/DELETE) carry the `X-CSRF-Token` Drupal requires.
   *
   * The provider only needs `getAuthHeaders()`; `isAuthenticated()` was
   * removed from the AuthProvider interface in a later 2.0 build, and request
   * auth is driven entirely by the headers (plus optional 401/403 hooks).
   *
   * @param {object} endpointConfig - The endpoint configuration.
   * @return {object|undefined} An AuthProvider, or undefined when no headers.
   */
  function buildAuthProvider(endpointConfig) {
    const headers = endpointConfig?.auth?.headers;
    if (!headers || Object.keys(headers).length === 0) {
      return undefined;
    }
    return {
      getAuthHeaders: async () => headers,
    };
  }

  /**
   * A client-side placeholder workflow id (never saved to the server).
   *
   * Matches the `workflow_${Date.now()}` id `initializeEditor()` mints for a
   * brand-new, unsaved workflow. `onRun` cannot launch a run against an id
   * the server has never seen.
   *
   * @type {RegExp}
   */
  const PLACEHOLDER_WORKFLOW_ID = /^workflow_\d+$/;

  /**
   * Classifies an HTTP status into a WebMCP envelope failure code.
   *
   * @param {number} status - The HTTP status code.
   * @return {'FORBIDDEN'|'NOT_FOUND'|'INVALID'|'UNAVAILABLE'} The code.
   */
  function classifyHttpStatus(status) {
    if (status === 401 || status === 403) return 'FORBIDDEN';
    if (status === 404) return 'NOT_FOUND';
    if (status === 400 || status === 422) return 'INVALID';
    return 'UNAVAILABLE';
  }

  /**
   * Builds the failure-arm message for an INVALID/UNAVAILABLE response,
   * joining the server's `error` with any `details[].message` entries.
   *
   * @param {object} body - The decoded server error envelope.
   * @param {string} fallback - The message to use when the body has none.
   * @return {string} The composed message.
   */
  function composeErrorMessage(body, fallback) {
    const parts = [];
    if (body && typeof body.error === 'string' && body.error) {
      parts.push(body.error);
    }
    if (body && Array.isArray(body.details)) {
      body.details.forEach((detail) => {
        if (detail && typeof detail.message === 'string' && detail.message) {
          parts.push(detail.message);
        }
      });
    }
    return parts.length > 0 ? parts.join(' ') : fallback;
  }

  /**
   * Install the vendored `@jason.today/webmcp` widget as
   * `document.modelContext` when the site enabled the bridge (`webmcp.bridge`
   * in the UI config, off by default) and the browser has no native runtime.
   *
   * The widget script is attached by the page controller through the
   * `flowdrop_ui_components/webmcp-bridge` library, so by the time behaviors
   * run its top-level `class WebMCP` (a global lexical binding, shared by
   * classic scripts) is defined. Failures are logged and never block the
   * editor.
   *
   * @param {{tools?: boolean, bridge?: boolean}|undefined} webmcpConfig - The
   *   `webmcp` block of the UI config.
   */
  function maybeInstallWebMCPBridge(webmcpConfig) {
    if (webmcpConfig?.tools === false || webmcpConfig?.bridge !== true) {
      return;
    }
    if (document.modelContext || navigator.modelContext) {
      return;
    }
    if (typeof window.FlowDrop.installBridgedModelContext !== 'function') {
      // eslint-disable-next-line no-console
      console.warn(
        '[flowdrop] WebMCP bridge enabled but the library has no installBridgedModelContext',
      );
      return;
    }
    /* global WebMCP */
    if (typeof WebMCP !== 'function') {
      // eslint-disable-next-line no-console
      console.warn(
        '[flowdrop] WebMCP bridge enabled but the flowdrop_ui_components/webmcp-bridge library is not attached',
      );
      return;
    }
    try {
      window.FlowDrop.installBridgedModelContext(new WebMCP());
    } catch (error) {
      // eslint-disable-next-line no-console
      console.warn('[flowdrop] WebMCP bridge not installed:', error);
    }
  }

  /**
   * Builds the `onRun` WebMCP host hook: launches a run of the workflow
   * being edited over the same launcher endpoint the Playground uses.
   *
   * @param {object} endpointConfig - The endpoint configuration.
   * @param {string} workflowId - The workflow id being edited.
   * @return {Function} `async (inputs) => Envelope<{runId, status, queued}>`.
   */
  function buildOnRun(endpointConfig, workflowId) {
    return async function onRun(inputs) {
      if (!workflowId || PLACEHOLDER_WORKFLOW_ID.test(workflowId)) {
        return {
          ok: false,
          code: 'UNAVAILABLE',
          message: 'Save the workflow before running it',
        };
      }

      const baseUrl = endpointConfig?.baseUrl || '/api/flowdrop';
      const csrfHeaders = endpointConfig?.auth?.headers || {};

      let response;
      try {
        response = await fetch(`${baseUrl}/workflow/${workflowId}/run`, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...csrfHeaders,
          },
          body: JSON.stringify({ inputs: inputs ?? {} }),
        });
      } catch (error) {
        return {
          ok: false,
          code: 'UNAVAILABLE',
          message: `Could not reach the server: ${error.message}`,
        };
      }

      let body;
      try {
        body = await response.json();
      } catch (error) {
        body = null;
      }

      if (response.status === 202 && body?.success) {
        return {
          ok: true,
          data: {
            runId: String(body.data.pipelineId),
            status: body.data.status,
            queued: body.data.queued,
          },
          message: 'Run started',
        };
      }

      return {
        ok: false,
        code: classifyHttpStatus(response.status),
        message: composeErrorMessage(body, 'Could not start the run'),
      };
    };
  }

  /**
   * Best-effort fetch of a pending interrupt's human-facing detail.
   *
   * @param {string} baseUrl - The API base URL.
   * @param {string} interruptId - The interrupt id.
   * @return {Promise<{nodeId?: string, message?: string}>} The extra detail,
   *   or {} when the fetch fails — the caller still has the id/type.
   */
  async function fetchInterruptDetail(baseUrl, interruptId) {
    try {
      const response = await fetch(`${baseUrl}/interrupts/${interruptId}`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const body = await response.json();
      if (!response.ok || !body?.success) {
        return {};
      }
      const detail = {};
      if (typeof body.data.nodeId === 'string')
        detail.nodeId = body.data.nodeId;
      if (typeof body.data.message === 'string') {
        detail.message = body.data.message;
      }
      return detail;
    } catch (error) {
      return {};
    }
  }

  /**
   * Best-effort lookup of a paused run's pending interrupt when the pipeline
   * does not name one.
   *
   * The status endpoint's `pendingInterrupt` is stamped only by the Playground
   * path; a run started through the launcher pauses with it NULL, so the
   * pipeline's own interrupt list is the source of truth there. Returns the
   * first pending interrupt as the `pending` block, or null when there is none
   * or the fetch fails.
   *
   * @param {string} baseUrl - The API base URL.
   * @param {string} runId - The pipeline id.
   * @return {Promise<{interruptId: string, type?: string, nodeId?: string, message?: string}|null>}
   *   The pending block, or null.
   */
  async function findPendingInterrupt(baseUrl, runId) {
    try {
      const response = await fetch(`${baseUrl}/pipelines/${runId}/interrupts`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const body = await response.json();
      if (!response.ok || !body?.success || !Array.isArray(body.data)) {
        return null;
      }
      const pending = body.data.find((i) => i && i.status === 'pending');
      if (!pending || typeof pending.id !== 'string') {
        return null;
      }
      const block = { interruptId: pending.id };
      if (typeof pending.type === 'string') block.type = pending.type;
      if (typeof pending.nodeId === 'string') block.nodeId = pending.nodeId;
      if (typeof pending.message === 'string') block.message = pending.message;
      return block;
    } catch (error) {
      return null;
    }
  }

  /**
   * Best-effort fetch of a finished run's outputs and per-node statuses.
   *
   * @param {string} baseUrl - The API base URL.
   * @param {string} runId - The pipeline id.
   * @return {Promise<{outputs?: unknown, nodeStatuses?: unknown}>} The extra
   *   detail, or {} when the fetch fails.
   */
  async function fetchPipelineOutputs(baseUrl, runId) {
    try {
      const response = await fetch(`${baseUrl}/pipeline/${runId}`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const body = await response.json();
      if (!response.ok || !body?.success) {
        return {};
      }
      const detail = {};
      if (body.data.execution_data?.output !== undefined) {
        detail.outputs = body.data.execution_data.output;
      }
      if (body.data.node_statuses !== undefined) {
        detail.nodeStatuses = body.data.node_statuses;
      }
      return detail;
    } catch (error) {
      return {};
    }
  }

  /**
   * Builds the `onRunStatus` WebMCP host hook: polls a run's status over the
   * same endpoint the Playground uses, enriching a paused run with the
   * pending interrupt's detail and a finished run with its outputs.
   *
   * @param {object} endpointConfig - The endpoint configuration.
   * @return {Function} `async (runId) => Envelope<RunStatus>`.
   */
  function buildOnRunStatus(endpointConfig) {
    return async function onRunStatus(runId) {
      const baseUrl = endpointConfig?.baseUrl || '/api/flowdrop';

      let response;
      try {
        response = await fetch(`${baseUrl}/pipeline/${runId}/status`, {
          method: 'GET',
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
        });
      } catch (error) {
        return {
          ok: false,
          code: 'UNAVAILABLE',
          message: `Could not reach the server: ${error.message}`,
        };
      }

      let body;
      try {
        body = await response.json();
      } catch (error) {
        body = null;
      }

      if (!response.ok || !body?.success) {
        return {
          ok: false,
          code: classifyHttpStatus(response.status),
          message: composeErrorMessage(body, 'Could not read the run status'),
        };
      }

      const status = body.data;
      const data = {
        runId: String(status.id),
        status: status.status,
        startedAt: status.createdAt,
        finishedAt: status.lastExecuted,
        pausedReason: status.pausedReason,
      };

      // Interrupts are for humans (D8): report the pause, never answer it.
      if (status.pendingInterrupt) {
        const detail = await fetchInterruptDetail(
          baseUrl,
          status.pendingInterrupt.id,
        );
        data.pending = {
          interruptId: status.pendingInterrupt.id,
          type: status.pendingInterrupt.type,
          ...detail,
        };
      } else if (status.status === 'paused' && !status.pausedReason) {
        // A launcher-started run pauses with no stamp on the pipeline; the
        // pipeline's interrupt list still knows which node is waiting.
        const pending = await findPendingInterrupt(baseUrl, runId);
        if (pending) {
          data.pending = pending;
        }
      }

      if (status.status === 'completed' || status.status === 'failed') {
        Object.assign(data, await fetchPipelineOutputs(baseUrl, runId));
      }

      return { ok: true, data };
    };
  }

  /**
   * Keep only the usable string fields of the `branding` wire value.
   *
   * @param {*} raw
   *   The `branding` member of the ui_config document.
   * @return {{logo?: string, name?: string, href?: string}|undefined}
   *   The branding for the `branding` mount option, or undefined when no
   *   logo or name is configured, so the library keeps its wordmark.
   */
  function parseBranding(raw) {
    if (!raw || typeof raw !== 'object') {
      return undefined;
    }
    const branding = {};
    ['logo', 'name', 'href'].forEach((key) => {
      if (typeof raw[key] === 'string' && raw[key] !== '') {
        branding[key] = raw[key];
      }
    });
    return branding.logo || branding.name ? branding : undefined;
  }

  /**
   * Parse the ui_config JSON blob from data-ui-config.
   *
   * @param {string|undefined} raw
   *   The raw data-ui-config attribute value, or undefined when unset.
   * @return {{defaults: object|undefined, exposed: string[]|undefined, drafts: object|undefined, webmcp: object|undefined, surfaces: object|undefined, branding: object|undefined}}
   *   The parsed defaults, exposed category names, draft policy, WebMCP
   *   policy and editor surfaces; keys are undefined when absent so callers
   *   can spread without overriding library defaults.
   */
  function parseUiConfig(raw) {
    const parsed = parseJsonData(raw);
    if (!parsed || typeof parsed !== 'object') {
      return {
        defaults: undefined,
        exposed: undefined,
        drafts: undefined,
        webmcp: undefined,
        surfaces: undefined,
        branding: undefined,
      };
    }
    const defaults =
      parsed.defaults && typeof parsed.defaults === 'object'
        ? parsed.defaults
        : undefined;
    const exposed = Array.isArray(parsed.exposed) ? parsed.exposed : undefined;
    const drafts =
      parsed.drafts && typeof parsed.drafts === 'object'
        ? parsed.drafts
        : undefined;
    const webmcp =
      parsed.webmcp && typeof parsed.webmcp === 'object'
        ? parsed.webmcp
        : undefined;
    const surfaces =
      parsed.surfaces && typeof parsed.surfaces === 'object'
        ? parsed.surfaces
        : undefined;
    const branding = parseBranding(parsed.branding);
    return { defaults, exposed, drafts, webmcp, surfaces, branding };
  }

  /**
   * Remove leftover FlowDrop drafts from localStorage.
   *
   * Earlier versions of this integration (and the 'local' backend) persist
   * drafts — full workflow JSON, including node config values — in
   * localStorage, where they outlive logout. When drafts are disabled or
   * session-scoped, sweep those legacy entries so they don't linger.
   */
  function sweepLocalStorageDrafts() {
    try {
      const stale = [];
      for (let i = 0; i < localStorage.length; i++) {
        const key = localStorage.key(i);
        if (key && key.startsWith('flowdrop:draft:')) {
          stale.push(key);
        }
      }
      stale.forEach((key) => localStorage.removeItem(key));
    } catch (error) {
      // Storage may be unavailable (privacy mode, disabled) — nothing to sweep.
    }
  }

  /**
   * Mount the FlowDrop editor component
   *
   * @param {HTMLElement} container - The container element
   * @param {object} options - Mount options
   */
  async function mountEditor(container, options) {
    // Set initialized flag immediately to prevent duplicate initialization
    container.dataset.flowdropInitialized = 'true';
    try {
      // Register all form field types (code/template/markdown editors).
      // These are lazy-loaded — the heavy chunks (CodeMirror, EasyMDE) are
      // fetched on demand when this runs.
      if (typeof window.FlowDrop.initializeAllFieldTypes === 'function') {
        await window.FlowDrop.initializeAllFieldTypes();
      }

      // An explicit empty `exposed` list means "hide the gear icon" — there
      // is nothing to configure. An undefined list means "no Drupal config",
      // and the library default (all categories) applies.
      const exposed = options.uiConfig?.exposed;
      const hideSettings = Array.isArray(exposed) && exposed.length === 0;

      // Draft policy from Drupal config. Defaults deliberately diverge from
      // the library ('local'): drafts contain the full workflow JSON
      // including node config values, and localStorage outlives logout — so
      // unless a site builder opts into 'local', drafts are tab-scoped.
      const drafts = options.uiConfig?.drafts || {};
      const autoSaveDraft = drafts.autoSave !== false;
      const drupalBase = drupalSettings.path?.baseUrl || '/';
      const draftStorage = drafts.storage === 'local' ? 'local' : 'session';
      if (draftStorage !== 'local' || !autoSaveDraft) {
        sweepLocalStorageDrafts();
      }

      // Site-wide WebMCP policy (UI settings form): `tools` off registers
      // nothing; `bridge` on relays the tools to a localhost MCP server the
      // user runs, for browsers without the origin trial. The bridge must be
      // in place before mount so the adapter detects it as the runtime.
      const webmcpConfig = options.uiConfig?.webmcp;
      const webmcpEnabled = webmcpConfig?.tools !== false;
      maybeInstallWebMCPBridge(webmcpConfig);

      // Editor surfaces (UI settings form): which tabs of the console / AI
      // Assistant group exist. The assistant also needs a backend: Drupal
      // declares the `chat` endpoint group only when flowdrop_chat is
      // installed, and this is the config *before* the library merges its own
      // preset over it (which carries a `chat` group of its own), so the
      // check has to happen here, not in the library.
      const surfaces = options.uiConfig?.surfaces || {};
      const consoleEnabled = surfaces.console !== false;
      const assistantEnabled =
        surfaces.assistant !== false &&
        options.endpointConfig?.endpoints?.chat !== undefined;

      const app = await window.FlowDrop.mountFlowDropApp(container, {
        workflow: options.workflow,
        endpointConfig: options.endpointConfig,
        authProvider: buildAuthProvider(options.endpointConfig),
        height: '100%',
        width: '100%',
        showNavbar: options.showNavbar,
        navbarTitle: options.navbarTitle,
        navbarActions: options.navbarActions,
        showStatus: false,
        settings: options.uiConfig?.defaults,
        settingsCategories: exposed,
        // White-label chrome (UI settings form). Absent unless a logo or name
        // is configured, so the library keeps its own wordmark.
        ...(options.uiConfig?.branding
          ? { branding: options.uiConfig.branding }
          : {}),
        // Drupal wires no settings service, so "Sync to Cloud" would only
        // log a warning. Hide it; settings persist in the browser.
        showSettingsSyncButton: false,
        features: {
          autoSaveDraft,
          console: consoleEnabled,
          assistant: assistantEnabled,
          // Missing key = on, as in the library. A library without Test
          // mode ignores both this and `editorMode` below.
          testMode: surfaces.testMode !== false,
          // The Runs list (Test mode) links out to the Drupal pages for
          // everything it does not do itself. Older libraries ignore it.
          adminLinks: {
            runs: `${drupalBase}admin/flowdrop/workflows/{workflowId}/pipelines`,
            run: `${drupalBase}admin/flowdrop/pipelines/{pipelineId}`,
          },
        },
        // Open in Test mode when the page asked for it (`?mode=test`). The
        // library holds it back unless the canvas is editable and the
        // workflow is saved.
        ...(options.editorMode ? { editorMode: options.editorMode } : {}),
        // Keep the URL in step with the mode, so a reload or a shared link
        // lands where the editor is. Older libraries never call it.
        onEditorModeChange: (next) => {
          try {
            const url = new URL(window.location.href);
            if (next === 'test') url.searchParams.set('mode', 'test');
            else url.searchParams.delete('mode');
            window.history.replaceState(window.history.state, '', url);
          } catch (e) {
            // A sandboxed frame may refuse; the URL then stays as it was.
          }
        },
        // fddo leaves a session `completed` / `failed` after a turn and never
        // moves it back to `idle`, the only status the library stops polling
        // on. Without this, Test mode polls a finished session for as long as
        // the editor is open (fdnpm#46). Libraries before 2.13.0 ignore it.
        playground: {
          shouldStopPolling: (status) =>
            status === 'idle' || status === 'completed' || status === 'failed',
        },
        draftStorage,
        // Drupal persists workflows in the FlowDrop format only, so the
        // format is not a choice here: with a single allowed format the
        // library hides the "Workflow Format" field from Workflow Settings.
        workflowFormats: ['flowdrop'],
        // The host hooks behind the `run` / `run_status` tools, over the
        // same launcher and polling endpoints the Playground uses. Published
        // on the instance for every agent surface: the AI Assistant's tool
        // loop always, the WebMCP editor tools when the site allows them —
        // so the assistant can run a workflow even with WebMCP switched off.
        host: {
          onRun: buildOnRun(options.endpointConfig, options.workflow?.id),
          onRunStatus: buildOnRunStatus(options.endpointConfig),
        },
        // Expose the editor's commands as WebMCP editor tools to a browser
        // agent (Chrome/Edge behind the WebMCP flag, or the bridge above).
        // Changes ask in a confirm dialog; reads run. No-op in a browser
        // without the API, and `false` when the site switched it off. The
        // hooks above are picked up by the registration too.
        webmcp: webmcpEnabled,
        ...(hideSettings ? { showSettings: false } : {}),
        // Colour scheme "follow the host": the editor offers a "Match
        // Drupal" choice that resolves to what Gin is set to. The library
        // knows nothing about Drupal; it shows this label verbatim and takes
        // `value` as the answer. A library that predates the option ignores
        // it. Resolved once at mount (a Gin change shows after a reload).
        colorScheme: {
          host: {
            value: resolveHostColorScheme(),
            label: Drupal.t('Match Drupal'),
          },
        },
      });

      container.flowdropApp = app;

      if (options.enableKeyboardShortcuts) {
        setupKeyboardShortcuts(container);
      }

      container.dispatchEvent(
        new CustomEvent('flowdrop:editor:init', {
          detail: {
            editorId: container.id,
            app,
            workflow: options.workflow,
          },
          bubbles: true,
        }),
      );
    } catch (error) {
      // Clear initialization flag so retry is possible
      container.removeAttribute('data-flowdrop-initialized');
      showError(
        container,
        'Failed to load workflow editor',
        `An error occurred while initializing the editor: ${error.message}`,
      );
    }
  }

  /**
   * Set up keyboard shortcuts for the editor
   *
   * @param {HTMLElement} container - The editor container
   */
  function setupKeyboardShortcuts(container) {
    const keydownHandler = (event) => {
      if ((event.ctrlKey || event.metaKey) && event.key === 's') {
        event.preventDefault();
        handleSave(container);
      }
    };

    document.addEventListener('keydown', keydownHandler);
    container.keydownHandler = keydownHandler;
  }

  /**
   * Handle save action
   *
   * @param {HTMLElement} container - The editor container
   */
  function handleSave(container) {
    if (typeof window.flowdropSave === 'function') {
      window
        .flowdropSave()
        .then((result) => {
          container.dispatchEvent(
            new CustomEvent('flowdrop:editor:save', {
              detail: { editorId: container.id, success: true, result },
              bubbles: true,
            }),
          );
        })
        .catch((error) => {
          container.dispatchEvent(
            new CustomEvent('flowdrop:editor:save', {
              detail: {
                editorId: container.id,
                success: false,
                error: error.message,
              },
              bubbles: true,
            }),
          );
        });
    } else if (
      container.flowdropApp &&
      typeof container.flowdropApp.save === 'function'
    ) {
      container.flowdropApp.save().catch(() => {
        // Save handler not yet wired up — surface via the editor's error
        // event would require a container reference, so swallow silently.
      });
    }
  }

  /**
   * Cleanup editor instance
   *
   * @param {HTMLElement} container - The editor container
   */
  function cleanupEditor(container) {
    if (container.keydownHandler) {
      document.removeEventListener('keydown', container.keydownHandler);
      container.keydownHandler = null;
    }

    if (
      container.flowdropApp &&
      typeof container.flowdropApp.destroy === 'function'
    ) {
      container.flowdropApp.destroy();
      container.flowdropApp = null;
    }

    container.removeAttribute('data-flowdrop-initialized');
  }

  /**
   * Create default endpoint configuration
   *
   * @param {string} baseUrl - The base URL for API endpoints
   * @return {object} Default endpoint configuration
   */
  function createDefaultEndpointConfig(baseUrl) {
    return {
      baseUrl,
      endpoints: {
        categories: '/categories',
        nodes: {
          list: '/nodes',
          get: '/nodes/{id}',
          byCategory: '/nodes?category={category}',
          metadata: '/nodes/{id}/metadata',
        },
        workflows: {
          list: '/workflows',
          get: '/workflows/{id}',
          create: '/workflows',
          update: '/workflows/{id}',
          delete: '/workflows/{id}',
          validate: '/workflows/validate',
          export: '/workflows/{id}/export',
          import: '/workflows/import',
        },
        executions: {
          execute: '/workflows/{id}/execute',
          status: '/executions/{id}',
          cancel: '/executions/{id}/cancel',
          logs: '/executions/{id}/logs',
          history: '/executions',
        },
        chat: {
          sendMessage: '/workflows/{id}/chat/messages',
          getHistory: '/workflows/{id}/chat/messages',
          clearHistory: '/workflows/{id}/chat/messages',
        },
      },
      timeout: 30000,
      retry: {
        enabled: true,
        maxAttempts: 3,
        delay: 1000,
        backoff: 'exponential',
      },
    };
  }

  /**
   * Display an error message in the editor container
   *
   * @param {HTMLElement} container - The container element
   * @param {string} title - Error title
   * @param {string} message - Error message details
   */
  function showError(container, title, message) {
    const loadingElement = container.querySelector('.fd-editor__loading');
    if (loadingElement) {
      loadingElement.remove();
    }

    // Clear container safely
    while (container.firstChild) {
      container.removeChild(container.firstChild);
    }

    // Build error UI with safe DOM construction
    const errorDiv = document.createElement('div');
    errorDiv.className = 'fd-editor__error';
    errorDiv.setAttribute('role', 'alert');
    errorDiv.setAttribute('aria-live', 'assertive');

    const iconDiv = document.createElement('div');
    iconDiv.className = 'fd-editor__error-icon';
    const svgNS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(svgNS, 'svg');
    svg.setAttribute('xmlns', svgNS);
    svg.setAttribute('width', '48');
    svg.setAttribute('height', '48');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    const circle = document.createElementNS(svgNS, 'circle');
    circle.setAttribute('cx', '12');
    circle.setAttribute('cy', '12');
    circle.setAttribute('r', '10');
    svg.appendChild(circle);
    const line1 = document.createElementNS(svgNS, 'line');
    line1.setAttribute('x1', '12');
    line1.setAttribute('y1', '8');
    line1.setAttribute('x2', '12');
    line1.setAttribute('y2', '12');
    svg.appendChild(line1);
    const line2 = document.createElementNS(svgNS, 'line');
    line2.setAttribute('x1', '12');
    line2.setAttribute('y1', '16');
    line2.setAttribute('x2', '12.01');
    line2.setAttribute('y2', '16');
    svg.appendChild(line2);
    iconDiv.appendChild(svg);
    errorDiv.appendChild(iconDiv);

    const h3 = document.createElement('h3');
    h3.className = 'fd-editor__error-title';
    h3.textContent = Drupal.checkPlain(title);
    errorDiv.appendChild(h3);

    const p = document.createElement('p');
    p.className = 'fd-editor__error-message';
    p.textContent = Drupal.checkPlain(message);
    errorDiv.appendChild(p);

    const hint = document.createElement('p');
    hint.className = 'fd-editor__error-hint';
    hint.textContent =
      'Please refresh the page or contact support if the problem persists.';
    errorDiv.appendChild(hint);

    container.appendChild(errorDiv);
    container.classList.add('fd-editor--error');
  }

  /**
   * Drupal behavior for mounting FlowDrop workflow editor
   *
   * @type {object}
   */
  Drupal.behaviors.flowdropEditor = {
    /**
     * Attach behavior to editor containers
     *
     * @param {HTMLElement} context - The context element to search within
     */
    attach(context) {
      once('flowdrop-editor', '[data-flowdrop-editor]', context).forEach(
        (editorContainer) => {
          initializeEditor(editorContainer);
        },
      );
    },

    /**
     * Detach behavior and cleanup mounted components
     *
     * @param {HTMLElement} context - The context element to search within
     * @param {object} settings - Drupal settings object
     * @param {string} trigger - The trigger for detachment
     */
    detach(context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }

      const containers = context.querySelectorAll('[data-flowdrop-editor]');
      containers.forEach((editorContainer) => {
        cleanupEditor(editorContainer);
      });
    },
  };

  /**
   * Public API for FlowDrop Editor
   */
  Drupal.flowdropEditor = {
    getApp(editorIdOrElement) {
      const container =
        typeof editorIdOrElement === 'string'
          ? document.getElementById(editorIdOrElement)
          : editorIdOrElement;
      return container?.flowdropApp || null;
    },

    save(editorIdOrElement) {
      const container =
        typeof editorIdOrElement === 'string'
          ? document.getElementById(editorIdOrElement)
          : editorIdOrElement;
      if (container) {
        handleSave(container);
      }
    },

    destroy(editorIdOrElement) {
      const container =
        typeof editorIdOrElement === 'string'
          ? document.getElementById(editorIdOrElement)
          : editorIdOrElement;
      if (container) {
        cleanupEditor(container);
      }
    },
  };
})(once, Drupal, drupalSettings);
