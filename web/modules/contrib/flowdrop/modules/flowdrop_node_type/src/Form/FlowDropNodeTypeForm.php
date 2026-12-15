<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Constants\WhenMissing;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\Entity\FlowDropNodeType;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_node_type\Form\Trait\NodeTypeFormSectionsTrait;
use Drupal\flowdrop_node_type\Form\Trait\NodeTypePluginHelperTrait;
use Drupal\flowdrop_node_type\Service\FlowDropNodeTypeManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * FlowDrop Node Type multi-step form with tabular parameter configuration.
 *
 * This form uses a two-step wizard approach with URL-based step management:
 *  - Step 1: Select the executor plugin (/admin/flowdrop/config/node-types/add)
 *  - Step 2: Configure settings
 *    (/admin/flowdrop/config/node-types/add?plugin=X)
 *
 * Using URL parameters avoids form state caching/serialization issues.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @see docs/development/unified-parameter-system-spec.md
 */
final class FlowDropNodeTypeForm extends EntityForm {

  use NodeTypePluginHelperTrait;
  use NodeTypeFormSectionsTrait;

  /**
   * The entity being edited.
   *
   * @var \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   */
  protected $entity;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The node type manager service.
   *
   * @var \Drupal\flowdrop_node_type\Service\FlowDropNodeTypeManagerInterface
   */
  protected FlowDropNodeTypeManagerInterface $nodeTypeManager;

