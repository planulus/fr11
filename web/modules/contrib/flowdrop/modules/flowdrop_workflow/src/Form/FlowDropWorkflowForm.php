<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Service\WorkflowDriftDetectorInterface;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\flowdrop_workflow\Utility\SchemaFragmentChecker;

/**
 * FlowDropWorkflow form.
 *
 * @property \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $entity
 *
 * @phpstan-import-type WorkflowInputPortArray from \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
 * @phpstan-import-type WorkflowOutputPortArray from \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropWorkflowForm extends EntityForm {

  /**
   * Returns the shared workflow validator service.
   *
   * Constructor-injected services don't survive form_state cache
   * deserialization (DependencySerializationTrait can't track them on
   * promoted properties), so we fetch from the container on demand.
   */
  private function validator(): WorkflowValidatorInterface {
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Container fetch is intentional; see method docblock.)
    return \Drupal::service('flowdrop_workflow.validator');
  }

  /**
   * Returns the drift detector service.
   */
  private function driftDetector(): WorkflowDriftDetectorInterface {
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Container fetch is intentional; see validator() docblock.)
    return \Drupal::service('flowdrop_workflow.drift_detector');
  }

  /**
   * Returns the node metadata resolver service.
   */
  private function metadataResolver(): NodeMetadataResolver {
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Container fetch is intentional; see validator() docblock.)
    return \Drupal::service('flowdrop_node_type.metadata_resolver');
  }

  /**
   * Returns the node processor plugin manager.
   */
  private function pluginManager(): FlowDropNodeProcessorPluginManager {
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Container fetch is intentional; see validator() docblock.)
    return \Drupal::service('flowdrop.node_processor_plugin_manager');
  }

  /**
   * Stored nodes re-enriched with fresh metadata for read-time display.
   *
   * The exposure UI reads ports and node names from `data.metadata`, which slim
   * storage no longer persists; re-inject them from the live node type so the
   * port pickers and labels keep rendering. User config/label are untouched.
   *
   * @return array<int, array<string, mixed>>
   *   The enriched stored nodes.
   */
  private function enrichedNodes(): array {
    return $this->metadataResolver()->enrichNodes($this->entity->getNodes());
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
    if (!$this->entity instanceof FlowDropWorkflowInterface) {
      return [];
    }

    /** @var array<string, mixed> $form */
    $form = parent::form($form, $form_state);

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#maxlength' => 255,
      '#default_value' => $this->entity->label(),
      '#required' => TRUE,
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $this->entity->id(),
      '#machine_name' => [
        'exists' => [FlowDropWorkflow::class, 'load'],
      ],
      '#disabled' => !$this->entity->isNew(),
    ];

    $form['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#default_value' => $this->entity->status(),
    ];

    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#default_value' => $this->entity->getDescription(),
      '#maxlength' => 1000,
      '#maxlength_js' => TRUE,
    ];

    if (!$this->entity->isNew()) {
      $this->buildSchemaFieldset($form, $form_state);
    }

    return $form;
  }

  /**
   * Builds the Schema fieldset (input/output exposure maps).
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function buildSchemaFieldset(array &$form, FormStateInterface $form_state): void {
    $form['schema'] = [
      '#type' => 'details',
      '#title' => $this->t('Schema'),
      '#description' => $this->t('Declare typed inputs and outputs for callers of this workflow.'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $this->buildDriftBanner($form['schema'], $form_state);
    $this->buildStaleExamplesNotice($form['schema']);
    foreach (['input' => $this->t('Input'), 'output' => $this->t('Output')] as $side => $sideLabel) {
      $form['schema'][$side] = [
        '#type' => 'fieldset',
        '#title' => $this->t('@side schema', ['@side' => $sideLabel]),
        '#tree' => TRUE,
      ];

      $form['schema'][$side]['wrapper'] = [
        '#type' => 'container',
        '#attributes' => ['id' => "edit-schema-{$side}-wrapper"],
      ];

      $this->buildExposureTable($form['schema'][$side]['wrapper'], $form_state, $side);
    }
  }

  /**
   * Builds the drift warning banner.
   *
   * @param array<string, mixed> $container
   *   The render array to attach the banner to.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function buildDriftBanner(array &$container, FormStateInterface $form_state): void {
    if ($this->entity->getInputPorts() === [] && $this->entity->getOutputPorts() === []) {
      return;
    }
    $drifted = $this->driftDetector()->detectDrift($this->entity);
    if ($drifted === []) {
      return;
    }
    $container['drift_warning'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['messages', 'messages--warning']],
      'message' => [
        '#markup' => $this->formatPlural(
          count($drifted),
          '1 exposed port has changed since this workflow was last published. Check "Refresh schema" and save to publish a new schema version.',
          '@count exposed ports have changed since this workflow was last published. Check "Refresh schema" and save to publish a new schema version.',
        ),
      ],
      'refresh' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Refresh schema on next save'),
        '#default_value' => FALSE,
        '#tree' => FALSE,
        '#parents' => ['schema_refresh_forced'],
      ],
    ];
  }

  /**
   * Warns when a stored input example no longer matches its port's data type.
   *
   * A source port whose type changed can leave author examples stale; surface
   * that so the author revisits and re-saves rather than shipping a misleading
   * contract.
   *
   * @param array<string, mixed> $container
   *   The schema render array to attach the notice to.
   */
  protected function buildStaleExamplesNotice(array &$container): void {
    $stale = 0;
    foreach ($this->entity->getInputPorts() as $entry) {
      $examples = $entry['examples'] ?? [];
      if (!is_array($examples) || $examples === []) {
        continue;
      }
      $dataType = $this->getPortDataType('input', $entry['node_id'] ?? '', $entry['port'] ?? '');
      foreach ($examples as $value) {
        if (!self::exampleMatchesType($value, $dataType)) {
          $stale++;
          break;
        }
      }
    }
    if ($stale === 0) {
      return;
    }
    $container['stale_examples'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['messages', 'messages--warning']],
      'message' => [
        '#markup' => $this->formatPlural(
          $stale,
          '1 exposed input has an example that no longer matches its port type. Open it, fix the example, and save.',
          '@count exposed inputs have examples that no longer match their port type. Open each, fix the example, and save.',
        ),
      ],
    ];
  }

  /**
   * Builds the exposure table for one side (input or output).
   *
   * @param array<string, mixed> $container
   *   The render array to attach the table to.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param 'input'|'output' $side
   *   The exposure side.
   */
  protected function buildExposureTable(array &$container, FormStateInterface $form_state, string $side): void {
    $entries = $this->schemaEntries($form_state, $side);
    // Mirror to storage on first build so static AJAX submit handlers can
    // read/append without re-loading from the entity.
    if ($form_state->get("schema_{$side}_entries") === NULL) {
      $form_state->set("schema_{$side}_entries", $entries);
    }
    $availableNodePorts = $this->getAvailableNodePorts($side, $entries);

    $container['entries'] = [
      '#type' => 'container',
    ];

    if ($entries === []) {
      $container['entries']['empty'] = [
        '#markup' => '<p>' . $this->t('No @side ports exposed yet.', ['@side' => $side]) . '</p>',
      ];
    }
    elseif ($side === 'input') {
      // Inputs get a per-entry progressive-disclosure panel so an author can
      // attach title/description/examples without widening the table into an
      // unreadable grid. Outputs stay a compact table (no author metadata).
      $this->buildInputEntryPanels($container['entries'], $entries);
    }
    else {
      $container['entries']['rows'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Node'),
          $this->t('Port'),
          $this->t('Type'),
          $this->t('Exposed name'),
          $this->t('Operations'),
        ],
      ];

      foreach ($entries as $index => $entry) {
        $row = [];
        $row['node'] = [
          '#markup' => $this->t('@label (@id)', [
            '@label' => $this->getNodeLabel($entry['node_id']),
            '@id' => $entry['node_id'],
          ]),
        ];
        $row['port'] = [
          '#markup' => $entry['port'],
        ];
        $row['type'] = [
          '#markup' => $this->getPortDataType($side, $entry['node_id'], $entry['port']) ?: '—',
        ];
        $row['name'] = [
          '#type' => 'textfield',
          '#title' => $this->t('Exposed name'),
          '#title_display' => 'invisible',
          '#default_value' => $entry['name'],
          '#size' => 30,
          '#maxlength' => 64,
          '#parents' => ['schema', $side, 'wrapper', 'entries', 'rows', $index, 'name'],
        ];
        $row['operations'] = [
          '#type' => 'submit',
          '#value' => $this->t('Remove'),
          '#name' => "schema_{$side}_remove_{$index}",
          '#submit' => [[static::class, 'ajaxRemoveEntry']],
          '#limit_validation_errors' => [],
          '#ajax' => [
            'callback' => [static::class, 'ajaxReplaceEntriesWrapper'],
            'wrapper' => "edit-schema-{$side}-wrapper",
          ],
          '#schema_side' => $side,
          '#schema_index' => $index,
        ];
        $container['entries']['rows'][$index] = $row;
      }
    }

    // Add-port row.
    $container['add'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form-inline']],
    ];

    if ($availableNodePorts === []) {
      $container['add']['empty'] = [
        '#markup' => '<p>' . $this->t('All eligible ports have been exposed.') . '</p>',
      ];
      return;
    }

    $container['add']['port'] = [
      '#type' => 'select',
      '#title' => $this->t('Select a Port to expose'),
      '#options' => $availableNodePorts,
      '#empty_option' => $this->t('- Select a port -'),
    ];

    $container['add']['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Exposed name'),
      '#size' => 30,
      '#maxlength' => 64,
    ];

    $container['add']['expose'] = [
      '#type' => 'submit',
      '#value' => $this->t('Expose'),
      '#name' => "schema_{$side}_expose",
      '#submit' => [[static::class, 'ajaxAddEntry']],
      '#limit_validation_errors' => [
        ['schema', $side, 'wrapper', 'add'],
      ],
      '#ajax' => [
        'callback' => [static::class, 'ajaxReplaceEntriesWrapper'],
        'wrapper' => "edit-schema-{$side}-wrapper",
      ],
      '#schema_side' => $side,
    ];
  }

  /**
   * Renders the input exposure entries as progressive-disclosure panels.
   *
   * @param array<string, mixed> $entriesContainer
   *   The `entries` render array to attach the panels to.
   * @param list<WorkflowInputPortArray> $entries
   *   The input exposure entries.
   */
  protected function buildInputEntryPanels(array &$entriesContainer, array $entries): void {
    $rows = [];
    foreach ($entries as $index => $entry) {
      $rows[$index] = $this->buildInputEntryPanel($index, $entry);
    }
    $entriesContainer['rows'] = $rows;
  }

  /**
   * Builds one collapsible metadata editor panel for an exposed input.
   *
   * @param int $index
   *   The entry index (drives widget #parents so save/validate can read it).
   * @param WorkflowInputPortArray $entry
   *   The exposure entry.
   *
   * @return array<string, mixed>
   *   The details render element.
   */
  protected function buildInputEntryPanel(int $index, array $entry): array {
    $nodeId = $entry['node_id'];
    $port = $entry['port'];
    $dataType = $this->getPortDataType('input', $nodeId, $port);
    [$inheritedTitle, $inheritedDescription] = $this->getInheritedAnnotations($nodeId, $port);

    $authoredTitle = trim((string) ($entry['title'] ?? ''));
    $authoredDescription = trim((string) ($entry['description'] ?? ''));
    $authoredExamples = is_array($entry['examples'] ?? NULL) ? $entry['examples'] : [];
    $isCustom = $authoredTitle !== '' || $authoredDescription !== '' || $authoredExamples !== [];

    $parents = fn(string $field): array => ['schema', 'input', 'wrapper', 'entries', 'rows', $index, $field];

    $panel = [
      '#type' => 'details',
      '#title' => $this->t('@label (@id): @port → @name — @badge', [
        '@label' => $this->getNodeLabel($nodeId),
        '@id' => $nodeId,
        '@port' => $port,
        '@name' => $entry['name'],
        '@badge' => $isCustom ? $this->t('customised') : $this->t('inherited'),
      ]),
      '#open' => FALSE,
    ];

    $panel['type_info'] = [
      '#markup' => '<p>' . $this->t('Port type: %type', ['%type' => $dataType !== '' ? $dataType : 'any']) . '</p>',
    ];

    $panel['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Exposed name'),
      '#default_value' => $entry['name'],
      '#size' => 30,
      '#maxlength' => 64,
      '#parents' => $parents('name'),
    ];

    $panel['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Title'),
      '#default_value' => $authoredTitle,
      '#maxlength' => 255,
      '#attributes' => $inheritedTitle !== '' ? ['placeholder' => $inheritedTitle] : [],
      '#description' => $inheritedTitle !== ''
        ? $this->t('Leave blank to inherit from the source port: "@inherited".', ['@inherited' => $inheritedTitle])
        : $this->t('A caller-facing label for this input.'),
      '#parents' => $parents('title'),
    ];

    $panel['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#default_value' => $authoredDescription,
      '#rows' => 2,
      '#attributes' => $inheritedDescription !== '' ? ['placeholder' => $inheritedDescription] : [],
      '#description' => $inheritedDescription !== ''
        ? $this->t('Leave blank to inherit the source port description.')
        : $this->t('Explain what a caller should pass, in workflow-boundary terms.'),
      '#parents' => $parents('description'),
    ];

    $panel['examples'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Examples'),
      '#default_value' => self::formatExamplesText($authoredExamples, $dataType),
      '#rows' => 3,
      '#description' => $this->examplesHelp($dataType),
      '#parents' => $parents('examples'),
    ];

    $panel['required'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Required'),
      '#default_value' => !empty($entry['required']),
      '#description' => $this->t('Refuse a launch that omits this input.'),
      '#parents' => $parents('required'),
    ];

    $panel['operations'] = [
      '#type' => 'submit',
      '#value' => $this->t('Remove'),
      '#name' => "schema_input_remove_{$index}",
      '#submit' => [[static::class, 'ajaxRemoveEntry']],
      '#limit_validation_errors' => [],
      '#ajax' => [
        'callback' => [static::class, 'ajaxReplaceEntriesWrapper'],
        'wrapper' => 'edit-schema-input-wrapper',
      ],
      '#schema_side' => 'input',
      '#schema_index' => $index,
    ];

    return $panel;
  }

  /**
   * Returns the source plugin's title/description for a node port.
   *
   * The workflow-boundary metadata inherits from the internal source port when
   * the author leaves a field blank; this resolves that fallback for display as
   * placeholder text.
   *
   * @return array{0: string, 1: string}
   *   A [title, description] tuple; empty strings when unresolved.
   */
  protected function getInheritedAnnotations(string $nodeId, string $port): array {
    foreach ($this->enrichedNodes() as $node) {
      if (($node['id'] ?? '') !== $nodeId) {
        continue;
      }
      $nodeTypeId = NodeAnchor::read($node);
      $pluginId = ($nodeTypeId !== ''
        ? $this->metadataResolver()->resolveExecutorPlugin($nodeTypeId)
        : NULL) ?? '';
      if ($pluginId === '') {
        return ['', ''];
      }
      try {
        $plugin = $this->pluginManager()->createInstance($pluginId);
      }
      catch (\Exception) {
        return ['', ''];
      }
      if (!$plugin instanceof FlowDropNodeProcessorInterface) {
        return ['', ''];
      }
      $properties = self::arrayValue($plugin->getParameterSchema()['properties'] ?? NULL);
      $fragment = $properties[$port] ?? NULL;
      if (!is_array($fragment)) {
        return ['', ''];
      }
      return [
        self::stringValue($fragment['title'] ?? ''),
        self::stringValue($fragment['description'] ?? ''),
      ];
    }
    return ['', ''];
  }

  /**
   * Per-type help text for the examples widget.
   */
  protected function examplesHelp(string $dataType): TranslatableMarkup {
    return match (self::exampleKind($dataType)) {
      'json' => $this->t('One JSON value per line (e.g. {"id": 1}). Surfaced to callers and LLM agents.'),
      'number' => $this->t('One number per line. Surfaced to callers and LLM agents.'),
      'integer' => $this->t('One whole number per line. Surfaced to callers and LLM agents.'),
      'boolean' => $this->t('One per line: true or false.'),
      default => $this->t('One example per line. Surfaced to callers and LLM agents.'),
    };
  }

  /**
   * Classifies a port data type into an example-parsing kind.
   *
   * @return 'string'|'integer'|'number'|'boolean'|'json'|'mixed'
   *   The parsing kind. `mixed` has no dedicated arm in either the help text
   *   or the example parser — it takes the same `default` as `string`, so an
   *   unconstrained port's examples are stored as the raw typed line.
   */
  protected static function exampleKind(string $dataType): string {
    return SchemaFragmentChecker::kind($dataType);
  }

  /**
   * Renders a stored example list back into one-per-line textarea text.
   *
   * @param list<mixed> $examples
   *   The stored example values.
   * @param string $dataType
   *   The port data type.
   *
   * @return string
   *   Newline-joined example lines.
   */
  protected static function formatExamplesText(array $examples, string $dataType): string {
    $kind = self::exampleKind($dataType);
    $lines = [];
    foreach ($examples as $example) {
      $lines[] = match (TRUE) {
        $kind === 'boolean' => $example ? 'true' : 'false',
        $kind === 'json' || !is_scalar($example) => (string) (json_encode($example, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''),
        default => (string) $example,
      };
    }
    return implode("\n", $lines);
  }

  /**
   * Parses one-per-line example text into typed values.
   *
   * Empty lines are skipped. Each non-empty line is coerced to the port's
   * data type; lines that cannot be coerced are reported by their 1-based line
   * number so validateForm() can flag them.
   *
   * @param string $raw
   *   The textarea value.
   * @param string $dataType
   *   The port data type.
   *
   * @return array{values: list<mixed>, errors: list<int>}
   *   Parsed values and the 1-based line numbers that failed to parse.
   */
  protected static function parseExamplesText(string $raw, string $dataType): array {
    $kind = self::exampleKind($dataType);
    $values = [];
    $errors = [];
    $lineNo = 0;
    foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
      $lineNo++;
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      $parsed = self::parseExampleLine($line, $kind);
      if ($parsed['ok']) {
        $values[] = $parsed['value'];
      }
      else {
        $errors[] = $lineNo;
      }
    }
    return ['values' => $values, 'errors' => $errors];
  }

  /**
   * Coerces one example line to a typed value.
   *
   * @param string $line
   *   The trimmed, non-empty line.
   * @param string $kind
   *   The parsing kind from exampleKind().
   *
   * @return array{ok: bool, value: mixed}
   *   Tagged result; ok is FALSE when the line could not be coerced.
   */
  protected static function parseExampleLine(string $line, string $kind): array {
    switch ($kind) {
      case 'integer':
        // \z, not $: $ also matches before a trailing newline.
        return preg_match('/^-?\d+\z/', $line) === 1
          ? ['ok' => TRUE, 'value' => (int) $line]
          : ['ok' => FALSE, 'value' => NULL];

      case 'number':
        return is_numeric($line)
          ? ['ok' => TRUE, 'value' => $line + 0]
          : ['ok' => FALSE, 'value' => NULL];

      case 'boolean':
        $lower = strtolower($line);
        if ($lower === 'true' || $lower === '1') {
          return ['ok' => TRUE, 'value' => TRUE];
        }
        if ($lower === 'false' || $lower === '0') {
          return ['ok' => TRUE, 'value' => FALSE];
        }
        return ['ok' => FALSE, 'value' => NULL];

      case 'json':
        try {
          return ['ok' => TRUE, 'value' => json_decode($line, TRUE, 512, JSON_THROW_ON_ERROR)];
        }
        catch (\JsonException) {
          return ['ok' => FALSE, 'value' => NULL];
        }

      default:
        return ['ok' => TRUE, 'value' => $line];
    }
  }

  /**
   * Whether a stored example value still matches its port's data type.
   *
   * Used to flag stale examples after a source port's type changed.
   */
  protected static function exampleMatchesType(mixed $value, string $dataType): bool {
    return SchemaFragmentChecker::matchesType($value, $dataType);
  }

  /**
   * Returns the stored exposure entries for one side.
   *
   * @return list<WorkflowInputPortArray>
   *   The stored entries.
   */
  protected function getStoredEntries(string $side): array {
    return $side === 'input' ? $this->entity->getInputPorts() : $this->entity->getOutputPorts();
  }

  /**
   * Returns the working exposure entries for one side.
   *
   * Prefers the form-state cache written by the AJAX add/remove handlers,
   * narrowed back to the entry shape (the cache round-trips through the form
   * cache, so its type is a claim, not a guarantee); falls back to the stored
   * entity entries when no cache exists.
   *
   * @return list<WorkflowInputPortArray>
   *   The working entries.
   */
  private function schemaEntries(FormStateInterface $form_state, string $side): array {
    $cached = $form_state->get("schema_{$side}_entries");
    return is_array($cached) ? self::narrowEntries($cached) : $this->getStoredEntries($side);
  }

  /**
   * Narrows a cached entries list back to the exposure entry shape.
   *
   * Entries are written by getStoredEntries() (already shaped) or appended by
   * ajaxAddEntry() (name/node_id/port strings), so well-formed entries pass
   * through unchanged; malformed entries are dropped.
   *
   * @param array<mixed> $raw
   *   The cached entries list.
   *
   * @return list<WorkflowInputPortArray>
   *   The narrowed entries.
   */
  private static function narrowEntries(array $raw): array {
    $entries = [];
    foreach ($raw as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $name = $entry['name'] ?? NULL;
      $nodeId = $entry['node_id'] ?? NULL;
      $port = $entry['port'] ?? NULL;
      if (!is_string($name) || !is_string($nodeId) || !is_string($port)) {
        continue;
      }
      $shaped = ['name' => $name, 'node_id' => $nodeId, 'port' => $port];
      $title = $entry['title'] ?? NULL;
      if (is_string($title)) {
        $shaped['title'] = $title;
      }
      $description = $entry['description'] ?? NULL;
      if (is_string($description)) {
        $shaped['description'] = $description;
      }
      $examples = $entry['examples'] ?? NULL;
      if (is_array($examples) && $examples !== []) {
        $shaped['examples'] = array_values($examples);
      }
      if (!empty($entry['required'])) {
        $shaped['required'] = TRUE;
      }
      $entries[] = $shaped + self::turnAndMeta($entry);
    }
    return $entries;
  }

  /**
   * Narrows a mixed value to a string, mirroring a plain (string) cast.
   *
   * @param mixed $value
   *   The raw value.
   * @param string $default
   *   The default used when the value is not castable.
   *
   * @return string
   *   The narrowed value.
   */
  private static function stringValue(mixed $value, string $default = ''): string {
    return is_scalar($value) || $value instanceof \Stringable ? (string) $value : $default;
  }

  /**
   * Narrows a mixed value to an array.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return array<mixed>
   *   The narrowed value, or an empty array.
   */
  private static function arrayValue(mixed $value): array {
    return is_array($value) ? $value : [];
  }

  /**
   * Merges author metadata from a submitted row into a normalised entry.
   *
   * Blank title/description and empty example lists are omitted, so a field the
   * author left blank inherits from the source port at read time rather than
   * persisting an empty override. Examples are validated in validateForm()
   * before save, so parsing here can trust the input.
   *
   * @param array{name: string, node_id: string, port: string, turn?: string, meta?: array<string, mixed>} $normalisedEntry
   *   The base entry (name/node_id/port, plus any carried `turn`/`meta`).
   * @param WorkflowInputPortArray $entry
   *   The pre-existing stored entry (fallback source for values).
   * @param array<mixed> $rowInput
   *   The submitted row values for this entry.
   *
   * @return WorkflowInputPortArray
   *   The entry with author metadata applied.
   */
  protected function applyInputMetadata(array $normalisedEntry, array $entry, array $rowInput): array {
    $title = trim(self::stringValue($rowInput['title'] ?? $entry['title'] ?? ''));
    if ($title !== '') {
      $normalisedEntry['title'] = $title;
    }

    $description = trim(self::stringValue($rowInput['description'] ?? $entry['description'] ?? ''));
    if ($description !== '') {
      $normalisedEntry['description'] = $description;
    }

    if (array_key_exists('examples', $rowInput)) {
      $dataType = $this->getPortDataType('input', $normalisedEntry['node_id'], $normalisedEntry['port']);
      $values = self::parseExamplesText(self::stringValue($rowInput['examples']), $dataType)['values'];
      if ($values !== []) {
        $normalisedEntry['examples'] = $values;
      }
    }
    elseif (is_array($entry['examples'] ?? NULL) && $entry['examples'] !== []) {
      // No widget value submitted (defensive): preserve the stored list.
      $normalisedEntry['examples'] = array_values($entry['examples']);
    }

    if (array_key_exists('required', $rowInput)) {
      if (!empty($rowInput['required'])) {
        $normalisedEntry['required'] = TRUE;
      }
    }
    elseif (!empty($entry['required'])) {
      // No widget value submitted (defensive): preserve the stored flag.
      $normalisedEntry['required'] = TRUE;
    }

    return $normalisedEntry;
  }

  /**
   * Returns eligible (node, port) pairs grouped by node label.
   *
   * Skips the synthetic 'trigger' port and any (node, port) already in the
   * entries list. Each option label is "port_name (data_type)".
   *
   * Hidden means hidden: a port that is not exposed on this node *instance* is
   * not offered at all, because the save boundary rejects an exposure entry
   * targeting it (R10). Effective exposure is resolved through the very chain
   * the validator uses — the instance's `data.config.ports[].exposed` override,
   * falling back to the port's metadata `exposedByDefault` (absent = exposed),
   * merged by {@see PortExposure::isExposed()}. The metadata read here is the
   * same node-type build the validator's defaults come from, so the picker and
   * the save verdict cannot disagree. Ports the metadata does not declare are
   * out of R10's scope, and equally out of this loop's: it only ever iterates
   * declared metadata ports, so nothing the validator would accept is filtered
   * away here.
   *
   * @param 'input'|'output' $side
   *   The exposure side.
   * @param list<WorkflowInputPortArray> $entries
   *   The entries already declared on this side.
   *
   * @return array<string, array<string, string>>
   *   Map of "Node label (id)" => [ "node_id:port_id" =>
   *   "port_name (data_type)" ].
   */
  protected function getAvailableNodePorts(string $side, array $entries): array {
    $excluded = [];
    foreach ($entries as $entry) {
      $key = ($entry['node_id'] ?? '') . ':' . ($entry['port'] ?? '');
      $excluded[$key] = TRUE;
    }

    $portsKey = $side === 'input' ? 'inputs' : 'outputs';
    $direction = $side === 'output' ? ReservedName::PORT_OUTPUT : ReservedName::PORT_INPUT;
    $grouped = [];
    foreach ($this->enrichedNodes() as $node) {
      $nodeId = $node['id'] ?? '';
      if (!is_string($nodeId) || $nodeId === '') {
        continue;
      }
      $data = self::arrayValue($node['data'] ?? NULL);
      $metadata = self::arrayValue($data['metadata'] ?? NULL);
      $nodeLabel = self::stringValue($data['label'] ?? $metadata['name'] ?? $nodeId, $nodeId);
      $groupLabel = sprintf('%s (%s)', $nodeLabel, $nodeId);
      $configPorts = PortExposure::instancePorts($node);

      foreach (self::arrayValue($metadata[$portsKey] ?? NULL) as $port) {
        if (!is_array($port)) {
          continue;
        }
        $portId = $port['id'] ?? '';
        if (!is_string($portId) || $portId === '' || $portId === ReservedName::PORT_TRIGGER) {
          continue;
        }
        $key = $nodeId . ':' . $portId;
        if (isset($excluded[$key])) {
          continue;
        }
        // NodePort::toArray() emits `exposedByDefault` only when FALSE, so an
        // absent key means exposed by default — NodePort::fromArray() reads it
        // the same way.
        $exposedByDefault = ($port['exposedByDefault'] ?? TRUE) !== FALSE;
        if (!PortExposure::isExposed($configPorts, $direction, $portId, $exposedByDefault)) {
          continue;
        }
        $portName = self::stringValue($port['name'] ?? NULL, $portId);
        $dataType = self::stringValue($port['dataType'] ?? '');
        $grouped[$groupLabel][$key] = $dataType !== ''
          ? sprintf('%s (%s)', $portName, $dataType)
          : $portName;
      }
    }
    return $grouped;
  }

  /**
   * Resolves a port's data type as declared on the node metadata.
   */
  protected function getPortDataType(string $side, string $nodeId, string $portId): string {
    $portsKey = $side === 'input' ? 'inputs' : 'outputs';
    foreach ($this->enrichedNodes() as $node) {
      $id = $node['id'] ?? '';
      if ($id !== $nodeId) {
        continue;
      }
      $data = self::arrayValue($node['data'] ?? NULL);
      $metadata = self::arrayValue($data['metadata'] ?? NULL);
      foreach (self::arrayValue($metadata[$portsKey] ?? NULL) as $port) {
        if (is_array($port) && ($port['id'] ?? '') === $portId) {
          return self::stringValue($port['dataType'] ?? '');
        }
      }
      break;
    }
    return '';
  }

  /**
   * Resolves a node ID to a human-readable label.
   */
  protected function getNodeLabel(string $nodeId): string {
    foreach ($this->enrichedNodes() as $node) {
      $id = $node['id'] ?? '';
      if ($id === $nodeId) {
        $data = self::arrayValue($node['data'] ?? NULL);
        $metadata = self::arrayValue($data['metadata'] ?? NULL);
        return self::stringValue($data['label'] ?? $metadata['name'] ?? $nodeId, $nodeId);
      }
    }
    return $nodeId;
  }

  /**
   * AJAX submit handler: appends a new exposure entry.
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function ajaxAddEntry(array &$form, FormStateInterface $form_state): void {
    $triggering = $form_state->getTriggeringElement();
    $side = self::stringValue($triggering['#schema_side'] ?? NULL, 'input');

    $values = self::arrayValue($form_state->getValue(['schema', $side, 'wrapper', 'add']));
    $port = trim(self::stringValue($values['port'] ?? ''));
    [$nodeId, $port] = explode(':', $port);
    $name = trim(self::stringValue($values['name'] ?? '')) ?: $port;

    if ($nodeId === '' || $port === '' || $name === '') {
      $form_state->setRebuild(TRUE);
      return;
    }

    $entries = self::arrayValue($form_state->get("schema_{$side}_entries"));
    $entries[] = ['name' => $name, 'node_id' => $nodeId, 'port' => $port];
    $form_state->set("schema_{$side}_entries", array_values($entries));
    $form_state->setRebuild(TRUE);
  }

  /**
   * AJAX submit handler: removes an exposure entry by index.
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function ajaxRemoveEntry(array &$form, FormStateInterface $form_state): void {
    $triggering = $form_state->getTriggeringElement();
    $side = self::stringValue($triggering['#schema_side'] ?? NULL, 'input');
    $rawIndex = $triggering['#schema_index'] ?? -1;
    $index = is_numeric($rawIndex) ? (int) $rawIndex : -1;

    $entries = $form_state->get("schema_{$side}_entries") ?? static::loadStoredEntriesFromForm($form_state, $side);
    if (is_array($entries) && isset($entries[$index])) {
      unset($entries[$index]);
      $form_state->set("schema_{$side}_entries", array_values($entries));
    }
    $form_state->setRebuild(TRUE);
  }

  /**
   * AJAX callback: returns the entries wrapper container.
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<mixed>
   *   The entries wrapper render array.
   */
  public static function ajaxReplaceEntriesWrapper(array &$form, FormStateInterface $form_state): array {
    $triggering = $form_state->getTriggeringElement();
    $side = self::stringValue($triggering['#schema_side'] ?? NULL, 'input');
    $schema = self::arrayValue($form['schema'] ?? NULL);
    $sideElement = self::arrayValue($schema[$side] ?? NULL);
    return self::arrayValue($sideElement['wrapper'] ?? NULL);
  }

  /**
   * Reads the stored exposure list from the form's entity.
   *
   * Used as a fallback when form_state hasn't cached entries yet.
   *
   * @return list<array{name: string, node_id: string, port: string}>
   *   The stored exposure entries.
   */
  protected static function loadStoredEntriesFromForm(FormStateInterface $form_state, string $side): array {
    $form = $form_state->getCompleteForm();
    $build = $form['#build_id'] ?? '';
    if ($build === '') {
      return [];
    }
    // Best-effort: fetch from the entity if accessible via form state's
    // build callback. In practice form_state->set is populated on first
    // rebuild via buildExposureTable's initialiser path.
    return [];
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

    if (strlen(self::stringValue($form_state->getValue('description'))) > 1000) {
      $form_state->setErrorByName('description', $this->t('Description must not exceed 1000 characters.'));
    }

    if ($this->entity->isNew()) {
      return;
    }

    // Assemble the prospective exposure maps (with name-cell overrides typed in
    // the table) so validation matches what save() will persist, then hand the
    // whole definition to the shared validator.
    $ports = [];
    foreach (['input', 'output'] as $side) {
      $entries = $this->schemaEntries($form_state, $side);
      $rowsInput = self::arrayValue($form_state->getValue(['schema', $side, 'wrapper', 'entries', 'rows']));
      foreach ($entries as $index => $entry) {
        $rowInput = self::arrayValue($rowsInput[$index] ?? NULL);
        if (isset($rowInput['name'])) {
          $entries[$index]['name'] = trim(self::stringValue($rowInput['name']));
        }
      }
      $ports[$side] = array_values($entries);
    }

    $result = $this->validator()->validate(
      $this->entity->getNodes(),
      $this->entity->getEdges(),
      $ports['input'],
      $ports['output'],
    );
    foreach ($result->getErrors() as $error) {
      $form_state->setErrorByName(
        $this->formElementForLocator($error->getParameter()),
        $error->getMessage(),
      );
    }

    $this->validateInputExamples($form_state);
  }

  /**
   * Validates author-supplied examples against each input port's data type.
   *
   * An example that can't be coerced to the port type would ship a misleading
   * contract, so it blocks the save with an error on the offending widget.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function validateInputExamples(FormStateInterface $form_state): void {
    $entries = $this->schemaEntries($form_state, 'input');
    $rows = self::arrayValue($form_state->getValue(['schema', 'input', 'wrapper', 'entries', 'rows']));
    foreach ($entries as $index => $entry) {
      $row = self::arrayValue($rows[$index] ?? NULL);
      if (!isset($row['examples'])) {
        continue;
      }
      $dataType = $this->getPortDataType('input', $entry['node_id'], $entry['port']);
      $errors = self::parseExamplesText(self::stringValue($row['examples']), $dataType)['errors'];
      if ($errors === []) {
        continue;
      }
      $form_state->setErrorByName(
        "schema][input][wrapper][entries][rows][{$index}][examples",
        $this->formatPlural(
          count($errors),
          'Example on line @lines is not a valid %type value.',
          'Examples on lines @lines are not valid %type values.',
          ['@lines' => implode(', ', $errors), '%type' => $dataType !== '' ? $dataType : 'any'],
        ),
      );
    }
  }

  /**
   * Maps a validator locator to a form element name.
   *
   * Exposure-entry problems target the matching name cell; node- and
   * workflow-level problems have no specific widget and surface as a form-level
   * error.
   */
  private function formElementForLocator(string $locator): string {
    if (str_starts_with($locator, 'schema.')) {
      [, $side, $index] = explode('.', $locator, 3);
      return "schema][{$side}][wrapper][entries][rows][{$index}][name";
    }
    return '';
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
    if (!$this->entity->isNew() && $this->entity instanceof FlowDropWorkflow) {
      // Persist exposure-map values from form_state. If form_state has no
      // cached entries (e.g. unchanged), preserve current values.
      $inputPorts = $this->normalisedInputEntries($form_state);
      $this->entity->setInputPorts($inputPorts === [] ? NULL : $inputPorts);
      $outputPorts = $this->normalisedOutputEntries($form_state);
      $this->entity->setOutputPorts($outputPorts === [] ? NULL : $outputPorts);

      // Honour the "Refresh schema" checkbox from the drift banner.
      if ($form_state->getValue('schema_refresh_forced')) {
        $this->entity->setSchemaRebuildForced(TRUE);
      }
    }

    $result = parent::save($form, $form_state);
    $message_args = ['%label' => $this->entity->label() ?? ''];
    $this->messenger()->addStatus(
      match($result) {
        \SAVED_NEW => $this->t('Created new workflow %label.', $message_args),
        default => $this->t('Updated workflow %label.', $message_args),
      }
    );
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $result;
  }

  /**
   * Normalises the input-side entries for persistence.
   *
   * Falls back to the stored exposure list so a plain Save (no AJAX
   * interaction first) still applies name-cell edits typed in the table.
   * Author metadata (title/description/examples) is merged per entry; blank
   * fields are omitted so they inherit from the source port at read time.
   *
   * @return list<WorkflowInputPortArray>
   *   The normalised input exposure entries.
   */
  private function normalisedInputEntries(FormStateInterface $form_state): array {
    $rowsInput = self::arrayValue($form_state->getValue(['schema', 'input', 'wrapper', 'entries', 'rows']));
    $normalised = [];
    foreach ($this->schemaEntries($form_state, 'input') as $index => $entry) {
      $rowInput = self::arrayValue($rowsInput[$index] ?? NULL);
      $normalised[] = $this->applyInputMetadata(
        $this->normalisedBaseEntry($entry, $rowInput),
        $entry,
        $rowInput,
      );
    }
    return $normalised;
  }

  /**
   * Normalises the output-side entries for persistence.
   *
   * Same name-cell handling as the input side, without author metadata —
   * outputs carry none.
   *
   * @return list<WorkflowOutputPortArray>
   *   The normalised output exposure entries.
   */
  private function normalisedOutputEntries(FormStateInterface $form_state): array {
    $rowsInput = self::arrayValue($form_state->getValue(['schema', 'output', 'wrapper', 'entries', 'rows']));
    $normalised = [];
    foreach ($this->schemaEntries($form_state, 'output') as $index => $entry) {
      $normalised[] = $this->normalisedBaseEntry($entry, self::arrayValue($rowsInput[$index] ?? NULL));
    }
    return $normalised;
  }

  /**
   * Builds the base name/node_id/port entry with the row's name override.
   *
   * @param WorkflowInputPortArray $entry
   *   The working entry.
   * @param array<mixed> $rowInput
   *   The submitted row values for this entry.
   *
   * @return array{name: string, node_id: string, port: string, turn?: string, meta?: array<string, mixed>}
   *   The normalised base entry (with any stored `turn`/`meta` carried over).
   */
  private function normalisedBaseEntry(array $entry, array $rowInput): array {
    return [
      'name' => trim(self::stringValue($rowInput['name'] ?? $entry['name'])),
      'node_id' => $entry['node_id'],
      'port' => $entry['port'],
    ] + self::turnAndMeta($entry);
  }

  /**
   * The entry's chat-turn annotation and metadata, carried through untouched.
   *
   * This form has no widget for either, so a save from it must keep what the
   * editor (or an import) stored rather than drop it: an absent key stays
   * absent, a present one is passed on verbatim for the validator to judge.
   *
   * @param array<mixed> $entry
   *   The working or stored entry.
   *
   * @return array{turn?: string, meta?: array<string, mixed>}
   *   The keys to carry over.
   */
  private static function turnAndMeta(array $entry): array {
    $carried = [];
    $turn = $entry['turn'] ?? NULL;
    if (is_string($turn) && $turn !== '') {
      $carried['turn'] = $turn;
    }
    $meta = $entry['meta'] ?? NULL;
    if (is_array($meta) && $meta !== []) {
      $stringKeyed = [];
      foreach ($meta as $key => $value) {
        $stringKeyed[(string) $key] = $value;
      }
      $carried['meta'] = $stringKeyed;
    }
    return $carried;
  }

}
