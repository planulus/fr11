<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Form\Trait;

use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Constants\WhenMissing;
use Drupal\flowdrop\Enum\PortDataType;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\NonExecutableNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\StartNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TerminalNodeProcessorInterface;
use Drupal\flowdrop\Utility\PortExposure;

/**
 * Provides form section builders for the node type form.
 *
 * Extracts the render array construction methods for parameters table,
 * outputs table, step indicator, and type display formatting.
 *
 * Requirements for using this trait:
 * - The class must use NodeTypePluginHelperTrait (for schema methods)
 * - The class must have an $entity property of type FlowDropNodeTypeInterface
 * - The class must implement t() for translation
 *
 * @internal This trait is not part of the public API and may change without notice.
 */
trait NodeTypeFormSectionsTrait {

  /**
   * Build the step indicator markup.
   *
   * @param bool $isConfigStep
   *   Whether we're in the configuration step.
   *
   * @return string
   *   The HTML markup for the step indicator.
   */
  protected function buildStepIndicator(bool $isConfigStep): string {
    $step1Class = $isConfigStep ? "step-item step-complete" : "step-item step-current";
    $step2Class = $isConfigStep ? "step-item step-current" : "step-item";

    return '<div class="form-step-indicator">' .
      '<span class="' . $step1Class . '">1. ' . $this->t("Select Plugin") . '</span>' .
      ' <span class="step-separator">&rarr;</span> ' .
      '<span class="' . $step2Class . '">2. ' . $this->t("Configure") . '</span>' .
      "</div>";
  }