  /**
   * The node executor plugin manager.
   *
   * @var \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager
   */
  protected FlowDropNodeProcessorPluginManager $nodeProcessorPluginManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->entityTypeManager = $container->get("entity_type.manager");
    $instance->nodeTypeManager = $container->get("flowdrop_node_type.manager");
    $instance->nodeProcessorPluginManager = $container->get("flowdrop.node_processor_plugin_manager");
    return $instance;
  }

  /**
   * Attach an asset library to a mixed-valued form render array.
   *
   * @param array<string, mixed> $form
   *   The form render array, modified in place.
   * @param string $library
   *   The library to attach.
   */
  private static function attachLibrary(array &$form, string $library): void {
    $attached = is_array($form["#attached"] ?? NULL) ? $form["#attached"] : [];
    $libraries = is_array($attached["library"] ?? NULL) ? $attached["library"] : [];
    $libraries[] = $library;
    $attached["library"] = $libraries;
    $form["#attached"] = $attached;
  }

  /**
   * Get the selected plugin from URL query parameter.
   *
   * @return string|null
   *   The plugin ID from URL, or NULL if not set.
   */
  protected function getPluginFromUrl(): ?string {
    $request = $this->getRequest();

    $plugin = $request->query->get("plugin");
    if (empty($plugin) || !is_string($plugin)) {
      return NULL;
    }

    // Validate plugin exists.
    $definition = $this->getPluginDefinition($plugin);
    return $definition !== NULL ? $plugin : NULL;
  }

  /**
   * Build a map of executor plugin IDs to the node types already using them.
   *
   * @return array<string, array<int, array{label: string, url: string}>>
   *   Keyed by plugin ID; each value is a list of existing node types with
   *   their label and edit-form URL.
   */
  protected function getNodeTypeUsageByPlugin(): array {
    $usage = [];

    try {
      $storage = $this->entityTypeManager->getStorage("flowdrop_node_type");
      foreach ($storage->loadMultiple() as $nodeType) {
        if (!$nodeType instanceof FlowDropNodeTypeInterface) {
          continue;
        }

        $plugin = $nodeType->getExecutorPlugin();
        if ($plugin === "") {
          continue;
        }

        $usage[$plugin][] = [
          "label" => (string) $nodeType->label(),
          "url" => $nodeType->toUrl("edit-form")->toString(),
        ];
      }
    }
    catch (\Exception $e) {
      // Usage data is a non-critical enhancement; degrade gracefully.
    }

    return $usage;
  }

  /**
   * Check if we're in step 2 (configuration step).
   *
   * @return bool
   *   TRUE if in configuration step, FALSE for plugin selection step.
   */
  protected function isConfigurationStep(): bool {
    // Edit form always goes directly to configuration.
    if (!$this->entity->isNew()) {
      return TRUE;
    }

    // For new entities, check URL parameter.
    return $this->getPluginFromUrl() !== NULL;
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
  public function form(array $form, FormStateInterface $form_state): array {
    /** @var array<string, mixed> $form */
    $form = parent::form($form, $form_state);

    if (!$this->entity instanceof FlowDropNodeTypeInterface) {
      return $form;
    }

    self::attachLibrary($form, "flowdrop_node_type/admin");

    $isNewEntity = $this->entity->isNew();
    $isConfigStep = $this->isConfigurationStep();

    // Add step indicator for new entities.
    if ($isNewEntity) {
      $form["step_indicator"] = [
        "#type" => "markup",
        "#markup" => $this->buildStepIndicator($isConfigStep),
        "#weight" => -100,
      ];
    }

    // Build form based on current step.
    if (!$isConfigStep) {
      $this->buildPluginSelectionStep($form, $form_state);
    }
    else {
      $this->buildConfigurationStep($form, $form_state);
    }

    return $form;
  }

  /**
   * Build Step 1: Plugin Selection.
   *
   * Renders a grid-based plugin selector grouped by provider module,
   * displaying plugin title and description for easier selection.
   * Uses the flowdrop_ui_components:plugin-selector SDC component.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function buildPluginSelectionStep(array &$form, FormStateInterface $form_state): void {
    $groupedPlugins = $this->getPluginsGroupedByProvider();

    // Auto-advance to configuration as soon as a plugin is chosen.
    self::attachLibrary($form, "flowdrop_node_type/plugin_selection_autosubmit");

    $form["plugin_section"] = [
      "#type" => "container",
      "#attributes" => [
        "class" => ["plugin-selection-container"],
      ],
    ];

    $form["plugin_section"]["title"] = [
      "#type" => "markup",
      "#markup" => '<h2 class="plugin-selection-title">' . $this->t("Step 1: Select Executor Plugin") . '</h2>',
    ];

    $form["plugin_section"]["description"] = [
      "#type" => "markup",
      "#markup" => '<p class="plugin-selection-description">' . $this->t("Select the executor plugin that will power this node type. The plugin determines what parameters and outputs are available for configuration.") . "</p>",
    ];

    // Map each plugin to the node types already using it, so the selector
    // can flag plugins that are already configured and avoid accidental
    // duplicates.
    $usageByPlugin = $this->getNodeTypeUsageByPlugin();

    // Transform grouped plugins to the format expected by the SDC component.
    $pluginGroups = $this->transformPluginsForComponent($groupedPlugins, $usageByPlugin);

    // Use the plugin-selector SDC component.
    // The component creates its own hidden input for UI purposes, but we need
    // a Drupal form API hidden field for proper form state handling.
    $form["plugin_section"]["plugin_selector"] = [
      "#type" => "component",
      "#component" => "flowdrop_ui_components:plugin-selector",
      "#props" => [
        "plugins" => $pluginGroups,
        "input_name" => "executor_plugin",
        "input_id" => "edit-executor-plugin",
        "selected" => "",
        "stagger" => TRUE,
      ],
    ];

    // Hidden field for Drupal form API to capture the selected plugin value.
    // The SDC component's JavaScript syncs the selection to this field.
    // Using #parents to ensure the value is captured at the root level.
    $form["plugin_section"]["executor_plugin"] = [
      "#type" => "hidden",
      "#default_value" => "",
      "#parents" => ["executor_plugin"],
      "#attributes" => [
        "id" => "edit-executor-plugin",
        "class" => ["fd-plugin-selector__form-input"],
      ],
    ];
  }

  /**
   * Build Step 2: Configuration.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function buildConfigurationStep(array &$form, FormStateInterface $form_state): void {
    $isNewEntity = $this->entity->isNew();

    // Get selected plugin from URL (for new entities) or entity.
    $selectedPlugin = $isNewEntity
      ? $this->getPluginFromUrl()
      : $this->entity->getExecutorPlugin();

    if (empty($selectedPlugin)) {
      $form["error"] = [
        "#type" => "markup",
        "#markup" => '<div class="messages messages--error">' .
        $this->t("No plugin selected. Please go back and select a plugin.") .
        "</div>",
      ];
      return;
    }

    // Get plugin definition for auto-fill.
    $pluginDefinition = $this->getPluginDefinition($selectedPlugin);

    // === PLUGIN INFO (Read-only display) ===
    $form["plugin_info"] = [
      "#type" => "fieldset",
      "#title" => $this->t("Selected Plugin"),
      "#weight" => -10,
    ];

    $pluginLabelStr = self::displayString($pluginDefinition["label"] ?? NULL, $selectedPlugin);

    $form["plugin_info"]["plugin_display"] = [
      "#type" => "item",
      "#title" => $this->t("Executor Plugin"),
      "#markup" => '<strong>' . Html::escape($pluginLabelStr) . '</strong> <code>(' . Html::escape($selectedPlugin) . ")</code>",
    ];

    // Store plugin ID as hidden field.
    $form["executor_plugin"] = [
      "#type" => "hidden",
      "#value" => $selectedPlugin,
    ];

    // === INTRO ===
    // A short, plain-language orientation for site builders who may not know
    // what a "node type" is or how it relates to the workflow editor.
    $form["intro"] = [
      "#type" => "markup",
      "#markup" => '<p class="section-description">' .
      $this->t("A node type is a reusable building block that authors drag onto a workflow canvas. Give it a name, choose how it looks, and save — the inputs and outputs below come from the selected plugin.") .
      "</p>",
      "#weight" => -20,
    ];

    // === BASICS SECTION ===
    $form["basics"] = [
      "#type" => "fieldset",
      "#title" => $this->t("Basics"),
    ];

    // Determine default values for new entities (auto-fill from plugin).
    if ($isNewEntity && $pluginDefinition !== NULL) {
      $labelDefault = $pluginLabelStr;
      $descriptionDefault = $pluginDefinition["description"] ?? "";
      // Sanitize plugin ID to create a valid machine name.
      // Plugin IDs may contain colons (e.g., "flowdrop_ai_provider:chat_model")
      // which are not valid in Drupal machine names. Replace colons and other
      // invalid characters with underscores.
      $idDefault = preg_replace('/[^a-z0-9_]+/', '_', strtolower($selectedPlugin));
      // Remove leading/trailing underscores and collapse multiple underscores.
      $idDefault = trim((string) preg_replace('/_+/', '_', (string) $idDefault), '_');
    }
    else {
      $labelDefault = $this->entity->label();
      $descriptionDefault = $this->entity->getDescription();
      $idDefault = $this->entity->id();
    }

    $form["basics"]["label"] = [
      "#type" => "textfield",
      "#title" => $this->t("Name"),
      "#description" => $this->t("Shown to authors in the node picker, e.g. 'JSON to Data'."),
      "#maxlength" => 255,
      "#default_value" => $labelDefault,
      "#required" => TRUE,
    ];

    $form["basics"]["id"] = [
      "#type" => "machine_name",
      "#default_value" => $idDefault,
      "#machine_name" => [
        "exists" => [FlowDropNodeType::class, "load"],
      ],
      "#disabled" => !$isNewEntity,
    ];

    $form["basics"]["description"] = [
      "#type" => "textarea",
      "#title" => $this->t("Description"),
      "#description" => $this->t("A short sentence telling authors what this node does and when to use it."),
      "#default_value" => $descriptionDefault,
      "#rows" => 2,
    ];

    $categories = $this->nodeTypeManager->getAvailableCategories();

    $form["basics"]["category"] = [
      "#type" => "select",
      "#title" => $this->t("Category"),
      "#description" => $this->t("Groups this node in the picker and sets its colour. Pick the group it fits best."),
      "#default_value" => $this->entity->getCategory(),
      "#options" => $categories,
      "#required" => TRUE,
      "#empty_option" => $this->t("- Select -"),
    ];

    $form["basics"]["tags_csv"] = [
      "#type" => "textfield",
      "#title" => $this->t("Tags"),
      "#default_value" => implode(", ", $this->entity->getTags()),
      "#description" => $this->t("Optional keywords to help authors find this node when searching. Comma-separated, e.g. input, text, user."),
    ];

    $form["basics"]["enabled"] = [
      "#type" => "checkbox",
      "#title" => $this->t("Available to authors"),
      "#description" => $this->t("When unchecked, this node type is hidden from the workflow editor but its configuration is kept."),
      "#default_value" => $this->entity->isEnabled(),
    ];

    // Confirmation governance. Requiring confirmation is a governance
    // decision, not a processor property, so the controls appear for every
    // node type. The unset policy option DISPLAYS what it currently derives
    // to, but the derived value is never baked into stored config — a plugin
    // that adopts HasSideEffectsInterface later re-gates existing config.
    // The fieldset carries its own grant: being able to rename a node type
    // must not imply being able to disarm its confirmation gate.
    $confirmation = $this->entity->getConfirmation();
    $derivesToAsk = $this->nodeProcessorPluginManager->definitionClassImplements(
      $this->entity->getExecutorPlugin(),
      HasSideEffectsInterface::class,
    );
    $form["basics"]["confirmation"] = [
      "#type" => "details",
      "#tree" => TRUE,
      "#access" => $this->currentUser()->hasPermission("administer flowdrop confirmation policy"),
      "#title" => $this->t("Operator confirmation"),
      "#open" => $confirmation->policy !== NULL
      || $confirmation->dynamicControls !== []
      || $confirmation->authorControls !== ConfirmationSettings::defaults()->authorControls,
      "#description" => $this->t("Whether instances of this node type pause for operator approval before executing, and who may change that answer. Approval requests appear in the interrupt inbox; a decline routes down the node's error channel."),
    ];
    $form["basics"]["confirmation"]["policy"] = [
      "#type" => "select",
      "#title" => $this->t("Policy"),
      "#description" => $this->t("<em>Default</em> derives from the executor plugin at execution time: side-effecting plugins ask, others do not."),
      "#options" => [
        "" => $derivesToAsk
          ? $this->t("Default — currently derives to Ask: this plugin declares side effects")
          : $this->t("Default — currently derives to Don't ask: this plugin declares no side effects"),
        ConfirmationSettings::POLICY_ASK => $this->t("Ask — instances pause for approval"),
        ConfirmationSettings::POLICY_SKIP => $this->t("Don't ask"),
      ],
      "#default_value" => $confirmation->policy ?? "",
    ];
    $form["basics"]["confirmation"]["author_controls"] = [
      "#type" => "checkboxes",
      "#title" => $this->t("Workflow authors may"),
      "#description" => $this->t("What an author's per-instance choice is allowed to do. Unchecking a control also revokes choices instances have already stored."),
      "#options" => [
        ConfirmationSettings::CONTROL_WAIVE => $this->t("waive an ask (skip confirmation for a trusted instance)"),
        ConfirmationSettings::CONTROL_REQUIRE => $this->t("require an ask (opt a normally-unasked instance in)"),
      ],
      "#default_value" => $confirmation->authorControls,
    ];
    $form["basics"]["confirmation"]["dynamic_controls"] = [
      "#type" => "checkboxes",
      "#title" => $this->t("Runtime inputs may"),
      "#description" => $this->t("Exposes a wireable input so upstream data can change the answer at execution time. A dynamic value can only add an approval, never remove one."),
      "#options" => [
        ConfirmationSettings::CONTROL_REQUIRE => $this->t("require an ask (a truthy value pauses this execution for approval)"),
      ],
      "#default_value" => $confirmation->dynamicControls,
    ];

    // === APPEARANCE SECTION ===
    // The section is collected in a local and assigned as one unit, so its
    // elements stay typed while $form itself remains mixed-valued.
    $appearance = [
      "#type" => "fieldset",
      "#title" => $this->t("Appearance"),
    ];

    $appearance["description"] = [
      "#type" => "markup",
      "#markup" => '<p class="section-description">' .
      $this->t("Controls how the node looks on the workflow canvas.") .
      "</p>",
      "#weight" => -10,
    ];

    // Check if icon picker is enabled in FlowDrop settings.
    // Uses the configFactory() method inherited from FormBase.
    $iconPickerEnabled = (bool) $this->configFactory()
      ->get("flowdrop.settings")
      ->get("ui.icon_picker_enabled");

    // Attach icon picker library if enabled.
    if ($iconPickerEnabled) {
      self::attachLibrary($form, "flowdrop/icon-picker-behavior");
    }

    // Appearance fields - build icon field with optional picker enhancement.
    $iconFieldAttributes = [];
    if ($iconPickerEnabled) {
      $iconFieldAttributes["class"] = ["flowdrop-icon-field"];
    }

    $appearance["icon"] = [
      "#type" => "textfield",
      "#title" => $this->t("Icon"),
      "#default_value" => $this->entity->getIcon(),
      "#description" => $iconPickerEnabled
        ? $this->t("The icon shown on the node. Use the picker to browse Material Design Icons, or type an identifier like mdi:cog.")
        : $this->t("The icon shown on the node, e.g. mdi:cog."),
      "#attributes" => $iconFieldAttributes,
    ];

    // Note: Color is inherited from the node's category.
    // No color field is needed here.
    // No visual type fields either: the canvas shape is derived from what the
    // node is (gateway for branching processors, default with an optional
    // tool toggle otherwise). The stored visual_type / supported_visual_types
    // are ignored and left untouched until a later release resets them.
    $form["appearance"] = $appearance;

    // === ADVANCED SECTION ===
    // System-level metadata that site builders rarely need to touch, tucked
    // into a collapsed details element to reduce clutter.
    $form["advanced"] = [
      "#type" => "details",
      "#title" => $this->t("Advanced"),
      "#open" => FALSE,
      "#weight" => 50,
    ];

    // Plugin version display with mismatch warning.
    $currentPluginVersion = $this->getPluginVersion($selectedPlugin);
    $storedPluginVersion = $this->entity->getPluginVersion();

    $form["advanced"]["plugin_version_wrapper"] = [
      "#type" => "container",
      "#attributes" => ["class" => ["plugin-version-wrapper"]],
    ];

    $form["advanced"]["plugin_version_wrapper"]["plugin_version"] = [
      "#type" => "textfield",
      "#title" => $this->t("Plugin Version"),
      "#default_value" => $currentPluginVersion,
      "#size" => 10,
      "#disabled" => TRUE,
      "#description" => $this->t("Captured automatically from the selected plugin. You don't need to change this."),
    ];

    if (!$isNewEntity && !empty($storedPluginVersion) && !empty($currentPluginVersion) && $storedPluginVersion !== $currentPluginVersion) {
      $form["advanced"]["plugin_version_wrapper"]["version_mismatch_warning"] = [
        "#type" => "markup",
        "#markup" => '<div class="messages messages--warning">' .
        $this->t("Plugin version mismatch detected. Stored: @stored, Current: @current. Please review the configuration before saving.", [
          "@stored" => $storedPluginVersion,
          "@current" => $currentPluginVersion,
        ]) .
        "</div>",
      ];
    }

    // === PARAMETERS SECTION ===
    $form["parameters_section"] = $this->buildParametersTable($selectedPlugin);

    // === OUTPUTS SECTION ===
    // The combined input/output, tool, error, and trigger reserved ports are
    // rendered as special rows inside the parameters/outputs tables above,
    // rather than in separate sections.
    $form["outputs_section"] = $this->buildOutputsTable($selectedPlugin);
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
   *   The actions render array.
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    $isNewEntity = $this->entity->isNew();
    $isConfigStep = $this->isConfigurationStep();

    $actions = [];

    // Step 1: Plugin Selection - show "Continue" button.
    if (!$isConfigStep) {
      $actions["next"] = [
        "#type" => "submit",
        "#value" => $this->t("Continue"),
        "#button_type" => "primary",
        "#submit" => ["::submitPluginSelection"],
        "#validate" => ["::validatePluginSelection"],
        // Auto-submit JS hides this and triggers it on selection; it stays
        // as a no-JS fallback.
        "#attributes" => ["class" => ["fd-plugin-continue"]],
      ];
    }
    // Step 2: Configuration - show "Back" and "Save" buttons.
    else {
      // Only show "Back" button for new entities.
      if ($isNewEntity) {
        $actions["back"] = [
          "#type" => "link",
          "#title" => $this->t("Back"),
          "#url" => Url::fromRoute("entity.flowdrop_node_type.add_form"),
          "#attributes" => ["class" => ["button"]],
          "#weight" => -10,
        ];
      }

      $actions["submit"] = [
        "#type" => "submit",
        "#value" => $this->t("Save"),
        "#button_type" => "primary",
        "#validate" => ["::validateForm"],
        "#submit" => ["::submitForm", "::save"],
      ];
    }

    // Add cancel link.
    $actions["cancel"] = [
      "#type" => "link",
      "#title" => $this->t("Cancel"),
      "#url" => Url::fromRoute("entity.flowdrop_node_type.collection"),
      "#attributes" => ["class" => ["button"]],
    ];

    return $actions;
  }

  /**
   * Validate plugin selection step.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validatePluginSelection(array &$form, FormStateInterface $form_state): void {
    $selectedPlugin = self::stringValue($form_state->getValue("executor_plugin"));

    if (empty($selectedPlugin)) {
      // Set error on the plugin_section container for better visibility.
      $form_state->setErrorByName(
        "plugin_section",
        $this->t("Please select an executor plugin to continue.")
      );
    }
    else {
      // Validate that the selected plugin actually exists.
      $definition = $this->getPluginDefinition($selectedPlugin);
      if ($definition === NULL) {
        $form_state->setErrorByName(
          "plugin_section",
          $this->t("The selected plugin does not exist. Please select a valid plugin.")
        );
      }
    }
  }

  /**
   * Submit handler for plugin selection step.
   *
   * Redirects to the same form with plugin in URL query parameter.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitPluginSelection(array &$form, FormStateInterface $form_state): void {
    $selectedPlugin = $form_state->getValue("executor_plugin");

    // Redirect to step 2 with plugin in URL.
    $form_state->setRedirect(
      "entity.flowdrop_node_type.add_form",
      [],
      ["query" => ["plugin" => $selectedPlugin]]
    );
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

    // Only validate configuration fields in step 2.
    if (!$this->isConfigurationStep()) {
      return;
    }

    $basics = is_array($form["basics"] ?? NULL) ? $form["basics"] : [];
    $appearance = is_array($form["appearance"] ?? NULL) ? $form["appearance"] : [];

    // Validate machine name for new entities - check if ID already exists.
    if ($this->entity->isNew()) {
      $id = $form_state->getValue("id");
      if (is_string($id) && $id !== "") {
        $existing = FlowDropNodeType::load($id);
        if ($existing !== NULL) {
          $idElement = $basics["id"] ?? NULL;
          if (is_array($idElement)) {
            $form_state->setError(
              $idElement,
              $this->t('The machine name "%id" is already in use. Please choose a different one.', ["%id" => $id])
            );
          }
          else {
            $form_state->setErrorByName(
              "id",
              $this->t('The machine name "%id" is already in use. Please choose a different one.', ["%id" => $id])
            );
          }
        }
      }
    }

    // Validate tags (only if form element exists).
    $tagsElement = $basics["tags_csv"] ?? NULL;
    $tagsCsv = self::stringValue($form_state->getValue("tags_csv"));
    if (is_array($tagsElement) && !empty($tagsCsv)) {
      $tags = array_map("trim", explode(",", $tagsCsv));
      foreach ($tags as $tag) {
        if (!empty($tag) && preg_match('/[^a-zA-Z0-9\-_]/', $tag)) {
          $form_state->setError(
            $tagsElement,
            $this->t("Invalid tag: @tag", ["@tag" => $tag])
          );
          break;
        }
      }
    }

    // The parameters table is reclassified against the plugin's live schema on
    // submit: which rows are plugin parameters, which are reserved ports, and
    // how each default is typed. A schema that will not load answers "no
    // properties", which is indistinguishable from a plugin that declares
    // none — so the submit would file every declared row as reserved, skip a
    // plugin-declared `loop_back`, and save the stored parameters away.
    //
    // submitForm() defends the config either way (it writes the stored map
    // back verbatim), but a node type that HAS stored parameters is refused
    // here rather than saved half-updated: the operator would otherwise change
    // a label and silently get a node type whose parameters no longer track
    // its plugin. With nothing stored there is nothing to lose, and blocking
    // would only strand the rest of the form behind a broken plugin.
    $executorPlugin = self::stringValue($form_state->getValue("executor_plugin"));
    if (
      $executorPlugin !== ""
      && $this->storedParameters() !== []
      && $this->loadPluginParameterSchema($executorPlugin) === NULL
    ) {
      $form_state->setErrorByName(
        "parameters",
        $this->t('The parameter schema for plugin "@plugin" could not be loaded, so this node type cannot be saved without losing its stored parameters. Fix the plugin and try again.', ["@plugin" => $executorPlugin])
      );
      return;
    }

    // Warn about invalid parameter configurations.
    $parameters = self::arrayValue($form_state->getValue("parameters"));
    foreach ($parameters as $paramName => $paramConfig) {
      $paramConfig = self::arrayValue($paramConfig);
      $required = !empty($paramConfig["required"]);
      $configurable = !empty($paramConfig["configurable"]);
      $connectable = !empty($paramConfig["connectable"]);

      if ($required && !$configurable && !$connectable) {
        $this->messenger()->addWarning($this->t(
          'Parameter "@param" is required but has no source.',
          ["@param" => $paramName]
        ));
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
    parent::submitForm($form, $form_state);

    if (!$this->entity instanceof FlowDropNodeTypeInterface) {
      return;
    }

    // Set basic fields.
    // Note: Color is not set here as it is inherited from the node's category.
    $this->entity->setDescription(self::stringValue($form_state->getValue("description")));
    $this->entity->setCategory(self::stringValue($form_state->getValue("category"), "processing"));
    $this->entity->setIcon(self::stringValue($form_state->getValue("icon"), "mdi:cog"));
    $this->entity->setEnabled((bool) $form_state->getValue("enabled"));

    // Confirmation governance. Checkboxes submit unchecked options as 0 —
    // filter to the checked names so the stored lists carry only choices.
    if ($this->currentUser()->hasPermission("administer flowdrop confirmation policy")) {
      $policy = $form_state->getValue(["confirmation", "policy"]);
      $this->entity->setConfirmation(new ConfirmationSettings(
        policy: is_string($policy) && $policy !== "" ? $policy : NULL,
        authorControls: array_values(array_filter(
          array_keys(array_filter((array) $form_state->getValue(["confirmation", "author_controls"], []))),
          'is_string',
        )),
        dynamicControls: array_values(array_filter(
          array_keys(array_filter((array) $form_state->getValue(["confirmation", "dynamic_controls"], []))),
          'is_string',
        )),
      ));
    }
    else {
      // The fieldset was #access-denied, so the "confirmation" form-state
      // values are element defaults, not operator input — and buildEntity()
      // has already copied that raw shape onto the entity. Restore the
      // stored mapping byte-identical (absent stays absent: a never-stored
      // mapping means governance never spoke and must keep deriving).
      $stored = [];
      if (!$this->entity->isNew()) {
        $unchanged = $this->entityTypeManager
          ->getStorage("flowdrop_node_type")
          ->loadUnchanged((string) $this->entity->id());
        if ($unchanged instanceof FlowDropNodeTypeInterface) {
          $raw = $unchanged->get("confirmation");
          $stored = is_array($raw) ? $raw : [];
        }
      }
      $this->entity->set("confirmation", $stored);
    }

    // Set executor plugin and capture its version automatically.
    $executorPlugin = self::stringValue($form_state->getValue("executor_plugin"));
    $this->entity->setExecutorPlugin($executorPlugin);
    $this->entity->setPluginVersion($this->getPluginVersion($executorPlugin));

    // Process parameters from table.
    $rawParameters = self::arrayValue($form_state->getValue("parameters"));
    $selectedPlugin = $executorPlugin;
    $parameters = [];

    // Whether the loopback row is the injected reserved port or an ordinary
    // plugin parameter. A plugin that declares its own `loop_back` (foreach,
    // reason, memory_read) owns the row in both directions — it stores through
    // the parameters table, not the reserved-exposure map — which is the same
    // precedence the metadata injection and the form builder apply.
    $loopBackIsReserved = FALSE;

    // Whether the plugin's schema was readable this submit. Everything below
    // that reclassifies a stored row — reserved-vs-declared `loop_back`,
    // default typing — is only meaningful when it was; validateForm() normally
    // blocks the save first, so this is the belt to that braces (a programmatic
    // submit skips validation entirely).
    $schemaLoaded = TRUE;
    $parameterSchema = NULL;

    if ($selectedPlugin && !empty($rawParameters)) {
      $parameterSchema = $this->loadPluginParameterSchema($selectedPlugin);
      $schemaLoaded = $parameterSchema !== NULL;
    }

    if ($parameterSchema !== NULL) {
      $schemaProperties = $parameterSchema["properties"] ?? [];
      $loopBackIsReserved = !isset($schemaProperties[ReservedName::PORT_LOOPBACK]);

      foreach ($rawParameters as $paramName => $paramConfig) {
        $paramConfig = self::arrayValue($paramConfig);
        // Reserved input port rows (combined input, trigger, and the injected
        // loopback) are not plugin parameters; they are handled below via the
        // reserved-port storage.
        if (in_array($paramName, [ReservedName::PORT_INPUT, ReservedName::PORT_TRIGGER], TRUE)) {
          continue;
        }
        if ($paramName === ReservedName::PORT_LOOPBACK && $loopBackIsReserved) {
          continue;
        }

        $paramName = (string) $paramName;
        $schema = $schemaProperties[$paramName] ?? [];
        // NULL, not "string": an absent `type` declares no shape, so the
        // saved default is stored verbatim by the `else` arm below rather
        // than being coerced as if the author had written `type: string`.
        // Same behaviour either way — the literal was a claim about the
        // schema, and it was one of seven disagreeing ones (SCH-35).
        $type = $schema["type"] ?? NULL;

        // Config-schema-only params (dynamicInputs, dynamicOutputs,
        // branches) are never connectable. Their connectable checkbox
        // is disabled in the form, so we force the value here since
        // disabled elements don't submit.
        $isConfigSchemaOnly = in_array($paramName, ReservedName::configSchemaOnlyParams(), TRUE);

        $parameters[$paramName] = [
          "configurable" => !empty($paramConfig["configurable"]),
          "connectable" => $isConfigSchemaOnly ? FALSE : !empty($paramConfig["connectable"]),
          "required" => !empty($paramConfig["required"]),
        ];

        // Default port exposure is only meaningful when the parameter is an
        // input port, so store it only when connectable. The form disables
        // (and therefore does not submit) this checkbox when Connectable is
        // off; gating it here means a non-connectable parameter never carries a
        // stale exposure flag, and the schema default applies instead.
        if ($parameters[$paramName]["connectable"]) {
          $parameters[$paramName]["exposed_by_default"] = !empty($paramConfig["exposed_by_default"]);
        }

        // `when_missing` is stored only where it differs from the default:
        // `skip` on a required parameter (CFG-20). The select is disabled, and
        // so not submitted, while Req'd is off; a non-required or `fail` row
        // therefore saves without the key, as every node type did before it.
        if ($parameters[$paramName]["required"] && ($paramConfig[WhenMissing::KEY] ?? NULL) === WhenMissing::SKIP) {
          $parameters[$paramName][WhenMissing::KEY] = WhenMissing::SKIP;
        }

        // Process default value.
        $defaultValue = $paramConfig["default"] ?? NULL;

        if (is_scalar($defaultValue) && $defaultValue !== "") {
          if (in_array($type, ["array", "object"])) {
            if (is_string($defaultValue)) {
              $decoded = json_decode($defaultValue, TRUE);
              if (json_last_error() === JSON_ERROR_NONE) {
                $parameters[$paramName]["default"] = $decoded;
              }
            }
          }
          elseif ($type === "integer") {
            $parameters[$paramName]["default"] = (int) $defaultValue;
          }
          elseif ($type === "number") {
            $parameters[$paramName]["default"] = (float) $defaultValue;
          }
          elseif ($type === "boolean") {
            $parameters[$paramName]["default"] = (bool) $defaultValue;
          }
          else {
            $parameters[$paramName]["default"] = $defaultValue;
          }
        }
      }
    }

    // With no readable schema the rows above were never classified, so the
    // computed map is empty by accident, not by intent. Write the stored map
    // back verbatim rather than that emptiness.
    $this->entity->setParameters($schemaLoaded ? $parameters : $this->storedParameters());

    // Process outputs from table.
    $rawOutputs = self::arrayValue($form_state->getValue("outputs"));
    $outputs = [];

    foreach ($rawOutputs as $outputName => $outputConfig) {
      $outputConfig = self::arrayValue($outputConfig);
      // Reserved output port rows (combined output, tool, error, trigger) are
      // not plugin outputs; they are handled below via the reserved-port
      // storage.
      $reservedOutputKeys = [
        ReservedName::PORT_OUTPUT,
        ReservedName::PORT_TOOL,
        ReservedName::PORT_ERROR,
        ReservedName::PORT_TRIGGER,
      ];
      if (in_array($outputName, $reservedOutputKeys, TRUE)) {
        continue;
      }

      $outputName = (string) $outputName;
      $outputs[$outputName] = [
        "exposed" => !empty($outputConfig["exposed"]),
      ];

      // Default port exposure is only meaningful when the output port is
      // shown, so store it only when exposed. The form disables (and therefore
      // does not submit) this checkbox when Connectable is off; gating it here
      // means a hidden output never carries a stale exposure flag, and the
      // schema default applies instead.
      if ($outputs[$outputName]["exposed"]) {
        $outputs[$outputName]["exposed_by_default"] = !empty($outputConfig["exposed_by_default"]);
      }
    }

    $this->entity->setOutputs($outputs);

    // Reserved ports are configured via the special rows appended to the
    // parameters/outputs tables. A row that was not rendered (or arrived
    // malformed) reads as NULL, which preserves the stored exposure below.
    $reservedRow = static function (array $rows, string $key): ?array {
      $row = $rows[$key] ?? NULL;
      return is_array($row) ? $row : NULL;
    };
    $inputRow = $reservedRow($rawParameters, ReservedName::PORT_INPUT);
    $outputRow = $reservedRow($rawOutputs, ReservedName::PORT_OUTPUT);
    $toolRow = $reservedRow($rawOutputs, ReservedName::PORT_TOOL);
    $errorRow = $reservedRow($rawOutputs, ReservedName::PORT_ERROR);
    // A loopback row is only the RESERVED port when the schema said the plugin
    // declares none. Unreadable schema: treat the row as not rendered, which
    // preserves the stored exposure rather than inventing one.
    $loopBackInputRow = ($schemaLoaded && $loopBackIsReserved)
      ? $reservedRow($rawParameters, ReservedName::PORT_LOOPBACK)
      : NULL;

    // Combined-port and tool existence (their opt-in Connectable checkboxes).
    $unifiedInput = !empty($inputRow["connectable"]);
    $unifiedOutput = !empty($outputRow["exposed"]);
    $toolExposed = !empty($toolRow["exposed"]);
    $this->entity->setUnifiedInputExposed($unifiedInput);
    $this->entity->setUnifiedOutputExposed($unifiedOutput);
    $this->entity->setToolExposed($toolExposed);

    // Default canvas exposure for the reserved ports. Preserve values for rows
    // that were not rendered (e.g. no error row on a non-executable node), and
    // store only divergences from the defaults to keep config lean.
    $exposure = $this->entity->getReservedPortExposure();
    $applyExposure = function (string $key, ?array $row, bool $applicable) use (&$exposure): void {
      // Not rendered this submit: keep whatever was already stored.
      if ($row === NULL) {
        return;
      }
      $default = FlowDropNodeType::RESERVED_PORT_EXPOSURE_DEFAULTS[$key] ?? TRUE;
      // Combined/tool ports carry exposure only while they exist; a hidden port
      // (or a value equal to the default) stores nothing.
      $value = $applicable && !empty($row["exposed_by_default"]);
      if (!$applicable || $value === $default) {
        unset($exposure[$key]);
      }
      else {
        $exposure[$key] = $value;
      }
    };
    $applyExposure("input", $inputRow, $unifiedInput);
    $applyExposure("output", $outputRow, $unifiedOutput);
    $applyExposure("tool", $toolRow, $toolExposed);
    // Error/trigger/loopback are always present when their row is shown.
    $applyExposure("error", $errorRow, TRUE);
    // Trigger ports are always exposed (PortExposure::isLocked()): their
    // read-only checkboxes are not stored, and a stored value is left as is.
    $applyExposure("loop_back_input", $loopBackInputRow, TRUE);
    $this->entity->setReservedPortExposure($exposure);

    // Set tags.
    $tagsCsv = self::stringValue($form_state->getValue("tags_csv"));
    if (!empty($tagsCsv)) {
      $tags = array_filter(array_map("trim", explode(",", $tagsCsv)));
      $this->entity->setTags($tags);
    }
    else {
      $this->entity->setTags([]);
    }
  }

  /**
   * The parameters map as currently persisted, reloaded from storage.
   *
   * `$this->entity` has already been through `buildEntity()`, so its own
   * parameters carry the in-flight submit; only a fresh load reports what is
   * actually stored.
   *
   * @return array<string, array<string, mixed>>
   *   The stored parameters, or an empty map for a new entity.
   */
  private function storedParameters(): array {
    if ($this->entity->isNew()) {
      return [];
    }

    $unchanged = $this->entityTypeManager
      ->getStorage("flowdrop_node_type")
      ->loadUnchanged((string) $this->entity->id());

    return $unchanged instanceof FlowDropNodeTypeInterface ? $unchanged->getParameters() : [];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);

    $this->messenger()->addStatus(
      match ($result) {
        \SAVED_NEW => $this->t("Created %label.", ["%label" => $this->entity->label() ?? '']),
        default => $this->t("Updated %label.", ["%label" => $this->entity->label() ?? '']),
      }
    );

    $form_state->setRedirectUrl($this->entity->toUrl("collection"));
    return $result;
  }

}
