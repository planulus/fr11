<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ui_components\Form;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flowdrop_ui_components\Constants\LibraryDefaultSettings;
use Drupal\flowdrop_ui_components\Helper\UiConfigBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings form for the FlowDrop UI Components module.
 *
 * Two independent concerns:
 *  - `default_settings`: open-ended JSON document deep-merged into the FlowDrop
 *    settings store. Edited as a textarea because the underlying schema can
 *    evolve in the library without a Drupal-side migration.
 *  - `exposed_categories`: which categories are shown in the Navbar settings
 *    modal. Bounded set, so rendered as checkboxes.
 *  - `draft_auto_save` / `draft_storage`: whether and where the editor
 *    persists workflow drafts in the browser. Drafts contain the full
 *    workflow JSON including node config values, so this is a security
 *    policy knob, not just a UX preference.
 *  - `webmcp_tools` / `webmcp_bridge`: whether the editor exposes its
 *    commands to a browser agent as WebMCP tools, and whether it also loads
 *    the bridge widget that relays them to a desktop MCP client.
 *  - `console_enabled` / `assistant_enabled`: which tabs of the editor's
 *    console / AI Assistant group are offered at all.
 *  - `test_mode_enabled`: whether the editor offers Test mode.
 *  - `theme`: the site's default editor theme. A dedicated key that wins over
 *    `ui.theme` of `default_settings` (see UiConfigBuilder::theme()).
 *  - `branding`: logo, name and link that white-label the editor chrome.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class UiSettingsForm extends ConfigFormBase {

  /**
   * Settings categories recognised by the bundled FlowDrop library.
   *
   * Keep in sync with `SETTINGS_CATEGORIES` in
   * `lib/flowdrop/src/lib/types/settings.ts`.
   */
  private const CANONICAL_CATEGORIES = ['theme', 'editor', 'ui', 'behavior', 'api'];

  /**
   * Human-readable labels mirroring SETTINGS_CATEGORY_LABELS in the library.
   *
   * @var array<string, string>
   */
  private const CATEGORY_LABELS = [
    'theme' => 'Theme',
    'editor' => 'Editor',
    'ui' => 'UI',
    'behavior' => 'Behavior',
    'api' => 'API',
  ];

  /**
   * The module handler, to tell whether flowdrop_chat is installed.
   */
  protected ModuleHandlerInterface $moduleHandler;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->moduleHandler = $container->get('module_handler');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   The editable configuration names.
   */
  protected function getEditableConfigNames(): array {
    return ['flowdrop_ui_components.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_ui_components_ui_settings_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('flowdrop_ui_components.settings');
    $default_settings = $config->get('default_settings');
    $default_settings = is_string($default_settings) ? $default_settings : '';
    $exposed = $config->get('exposed_categories');
    $exposed = is_array($exposed) ? array_values($exposed) : [];

    // Defaults group — JSON textarea + "Load library defaults" helper.
    $form['defaults'] = [
      '#type' => 'details',
      '#title' => $this->t('Default settings'),
      '#description' => $this->t('Values deep-merged into the FlowDrop settings store before mount. JSON object keyed by category (@categories).', [
        '@categories' => implode(', ', self::CANONICAL_CATEGORIES),
      ]),
      '#open' => TRUE,
    ];

    $form['defaults']['default_settings'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Default settings (JSON)'),
      '#rows' => 18,
      '#default_value' => $default_settings,
      '#attributes' => [
        'spellcheck' => 'false',
        'style' => 'font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.85rem;',
      ],
    ];

    $form['defaults']['load_defaults'] = [
      '#type' => 'submit',
      '#value' => $this->t('Load library defaults'),
      '#submit' => ['::loadLibraryDefaults'],
      '#limit_validation_errors' => [],
      '#button_type' => 'secondary',
    ];

    // Exposed group — checkboxes for each canonical category.
    $form['exposed'] = [
      '#type' => 'details',
      '#title' => $this->t('Exposed in settings modal'),
      '#description' => $this->t('Choose which categories the user can see in the Navbar settings modal. Unchecking everything hides the gear icon entirely.'),
      '#open' => TRUE,
    ];

    $form['exposed']['exposed_categories'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Categories'),
      '#title_display' => 'invisible',
      '#options' => self::CATEGORY_LABELS,
      '#default_value' => $exposed,
    ];

    // Drafts group — browser-side draft persistence policy.
    $form['drafts'] = [
      '#type' => 'details',
      '#title' => $this->t('Workflow drafts'),
      '#description' => $this->t('The editor periodically saves a draft of the workflow being edited to browser storage so unsaved changes survive a crash or accidental reload. Drafts contain the complete workflow JSON, including node configuration values.'),
      '#open' => TRUE,
    ];

    $form['drafts']['draft_auto_save'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Auto-save drafts to browser storage'),
      '#default_value' => $config->get('draft_auto_save') ?? TRUE,
      '#description' => $this->t('Uncheck to disable draft persistence entirely. Users can also opt out individually via the "Store Drafts in Browser" toggle in the editor settings.'),
    ];

    $form['drafts']['draft_storage'] = [
      '#type' => 'radios',
      '#title' => $this->t('Draft storage backend'),
      '#options' => [
        'session' => $this->t('Session storage (recommended) — drafts are scoped to the browser tab and removed when it closes. They do not survive closing the tab, including after a crash.'),
        'local' => $this->t('Local storage — drafts persist on the device across tabs and browser restarts. They remain readable after logout until explicitly cleared, so avoid this on shared devices.'),
      ],
      '#default_value' => in_array($config->get('draft_storage'), ['local', 'session'], TRUE) ? $config->get('draft_storage') : 'session',
      '#states' => [
        'visible' => [
          ':input[name="draft_auto_save"]' => ['checked' => TRUE],
        ],
      ],
    ];

    // Browser agents group — WebMCP exposure and the desktop bridge.
    $form['webmcp'] = [
      '#type' => 'details',
      '#title' => $this->t('Browser agents (WebMCP)'),
      '#description' => $this->t('The editor can register its commands as WebMCP tools, so an agent in the browser can read and change the workflow being edited. Every change asks the person in a confirm dialog, and saving or running still goes through the normal permissions.'),
      '#open' => TRUE,
    ];

    $form['webmcp']['webmcp_tools'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Expose editor tools to browser agents'),
      '#default_value' => $config->get('webmcp_tools') ?? TRUE,
      '#description' => $this->t('Uncheck to register no tools at all. Applies to the native runtime (Chrome behind its WebMCP flag) and to the bridge below.'),
    ];

    $form['webmcp']['webmcp_bridge'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Load the desktop bridge widget'),
      '#default_value' => $config->get('webmcp_bridge') ?? FALSE,
      '#description' => $this->t('Adds a small widget to the editor page that relays the tools to a localhost MCP server the user runs (@package) and authorises with a one-time token, so Claude Code, Claude Desktop, Cursor and similar clients can drive the editor without a browser flag. A developer facility: leave it off on sites where editors are not developers.', [
        '@package' => '@jason.today/webmcp',
      ]),
      '#states' => [
        'visible' => [
          ':input[name="webmcp_tools"]' => ['checked' => TRUE],
        ],
      ],
    ];

    // Surfaces group — which tabs of the console / AI Assistant group exist.
    $form['surfaces'] = [
      '#type' => 'details',
      '#title' => $this->t('Editor surfaces'),
      '#description' => $this->t('The editor has a panel with two tabs, the Command Console and the AI Assistant, opened from a button on the canvas. Switch off the ones your editors should not see; with both off the button disappears.'),
      '#open' => TRUE,
    ];

    $form['surfaces']['console_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Offer the Command Console'),
      '#default_value' => $config->get('console_enabled') ?? FALSE,
      '#description' => $this->t('A command line for the workflow DSL, aimed at developers. Off by default because it is easily mistaken for a chat.'),
    ];

    $chat_installed = $this->moduleHandler->moduleExists('flowdrop_chat');
    $form['surfaces']['assistant_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Offer the AI Assistant'),
      '#default_value' => $config->get('assistant_enabled') ?? TRUE,
      '#description' => $chat_installed
        ? $this->t('A chat that builds and runs the workflow through the same tools a browser agent uses. Served by the FlowDrop Chat module.')
        : $this->t('A chat that builds and runs the workflow. It needs the FlowDrop Chat module (flowdrop_chat), which is not installed, so the tab stays hidden whatever this setting says. Browser agents (WebMCP) do not depend on it.'),
    ];

    $form['surfaces']['test_mode_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Offer Test mode'),
      '#default_value' => $config->get('test_mode_enabled') ?? TRUE,
      '#description' => $this->t('Test mode docks the Playground into the editor, so a workflow is tested on the canvas being edited. It adds an Edit | Test switch to the navbar, and the Test mode link of the editor opens it. Needs a FlowDrop library that has Test mode.'),
    ];

    // Appearance group — the default theme and the white-label branding.
    $form['appearance'] = [
      '#type' => 'details',
      '#title' => $this->t('Appearance'),
      '#description' => $this->t('How the editor looks by default. Editors can still pick another theme in the editor settings (Interface category) unless that category is hidden above.'),
      '#open' => TRUE,
    ];

    $theme = $config->get('theme');
    $form['appearance']['theme'] = [
      '#type' => 'select',
      '#title' => $this->t('Default theme'),
      '#options' => [
        '' => $this->t('- Let the editor decide -'),
        // The library calls it Classic since 2.14.0 and still loads the
        // stored 'default' id.
        'default' => $this->t('Classic'),
        'minimal' => $this->t('Minimal'),
        'drafter' => $this->t('Drafter'),
        'graphite' => $this->t('Graphite'),
      ],
      '#default_value' => is_string($theme) ? $theme : '',
      '#description' => $this->t('The look the editor starts with for people who have not chosen one. This select takes precedence over a <code>ui.theme</code> entry in the default settings JSON above: when a theme is chosen here, it replaces that entry; when this is left on "Let the editor decide", the JSON entry (if any) and then the library default apply. Light and dark mode are separate and follow each person.'),
    ];

    $branding = $config->get('branding');
    $branding = is_array($branding) ? $branding : [];
    $form['appearance']['branding'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Branding'),
      '#tree' => TRUE,
      '#description' => $this->t('Replaces the FlowDrop wordmark in the editor and Playground navbar and names the product in the page title. Leave everything empty to keep FlowDrop.'),
    ];
    $form['appearance']['branding']['logo'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Logo'),
      '#default_value' => $branding['logo'] ?? '',
      '#maxlength' => 2048,
      '#description' => $this->t('Path or URL of an image, for example <code>/themes/custom/acme/logo.svg</code> or <code>https://example.com/logo.svg</code>. It is shown at a height of 24 px. Upload the file to the site first (a theme folder or the public files directory).'),
    ];
    $form['appearance']['branding']['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#default_value' => $branding['name'] ?? '',
      '#maxlength' => 255,
      '#description' => $this->t('The product name shown in place of "FlowDrop": the page title, the accessible name of the logo and its alt text.'),
    ];
    $form['appearance']['branding']['link'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Logo link'),
      '#default_value' => $branding['link'] ?? '',
      '#maxlength' => 2048,
      '#description' => $this->t('Where a click on the logo goes, as a path or URL. Only used together with a logo.'),
    ];

    /** @var array<string, mixed> $form */
    $form = parent::buildForm($form, $form_state);
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    foreach (['logo', 'link'] as $field) {
      $value = $form_state->getValue(['branding', $field]);
      $value = trim(is_string($value) ? $value : '');
      if ($value !== '' && !UiConfigBuilder::isSafeUrl($value)) {
        $form_state->setErrorByName("branding][$field", $this->t('Enter a path starting with a single "/" or a full http(s) URL.'));
      }
    }

    $rawValue = $form_state->getValue('default_settings');
    $raw = trim(is_string($rawValue) ? $rawValue : '');
    if ($raw === '') {
      return;
    }

    try {
      $decoded = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      $form_state->setErrorByName('default_settings', $this->t('Invalid JSON: @message', ['@message' => $e->getMessage()]));
      return;
    }

    if (!is_array($decoded)) {
      $form_state->setErrorByName('default_settings', $this->t('Top-level JSON value must be an object keyed by category.'));
      return;
    }

    $unknown = array_diff(array_keys($decoded), self::CANONICAL_CATEGORIES);
    if ($unknown !== []) {
      $form_state->setErrorByName('default_settings', $this->t('Unknown categories: @keys. Allowed: @allowed.', [
        '@keys' => implode(', ', $unknown),
        '@allowed' => implode(', ', self::CANONICAL_CATEGORIES),
      ]));
    }

    foreach ($decoded as $category => $values) {
      if (!is_array($values)) {
        $form_state->setErrorByName('default_settings', $this->t('Category "@cat" must be an object of key/value pairs.', ['@cat' => $category]));
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $rawValue = $form_state->getValue('default_settings');
    $raw = trim(is_string($rawValue) ? $rawValue : '');
    $checkboxes = $form_state->getValue('exposed_categories');
    $checkboxes = is_array($checkboxes) ? $checkboxes : [];
    // `checkboxes` returns ['theme' => 'theme', 'ui' => 0, ...]. A checked box
    // carries its key as a string value and an unchecked one carries 0, so
    // keeping only non-empty strings keeps exactly the truthy entries; persist
    // as an ordered, indexed array matching the canonical order so config
    // diffs are stable.
    $checked = array_filter($checkboxes, static fn ($value): bool => is_string($value) && $value !== '');
    $exposed = array_values(array_intersect(self::CANONICAL_CATEGORIES, $checked));

    $draft_storage = $form_state->getValue('draft_storage');
    $draft_storage = is_string($draft_storage) ? $draft_storage : '';

    $theme = $form_state->getValue('theme');
    $branding = [];
    foreach (['logo', 'name', 'link'] as $field) {
      $value = $form_state->getValue(['branding', $field]);
      $branding[$field] = trim(is_string($value) ? $value : '');
    }

    $this->config('flowdrop_ui_components.settings')
      ->set('default_settings', $raw)
      ->set('theme', is_string($theme) && isset(UiConfigBuilder::THEMES[$theme]) ? $theme : '')
      ->set('branding', $branding)
      ->set('exposed_categories', $exposed)
      ->set('draft_auto_save', (bool) $form_state->getValue('draft_auto_save'))
      ->set('draft_storage', in_array($draft_storage, ['local', 'session'], TRUE) ? $draft_storage : 'session')
      ->set('webmcp_tools', (bool) $form_state->getValue('webmcp_tools'))
      ->set('webmcp_bridge', (bool) $form_state->getValue('webmcp_tools') && (bool) $form_state->getValue('webmcp_bridge'))
      ->set('console_enabled', (bool) $form_state->getValue('console_enabled'))
      ->set('assistant_enabled', (bool) $form_state->getValue('assistant_enabled'))
      ->set('test_mode_enabled', (bool) $form_state->getValue('test_mode_enabled'))
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Submit handler for the "Load library defaults" button.
   *
   * Populates the textarea with the bundled library's DEFAULT_SETTINGS, read
   * from the build output. Does not save — the site builder still has to click
   * "Save configuration" to persist.
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function loadLibraryDefaults(array &$form, FormStateInterface $form_state): void {
    try {
      $json = json_encode(LibraryDefaultSettings::all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
    catch (\RuntimeException $e) {
      // The library build was not run. Leave the textarea as it is.
      // The detail names a server path: log it, show the site builder a hint.
      $this->logger('flowdrop_ui_components')->error($e->getMessage());
      $this->messenger()->addError($this->t('The library defaults are not available. The site log has the details.'));
      $form_state->setRebuild(TRUE);
      return;
    }

    // The form renderer reads textarea contents from userInput on rebuild, not
    // from `#default_value`. Update both for safety.
    $input = $form_state->getUserInput();
    $input['default_settings'] = $json;
    $form_state->setUserInput($input);
    $form_state->setValue('default_settings', $json);
    $form_state->setRebuild(TRUE);

    $this->messenger()->addStatus($this->t('Loaded library defaults into the textarea. Click "Save configuration" to apply.'));
  }

}