  /**
   * Build parameters configuration table.
   *
   * Internal parameters (names starting with "__") are filtered out because
   * they are system-managed and should not be configured by users.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return array<string, mixed>
   *   Render array for the parameters table.
   *
   * @see docs/development/internal-parameters.md
   */
  protected function buildParametersTable(string $pluginId): array {
    $parameterSchema = $this->getPluginParameterSchema($pluginId);
    $entityParameters = $this->entity->getParameters();
    $allProperties = $parameterSchema["properties"] ?? [];

    // Filter out internal parameters (those starting with "__").
    // Internal params like __iterator__, __state__, __messages__, etc.
    // are auto-injected by orchestrator and should not be user-configurable.
    $properties = array_filter(
      $allProperties,
      fn(string $paramName): bool => !str_starts_with($paramName, "__"),
      ARRAY_FILTER_USE_KEY
    );

    $section = [
      "#type" => "fieldset",
      "#title" => $this->t("Parameters (@count)", ["@count" => count($properties)]),
    ];

    $section["description"] = [
      "#type" => "markup",
      "#markup" => '<p class="section-description">' .
      $this->t("Parameters define the inputs this node accepts. Configure how each parameter can receive values:") .
      "</p>",
      "#weight" => -2,
    ];

    // Note when the plugin declares no parameters of its own; the table still
    // renders because the reserved input ports (combined input, trigger) are
    // appended below regardless.
    if (empty($properties)) {
      $section["empty"] = [
        "#markup" => '<em>' . $this->t("This plugin has no parameters of its own.") . "</em>",
        "#weight" => -1,
      ];
    }

    // Build table header with descriptions.
    // The rows are collected in a local: a render array mixes "#property"
    // scalars with child row arrays, so its value type is genuinely mixed
    // rather than the shape inferred from this initialiser.
    /** @var array<string|int, mixed> $parametersTable */
    $parametersTable = [
      "#type" => "table",
      '#colgroups' => [
        [
          [
            'span' => 1,
          ],
          [
            'span' => 5,
            'class' => 'flowdrop--narrow-col',
          ],
          [
            'span' => 1,
            'class' => 'flowdrop--form-col',
          ],
        ],
      ],
      "#header" => [
        $this->t("Parameter"),
        [
          "data" => $this->t("Config"),
          "title" => $this->t("Config: Show in the node's configuration panel. Users can set a static value."),
        ],
        [
          "data" => $this->t("Connectable"),
          "title" => $this->t("Connectable: Offer this parameter as an input port. Users can connect other nodes to provide dynamic values."),
        ],
        [
          "data" => $this->t("Exposed"),
          "title" => $this->t("Exposed: The default exposure of the input port. When off, the port ships hidden on the canvas and an author must opt in per workflow. Only applies when Connectable is on."),
        ],
        [
          "data" => $this->t("Req'd"),
          "title" => $this->t("Req'd: A value must be provided, either via configuration or connection."),
        ],
        [
          "data" => $this->t("If missing"),
          "title" => $this->t("If missing: What it means when a required parameter gets no value. Fail: the node fails. Skip: the node is skipped, as an untaken branch is, and so is everything that depends on it. Only applies when Req'd is on."),
        ],
        $this->t("Default"),
      ],
      "#empty" => $this->t("No parameters defined."),
      "#attributes" => ["class" => ["parameters-table"]],
    ];

    // Add legend below header. Each setting names where a value can come
    // from; the resolution note explains the order they win in at runtime.
    $section["legend"] = [
      "#type" => "markup",
      "#markup" => '<div class="table-legend">' .
      '<span><strong>' . $this->t("Config:") . '</strong> ' . $this->t("tick to expose the corresponding parameter in the workflow config panel, so an author can set a value (per workflow)") . '</span>' .
      '<span><strong>' . $this->t("Connectable:") . '</strong> ' . $this->t("tick to offer the corresponding parameter as an input port, so a connected node can supply a value fresh each run (per run)") . '</span>' .
      '<span><strong>' . $this->t("Exposed:") . '</strong> ' . $this->t("tick to have the input port exposed on the canvas by default; untick to ship it hidden until an author opts in per workflow (only applies while Connectable is on)") . '</span>' .
      '<span><strong>' . $this->t("Req'd:") . '</strong> ' . $this->t("tick to require a value when the node runs (from any source above)") . '</span>' .
      '<span><strong>' . $this->t("If missing:") . '</strong> ' . $this->t("what a required parameter with no value means: Fail fails the node; Skip leaves the node and everything that depends on it out of the run (only applies while Req'd is on)") . '</span>' .
      '<span><strong>' . $this->t("Default:") . '</strong> ' . $this->t("the fallback value used everywhere this node appears, when nothing else supplies one (global)") . '</span>' .
      '<span><strong>' . $this->t("reserved") . '</strong> ' . $this->t("rows are system ports (combined input, trigger) — not plugin parameters; always-present ones let you set only their default exposure") . '</span>' .
      "</div>" .
      '<p class="table-legend__resolution">' .
      $this->t("Together these are the node's value contract. When the node runs, FlowDrop uses the first value it finds, in this order: a connected port (per run) wins first, then the value saved on the workflow (per workflow), and finally the Default (global). So the Default is only used as a fallback when neither a connection nor a workflow value is provided.") .
      "</p>",
      "#weight" => -1,
    ];

    foreach ($properties as $paramName => $paramSchema) {
      $entityConfig = $entityParameters[$paramName] ?? [];
      // The three authoring-flag defaults a plugin may suggest, read from
      // the property itself. They used to be read from a NESTED `flowdrop`
      // key — which no plugin in the tree has ever written — while twenty-odd
      // properties wrote `connectable` and `configurable` FLAT, where nothing
      // read them. A reader with no writer and a writer with no reader, for
      // the same three flags. The flat spelling wins because it is the one
      // that exists in the declarations; the nesting is gone.
      // Check for hidden parameters (SCH-4).
      $isHiddenParameter = PortExposure::isHiddenParameter($paramSchema);

      // Check for readOnly parameters (JSON Schema standard).
      // readOnly parameters show the default value but cannot be edited.
      $isReadOnlyParameter = ($paramSchema["readOnly"] ?? FALSE) === TRUE;

      // Config-schema-only parameters (dynamicInputs, dynamicOutputs,
      // branches) are always routed to configSchema by the API layer.
      // Lock their checkboxes to reflect this — configurable is forced on,
      // connectable is forced off.
      $isConfigSchemaOnly = in_array($paramName, ReservedName::configSchemaOnlyParams(), TRUE);

      // Type display - handle array types (e.g., ["string", "null"] for
      // nullable).
      $typeDisplay = $this->formatTypeDisplay($paramSchema["type"] ?? PortDataType::SINK->value);
      if (isset($paramSchema["enum"])) {
        $typeDisplay .= " (enum)";
      }

      // Combined name and type in first column.
      $nameMarkup = '<strong>' . Html::escape($paramName) . '</strong> <code>' . Html::escape($typeDisplay) . "</code>";
      if ($isConfigSchemaOnly) {
        $nameMarkup .= ' <em class="form-item--disabled">(' . $this->t("config only") . ")</em>";
      }
      elseif ($isHiddenParameter) {
        $nameMarkup .= ' <em class="form-item--disabled">(' . $this->t("auto-injected") . ")</em>";
      }
      elseif ($isReadOnlyParameter) {
        $nameMarkup .= ' <em class="form-item--disabled">(' . $this->t("read-only") . ")</em>";
      }
      if (!empty($paramSchema["title"]) && $paramSchema["title"] !== $paramName) {
        $nameMarkup .= '<br><small>' . Html::escape($paramSchema["title"]) . "</small>";
      }

      // The row is collected in a local and assigned as one unit, so the
      // cells stay typed while the table itself remains mixed-valued.
      $row = [];
      $row["name"] = [
        "#type" => "item",
        "#markup" => $nameMarkup,
      ];

      $row["configurable"] = [
        "#type" => "checkbox",
        "#title" => "",
        "#title_display" => "invisible",
        "#default_value" => $entityConfig["configurable"] ?? $paramSchema["configurable"] ?? FALSE,
        "#disabled" => $isHiddenParameter,
      ];

      $connectableDefault = $isConfigSchemaOnly ? FALSE : ($entityConfig["connectable"] ?? $paramSchema["connectable"] ?? FALSE);
      $row["connectable"] = [
        "#type" => "checkbox",
        "#title" => "",
        "#title_display" => "invisible",
        "#default_value" => $connectableDefault,
        "#disabled" => $isHiddenParameter || $isConfigSchemaOnly,
      ];

      // Default port exposure. Only meaningful when the parameter is an input
      // port (connectable), so it is gated on the Connectable checkbox: enabled
      // only while that is ticked, and — because a disabled checkbox is not
      // submitted — cleared to unchecked otherwise. The default follows a saved
      // value first; with none, it mirrors the platform default (exposed unless
      // the schema declares `x-exposed-by-default: false`) only when the port
      // is shown, and reads unchecked when it is not — so disabled rows never
      // show a greyed-out tick for a port that does not exist.
      $connectableSelector = ':input[name="parameters[' . $paramName . '][connectable]"]';
      $row["exposed_by_default"] = [
        "#type" => "checkbox",
        "#title" => "",
        "#title_display" => "invisible",
        "#default_value" => $entityConfig["exposed_by_default"] ?? ($connectableDefault ? PortExposure::isExposedByDefault($paramSchema) : FALSE),
        "#disabled" => $isHiddenParameter || $isConfigSchemaOnly,
        "#states" => [
          "enabled" => [
            $connectableSelector => ["checked" => TRUE],
          ],
        ],
      ];

      $row["required"] = [
        "#type" => "checkbox",
        "#title" => "",
        "#title_display" => "invisible",
        "#default_value" => $entityConfig["required"] ?? $paramSchema["required"] ?? FALSE,
        "#disabled" => $isHiddenParameter,
      ];

      // What a missing required value means (spec CFG-20). Gated on Req'd the
      // way Exposed is gated on Connectable: enabled only while it is ticked,
      // and a disabled select is not submitted, so a non-required parameter
      // saves without the flag.
      $requiredSelector = ':input[name="parameters[' . $paramName . '][required]"]';
      $row[WhenMissing::KEY] = [
        "#type" => "select",
        "#title" => $this->t("If missing"),
        "#title_display" => "invisible",
        "#options" => [
          WhenMissing::FAIL => $this->t("Fail"),
          WhenMissing::SKIP => $this->t("Skip"),
        ],
        "#default_value" => WhenMissing::of($entityConfig),
        "#disabled" => $isHiddenParameter,
        "#states" => [
          "enabled" => [
            $requiredSelector => ["checked" => TRUE],
          ],
        ],
      ];

      // Default value field.
      $row["default"] = $this->buildCompactDefaultField(
        $paramName,
        $paramSchema,
        $entityConfig["default"] ?? $paramSchema["default"] ?? NULL
      );
      // Disable default field for hidden and readOnly parameters.
      $row["default"]["#disabled"] = $isHiddenParameter || $isReadOnlyParameter;

      $parametersTable[$paramName] = $row;
    }

    // Reserved input ports: the combined input port (opt-in) and — unless this
    // is a start node — the trigger input. They are not plugin parameters, so
    // they sit at the bottom as badged, special rows: the combined port offers
    // Connectable + Exposed, the always-present trigger only Exposed.
    $kind = $this->reservedPortNodeKind($pluginId);

    $this->appendReservedParameterRow(
      $parametersTable,
      ReservedName::PORT_INPUT,
      $this->t("Combined input"),
      $this->t("A single port that delivers every connectable input at once. If both this and an individual port are connected, the individual one wins."),
      connectableDefault: $this->entity->isUnifiedInputExposed(),
      connectableLocked: FALSE,
      exposedByDefault: $this->entity->isReservedPortExposedByDefault(ReservedName::PORT_INPUT),
    );

    if (!$kind["start"]) {
      $this->appendReservedParameterRow(
        $parametersTable,
        ReservedName::PORT_TRIGGER,
        $this->t("Trigger"),
        $this->t("Incoming flow-control signal. Always shown on every node that has it."),
        connectableDefault: TRUE,
        connectableLocked: TRUE,
        exposedByDefault: TRUE,
      );
      $this->lockReservedExposure($parametersTable, ReservedName::PORT_TRIGGER);
    }

    // The loopback input exists on every node that can be re-entered, so its
    // gating mirrors the metadata injection exactly: not on start nodes, not on
    // terminal nodes, not on non-executable ones — and not when the plugin
    // declares its own `loop_back`, which is the same precedence the injection
    // applies. Those three types (foreach, reason, memory_read) already have an
    // ordinary parameter row above; overwriting it with a reserved row here
    // would drop its stored connectable/exposure config on the next save.
    $pluginDeclaresLoopBack = isset($parametersTable[ReservedName::PORT_LOOPBACK]);

    if (!$kind["start"] && !$kind["terminal"] && $kind["executable"] && !$pluginDeclaresLoopBack) {
      $this->appendReservedParameterRow(
        $parametersTable,
        ReservedName::PORT_LOOPBACK,
        $this->t("Loop back"),
        $this->t("Re-entry signal for loops. Always present; only its default exposure is configurable. Loops run on the pipeline engine — a loopback drawn on a synchronous run is inert."),
        connectableDefault: TRUE,
        connectableLocked: TRUE,
        exposedByDefault: $this->entity->isReservedPortExposedByDefault("loop_back_input"),
      );
    }

    $section["parameters"] = $parametersTable;

    return $section;
  }

  /**
   * Build a compact default value field.
   *
   * @param string $paramName
   *   The parameter name.
   * @param array<string, mixed> $paramSchema
   *   The parameter schema.
   * @param mixed $defaultValue
   *   The current default value.
   *
   * @return array<string, mixed>
   *   Render array for the default value field.
   */
  protected function buildCompactDefaultField(string $paramName, array $paramSchema, mixed $defaultValue): array {
    $type = $paramSchema["type"] ?? "string";

    $field = [
      "#title" => "",
      "#title_display" => "invisible",
    ];

    switch ($type) {
      case "trigger":
        break;

      case "boolean":
        $field["#type"] = "checkbox";
        $field["#default_value"] = (bool) $defaultValue;
        break;

      case "integer":
      case "number":
        $field["#type"] = "number";
        $field["#default_value"] = $defaultValue;
        $field["#size"] = 8;
        $field["#step"] = $type === "integer" ? 1 : "any";
        if (isset($paramSchema["minimum"])) {
          $field["#min"] = $paramSchema["minimum"];
        }
        if (isset($paramSchema["maximum"])) {
          $field["#max"] = $paramSchema["maximum"];
        }
        break;

      case "string":
        if (is_array($paramSchema["enum"] ?? NULL)) {
          $enum = array_filter(
            self::arrayValue($paramSchema["enum"]),
            static fn(mixed $option): bool => is_int($option) || is_string($option),
          );
          $field["#type"] = "select";
          $field["#options"] = array_combine($enum, $enum);
          $field["#default_value"] = $defaultValue;
          $field["#empty_option"] = "";
        }
        elseif (isset($paramSchema["format"]) && $paramSchema["format"] === "multiline") {
          $field["#type"] = "textarea";
          $field["#default_value"] = $defaultValue;
        }
        elseif (isset($paramSchema["format"]) && $paramSchema["format"] === "markdown") {
          $field["#type"] = "textarea";
          $field["#default_value"] = $defaultValue;
        }
        else {
          $field["#type"] = "textfield";
          $field["#default_value"] = $defaultValue;
          $field["#size"] = 20;
        }
        break;

      case "array":
      case "object":
        $field["#type"] = "textarea";
        // Handle arrays, stdClass objects, other objects by encoding to JSON.
        if (is_array($defaultValue) || is_object($defaultValue)) {
          $field["#default_value"] = json_encode($defaultValue);
        }
        else {
          $field["#default_value"] = is_string($defaultValue) ? $defaultValue : "";
        }
        $field["#size"] = 20;
        $field["#placeholder"] = $type === "array" ? "[]" : "{}";
        break;

      default:
        $field["#type"] = "textarea";
        $field["#default_value"] = is_scalar($defaultValue) ? $defaultValue : "";
        $field["#size"] = 20;
        break;
    }

    return $field;
  }

  /**
   * Build outputs configuration table.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return array<string, mixed>
   *   Render array for the outputs table.
   */
  protected function buildOutputsTable(string $pluginId): array {
    $outputSchema = $this->getPluginOutputSchema($pluginId);
    $entityOutputs = $this->entity->getOutputs();
    $properties = self::arrayValue($outputSchema["properties"] ?? NULL);

    $section = [
      "#type" => "fieldset",
      "#title" => $this->t("Outputs (@count)", ["@count" => count($properties)]),
    ];

    $section["description"] = [
      "#type" => "markup",
      "#markup" => '<p class="section-description">' .
      $this->t("Outputs define the data this node produces. Control which outputs appear as connection ports:") .
      "</p>",
    ];

    // Note when the plugin declares no outputs of its own; the table still
    // renders because the reserved output ports (combined output, tool, error,
    // trigger) are appended below regardless.
    if (empty($properties)) {
      $section["empty"] = [
        "#markup" => '<em>' . $this->t("This plugin has no outputs of its own.") . "</em>",
      ];
    }

    $section["legend"] = [
      "#type" => "markup",
      "#markup" => '<div class="table-legend">' .
      '<span><strong>' . $this->t("Connectable:") . '</strong> ' . $this->t("offer this output as a port that can connect to other nodes") . '</span>' .
      '<span><strong>' . $this->t("Exposed:") . '</strong> ' . $this->t("tick to have the output port exposed on the canvas by default; untick to ship it hidden until an author opts in per workflow (only applies while Connectable is on)") . '</span>' .
      '<span><strong>' . $this->t("reserved") . '</strong> ' . $this->t("rows are system ports (combined output, tool, error, trigger) — not plugin outputs; always-present ones let you set only their default exposure") . '</span>' .
      "</div>",
    ];

    // The rows are collected in a local: a render array mixes "#property"
    // scalars with child row arrays, so its value type is genuinely mixed
    // rather than the shape inferred from this initialiser.
    /** @var array<string|int, mixed> $outputsTable */
    $outputsTable = [
      "#type" => "table",
      "#header" => [
        $this->t("Output"),
        [
          "data" => $this->t("Connectable"),
          "title" => $this->t("Connectable: Offer this output as a port. When unchecked, this output is not emitted as a port in the workflow editor."),
        ],
        [
          "data" => $this->t("Exposed"),
          "title" => $this->t("Exposed: The default exposure of the output port. When off, the port ships hidden on the canvas and an author must opt in per workflow. Only applies when Connectable is on."),
        ],
      ],
      "#empty" => $this->t("No outputs defined."),
      "#attributes" => ["class" => ["outputs-table"]],
    ];

    foreach ($properties as $outputName => $outputDef) {
      $outputName = (string) $outputName;
      /** @var array<string, mixed> $outputDef */
      $outputDef = self::arrayValue($outputDef);
      $entityConfig = $entityOutputs[$outputName] ?? [];

      // The row is collected in a local and assigned as one unit, so the
      // cells stay typed while the table itself remains mixed-valued.
      $row = [];

      // Combined name and type in first column.
      // Handle array types (e.g., ["string", "null"] for nullable).
      $outputTypeDisplay = $this->formatTypeDisplay($outputDef["type"] ?? PortDataType::SINK->value);
      $outputTitle = $outputDef["title"] ?? NULL;
      $row["name"] = [
        "#type" => "item",
        "#markup" => '<strong>' . Html::escape($outputName) . '</strong> <code>' . Html::escape($outputTypeDisplay) . "</code>" .
        (is_string($outputTitle) && !empty($outputTitle) && $outputTitle !== $outputName
            ? '<br><small>' . Html::escape($outputTitle) . "</small>"
            : ""),
      ];

      $exposedDefault = $entityConfig["exposed"] ?? TRUE;
      $row["exposed"] = [
        "#type" => "checkbox",
        "#title" => "",
        "#title_display" => "invisible",
        "#default_value" => $exposedDefault,
      ];

      // Default port exposure. Only meaningful when the output port is shown,
      // so it is gated on the Connectable checkbox: enabled only while that is
      // ticked, and — because a disabled checkbox is not submitted — cleared to
      // unchecked otherwise. The default follows a saved value first; with
      // none, it mirrors the platform default (exposed unless the schema
      // declares `x-exposed-by-default: false`) only when the port is shown,
      // and reads unchecked when it is not — so disabled rows never show a
      // greyed-out tick for a port that does not exist.
      $exposedSelector = ':input[name="outputs[' . $outputName . '][exposed]"]';
      $row["exposed_by_default"] = [
        "#type" => "checkbox",
        "#title" => "",
        "#title_display" => "invisible",
        "#default_value" => $entityConfig["exposed_by_default"] ?? ($exposedDefault ? PortExposure::isExposedByDefault($outputDef) : FALSE),
        "#states" => [
          "enabled" => [
            $exposedSelector => ["checked" => TRUE],
          ],
        ],
      ];

      $outputsTable[$outputName] = $row;
    }

    // Reserved output ports appended as badged, special rows: the combined
    // output and tool ports (opt-in, so Connectable + Exposed), plus the
    // always-present error (executable nodes) and trigger (non-terminal nodes),
    // which offer only Exposed.
    $kind = $this->reservedPortNodeKind($pluginId);

    $this->appendReservedOutputRow(
      $outputsTable,
      ReservedName::PORT_OUTPUT,
      $this->t("Combined output"),
      $this->t("A single port that carries every exposed output at once, alongside the individual output ports."),
      connectableDefault: $this->entity->isUnifiedOutputExposed(),
      connectableLocked: FALSE,
      exposedByDefault: $this->entity->isReservedPortExposedByDefault(ReservedName::PORT_OUTPUT),
    );

    $this->appendReservedOutputRow(
      $outputsTable,
      ReservedName::PORT_TOOL,
      $this->t("Tool"),
      $this->t("Exposes this node as a callable tool for tool-aware consumers (agents), directly or through a ToolBox. Note: arguments supplied by the model take precedence over values configured on the node instance."),
      connectableDefault: $this->entity->isToolExposed(),
      connectableLocked: FALSE,
      exposedByDefault: $this->entity->isReservedPortExposedByDefault(ReservedName::PORT_TOOL),
    );

    if ($kind["executable"]) {
      $this->appendReservedOutputRow(
        $outputsTable,
        ReservedName::PORT_ERROR,
        $this->t("Error"),
        $this->t("Emitted when this node fails. Always present; only its default exposure is configurable. Wire it to route failures instead of failing the run."),
        connectableDefault: TRUE,
        connectableLocked: TRUE,
        exposedByDefault: $this->entity->isReservedPortExposedByDefault(ReservedName::PORT_ERROR),
      );
    }

    if (!$kind["terminal"]) {
      $this->appendReservedOutputRow(
        $outputsTable,
        ReservedName::PORT_TRIGGER,
        $this->t("Trigger"),
        $this->t("Outgoing flow-control signal, emitted when this node completes. Always shown on every node that has it."),
        connectableDefault: TRUE,
        connectableLocked: TRUE,
        exposedByDefault: TRUE,
      );
      $this->lockReservedExposure($outputsTable, ReservedName::PORT_TRIGGER);
    }

    $section["outputs"] = $outputsTable;

    return $section;
  }

  /**
   * Resolve the reserved-port-relevant kind flags for a plugin.
   *
   * Uses cheap static class checks (no instantiation) mirroring the runtime
   * gating in NodeMetadataResolver: the trigger input is suppressed on start
   * nodes, the trigger output on terminal nodes, and the error output on
   * non-executable nodes.
   *
   * @param string $pluginId
   *   The executor plugin ID.
   *
   * @return array{executable: bool, start: bool, terminal: bool}
   *   Flags describing which reserved ports apply to this plugin.
   */
  protected function reservedPortNodeKind(string $pluginId): array {
    $definition = $this->getPluginDefinition($pluginId);
    $class = $definition["class"] ?? NULL;
    $isSubclass = fn(string $interface): bool => is_string($class) && is_subclass_of($class, $interface);

    return [
      "executable" => !$isSubclass(NonExecutableNodeProcessorInterface::class),
      "start" => $isSubclass(StartNodeProcessorInterface::class),
      "terminal" => $isSubclass(TerminalNodeProcessorInterface::class),
    ];
  }

  /**
   * Append a reserved input port row to the parameters table.
   *
   * @param array<string|int, mixed> $table
   *   The parameters table render array, modified in place.
   * @param string $key
   *   The reserved-port row key (a ReservedName port constant).
   * @param string $label
   *   The human-readable port label.
   * @param string $description
   *   A short description shown under the label.
   * @param bool $connectableDefault
   *   Default state of the Connectable checkbox.
   * @param bool $connectableLocked
   *   When TRUE the port is always present (Connectable is ticked + disabled)
   *   and only Exposed is editable.
   * @param bool $exposedByDefault
   *   Default state of the Exposed checkbox.
   */
  protected function appendReservedParameterRow(array &$table, string $key, string|TranslatableMarkup $label, string|TranslatableMarkup $description, bool $connectableDefault, bool $connectableLocked, bool $exposedByDefault): void {
    $cells = $this->reservedPortCells($key, $label, $description, $connectableDefault, $connectableLocked, $exposedByDefault, "parameters", "connectable");
    // Assemble in header order: name, Config, Connectable, Exposed, Req'd,
    // If missing, Default. Config / Req'd / If missing / Default do not apply
    // to a reserved port, so they render as muted placeholders.
    $table[$key] = [
      "#attributes" => ["class" => ["flowdrop-reserved-port-row"]],
      "name" => $cells["name"],
      "configurable" => $this->reservedPortNaCell(),
      "connectable" => $cells["connectable"],
      "exposed_by_default" => $cells["exposed_by_default"],
      "required" => $this->reservedPortNaCell(),
      WhenMissing::KEY => $this->reservedPortNaCell(),
      "default" => $this->reservedPortNaCell(),
    ];
  }

  /**
   * Append a reserved output port row to the outputs table.
   *
   * @param array<string|int, mixed> $table
   *   The outputs table render array, modified in place.
   * @param string $key
   *   The reserved-port row key (a ReservedName port constant).
   * @param string $label
   *   The human-readable port label.
   * @param string $description
   *   A short description shown under the label.
   * @param bool $connectableDefault
   *   Default state of the Connectable checkbox.
   * @param bool $connectableLocked
   *   When TRUE the port is always present (Connectable is ticked + disabled)
   *   and only Exposed is editable.
   * @param bool $exposedByDefault
   *   Default state of the Exposed checkbox.
   */
  protected function appendReservedOutputRow(array &$table, string $key, string|TranslatableMarkup $label, string|TranslatableMarkup $description, bool $connectableDefault, bool $connectableLocked, bool $exposedByDefault): void {
    // The outputs table stores the "Connectable" column under the `exposed`
    // key (its existing field name).
    $cells = $this->reservedPortCells($key, $label, $description, $connectableDefault, $connectableLocked, $exposedByDefault, "outputs", "exposed");
    $table[$key] = [
      "#attributes" => ["class" => ["flowdrop-reserved-port-row"]],
      "name" => $cells["name"],
      "exposed" => $cells["connectable"],
      "exposed_by_default" => $cells["exposed_by_default"],
    ];
  }

  /**
   * Shows a reserved row's exposure as always on, read-only.
   *
   * For ports nothing can hide (PortExposure::isLocked()). The disabled
   * checkbox is not submitted, and the submit handler does not store it.
   *
   * @param array<int|string, mixed> $table
   *   The table holding the row.
   * @param string $key
   *   The row key.
   */
  protected function lockReservedExposure(array &$table, string $key): void {
    $row = $table[$key] ?? NULL;
    if (!is_array($row) || !is_array($row["exposed_by_default"] ?? NULL)) {
      return;
    }
    $cell = $row["exposed_by_default"];
    $attributes = is_array($cell["#attributes"] ?? NULL) ? $cell["#attributes"] : [];
    $attributes["title"] = $this->t("Always shown on every node that has it.");
    $cell["#default_value"] = TRUE;
    $cell["#disabled"] = TRUE;
    $cell["#attributes"] = $attributes;
    $row["exposed_by_default"] = $cell;
    $table[$key] = $row;
  }

  /**
   * Build the shared cells of a reserved-port row (name, Connectable, Exposed).
   *
   * @param string $key
   *   The reserved-port row key (the form value name segment).
   * @param string $label
   *   The human-readable port label.
   * @param string $description
   *   A short description shown under the label.
   * @param bool $connectableDefault
   *   Default state of the Connectable checkbox.
   * @param bool $connectableLocked
   *   When TRUE the Connectable checkbox is ticked + disabled (always present).
   * @param bool $exposedByDefault
   *   Default state of the Exposed checkbox.
   * @param string $tree
   *   The form tree name ("parameters" or "outputs"), used for #states.
   * @param string $connectableColumn
   *   The column key of the Connectable checkbox ("connectable" or "exposed"),
   *   which forms the #states selector.
   *
   * @return array{name: array<string, mixed>, connectable: array<string, mixed>, exposed_by_default: array<string, mixed>}
   *   The three shared cells; callers place them into the table in the column
   *   order of their table's header.
   */
  protected function reservedPortCells(string $key, string|TranslatableMarkup $label, string|TranslatableMarkup $description, bool $connectableDefault, bool $connectableLocked, bool $exposedByDefault, string $tree, string $connectableColumn): array {
    $name = [
      "#type" => "item",
      "#markup" => '<strong>' . Html::escape((string) $label) . '</strong> '
      . '<span class="flowdrop-port-badge flowdrop-port-badge--reserved">' . $this->t("reserved") . '</span>'
      . '<br><small>' . Html::escape((string) $description) . "</small>",
    ];

    $connectable = [
      "#type" => "checkbox",
      "#title" => "",
      "#title_display" => "invisible",
      "#default_value" => $connectableDefault,
      "#disabled" => $connectableLocked,
    ];
    if ($connectableLocked) {
      // Always-present ports (error, trigger): communicate the locked state.
      $connectable["#attributes"] = ["title" => $this->t("Always present on this node; cannot be turned off.")];
    }

    $exposed = [
      "#type" => "checkbox",
      "#title" => "",
      "#title_display" => "invisible",
      "#default_value" => $connectableLocked ? $exposedByDefault : ($connectableDefault ? $exposedByDefault : FALSE),
    ];
    // For opt-in ports, Exposed only applies while Connectable is ticked; gate
    // it the same way as schema-derived port rows. Locked ports are always
    // present, so Exposed stays enabled.
    if (!$connectableLocked) {
      $selector = ':input[name="' . $tree . '[' . $key . '][' . $connectableColumn . ']"]';
      $exposed["#states"] = [
        "enabled" => [
          $selector => ["checked" => TRUE],
        ],
      ];
    }

    return [
      "name" => $name,
      "connectable" => $connectable,
      "exposed_by_default" => $exposed,
    ];
  }

  /**
   * A muted placeholder cell for table columns that do not apply.
   *
   * @return array<string, mixed>
   *   Render array rendering an em dash.
   */
  protected function reservedPortNaCell(): array {
    return [
      "#markup" => '<span class="flowdrop--na" aria-hidden="true">&mdash;</span>',
    ];
  }

  /**
   * Format a JSON Schema type for display.
   *
   * Handles array types like ["string", "null"] for nullable fields. An
   * absent or unreadable type shows the sink — the same answer the resolver
   * derives, the served `defaultDataType` and the launch boundary now give
   * (SCH-35). This display was already right; it was the other six readers
   * that disagreed with it.
   *
   * @param mixed $type
   *   The type value from JSON Schema (string or array).
   *
   * @return string
   *   A formatted string representation of the type.
   */
  protected function formatTypeDisplay(mixed $type): string {
    if (is_array($type)) {
      // Filter out "null" and join remaining types.
      $types = array_filter($type, static fn(mixed $t): bool => is_string($t) && $t !== "null");
      $formatted = implode("|", $types);
      // Add nullable indicator if "null" was in the array.
      if (in_array("null", $type, TRUE)) {
        $formatted .= "?";
      }
      return $formatted ?: "mixed";
    }

    return is_string($type) ? $type : "mixed";
  }

}
