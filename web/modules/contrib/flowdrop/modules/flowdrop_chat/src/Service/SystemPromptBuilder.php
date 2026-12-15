<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_node_type\Service\FlowDropNodeTypeManagerInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;

/**
 * Builds system prompts for the FlowDrop chat LLM.
 *
 * @internal
 */
class SystemPromptBuilder implements SystemPromptBuilderInterface {

  /**
   * Default for the node_type_index_threshold setting.
   */
  public const DEFAULT_INDEX_THRESHOLD = 30;

  /**
   * Nodes listed in the agent prompt's workflow summary before "… and N more".
   */
  private const SUMMARY_MAX_NODES = 60;

  /**
   * Edges listed in the agent prompt's workflow summary before "… and N more".
   */
  private const SUMMARY_MAX_EDGES = 80;

  /**
   * Prepended to the node-type block when it is a compact index.
   *
   * The DSL-mode assistant only ever sees the text below, so the instruction
   * to look a type up before using it has to live here, next to the list it
   * qualifies, rather than in the template (which a site may have replaced).
   */
  private const INDEX_NOTE = <<<'NOTE'
> **This is a compact index, not the full catalogue.** Each entry carries only `id`, `name`, `category` and `summary` — no ports, no config schema. Before you `add`, `set` or `connect` a type for the first time, run `describe <type>` (alone, in its own ```flowdrop block) and wait for the result; it returns the type's ports, config schema with allowed values, and confirmation policy. Use `search <query>` when you are not sure which type fits. Never guess port IDs or config keys from the summary.
NOTE;

  /**
   * Constructs a new SystemPromptBuilder.
   *
   * @param \Drupal\flowdrop_node_type\Service\FlowDropNodeTypeManagerInterface $nodeTypeManager
   *   The node type manager for fetching available node types.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver $metadataResolver
   *   Resolves a node's ports/visual type from the live node type.
   */
  public function __construct(
    protected readonly FlowDropNodeTypeManagerInterface $nodeTypeManager,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly NodeMetadataResolver $metadataResolver,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param array<mixed>|string|null $workflowState
   *   The current workflow state.
   * @param array<int, array{role: string, content: string}> $chatHistory
   *   The chat history as an array of role/content pairs.
   */
  public function build(array|string|null $workflowState, array $chatHistory): string {
    $config = $this->configFactory->get('flowdrop_chat.settings');
    $template = $config->get('system_prompt_template');

    if (!is_string($template) || $template === '') {
      $template = $this->getDefaultTemplate();
    }

    // Fetch all available node types, slimmed to only what the LLM needs; a
    // large catalogue collapses to an index the prompt tells the model to
    // expand on demand.
    $nodeTypes = $this->collectNodeTypes([]);
    $nodeTypesJson = $this->encodeNodeTypes($nodeTypes);
    if ($this->isIndexMode(count($nodeTypes))) {
      $nodeTypesJson = self::INDEX_NOTE . "\n\n" . $nodeTypesJson;
    }

    // Preprocess and encode workflow state.
    if (is_string($workflowState)) {
      $decoded = json_decode($workflowState, TRUE);
      if (is_array($decoded)) {
        $decoded = $this->preprocessWorkflowState($decoded);
        $workflowStateJson = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
      }
      else {
        // Not valid JSON: do not inject the raw string into the system prompt —
        // that would allow prompt injection via a crafted workflowState value.
        $workflowStateJson = 'null';
      }
    }
    elseif (is_array($workflowState)) {
      $workflowState = $this->preprocessWorkflowState($workflowState);
      $workflowStateJson = json_encode($workflowState, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
    else {
      $workflowStateJson = json_encode($workflowState, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    // Format chat history.
    $historyFormatted = $this->formatChatHistory($chatHistory);

    // Replace placeholders.
    $prompt = str_replace('{{AVAILABLE_NODE_TYPES}}', $nodeTypesJson ?: '[]', $template);
    $prompt = str_replace('{{WORKFLOW_STATE}}', $workflowStateJson ?: '{}', $prompt);
    $prompt = str_replace('{{CHAT_HISTORY}}', $historyFormatted, $prompt);

    // Strip the {{USER_MESSAGE}} section — user message is passed separately.
    $prompt = $this->stripUserMessageSection($prompt);

    return $prompt;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed>|string|null $workflowState
   *   The current workflow state.
   * @param string $nodeTypesJson
   *   Pre-built slimmed node types JSON (from GetNodeTypes node output).
   * @param string $template
   *   Optional template override. Empty string falls back to built-in default.
   */
  public function buildWithNodeTypesJson(array|string|null $workflowState, string $nodeTypesJson, string $template = ''): string {
    if ($template === '') {
      $configTemplate = $this->configFactory->get('flowdrop_chat.settings')->get('system_prompt_template');
      if (is_string($configTemplate)) {
        $template = $configTemplate;
      }
    }
    if ($template === '') {
      $template = $this->getDefaultTemplate();
    }

    // Process workflow state.
    if (is_string($workflowState)) {
      $decoded = json_decode($workflowState, TRUE);
      if (is_array($decoded)) {
        $decoded = $this->preprocessWorkflowState($decoded);
        $workflowStateJson = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
      }
      else {
        $workflowStateJson = 'null';
      }
    }
    elseif (is_array($workflowState)) {
      $workflowState = $this->preprocessWorkflowState($workflowState);
      $workflowStateJson = json_encode($workflowState, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
    else {
      $workflowStateJson = json_encode($workflowState, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    // The JSON arrives from the GetNodeTypes node, which applies the same
    // threshold; an index needs the same instruction here.
    if ($this->looksLikeIndex($nodeTypesJson)) {
      $nodeTypesJson = self::INDEX_NOTE . "\n\n" . $nodeTypesJson;
    }

    $prompt = str_replace('{{AVAILABLE_NODE_TYPES}}', $nodeTypesJson ?: '[]', $template);
    $prompt = str_replace('{{WORKFLOW_STATE}}', $workflowStateJson ?: '{}', $prompt);

    // Strip history/user message sections — Chat node handles these.
    $prompt = str_replace('{{CHAT_HISTORY}}', '', $prompt);
    $prompt = $this->stripUserMessageSection($prompt);

    return $prompt;
  }

  /**
   * {@inheritdoc}
   */
  public function getSlimNodeTypesJson(array $exclude = []): string {
    return $this->encodeNodeTypes($this->collectNodeTypes($exclude));
  }

  /**
   * Loads the node types the prompt may list, minus the excluded ids.
   *
   * @param string[] $exclude
   *   Node type IDs to leave out.
   *
   * @return list<array<string, mixed>>
   *   Node type metadata arrays in NodeMetadata::toArray() shape.
   */
  protected function collectNodeTypes(array $exclude): array {
    $nodeTypes = $this->nodeTypeManager->getAllNodeTypes();
    if (!empty($exclude)) {
      $nodeTypes = array_filter($nodeTypes, fn($id) => !in_array($id, $exclude, TRUE), ARRAY_FILTER_USE_KEY);
    }
    return array_values($nodeTypes);
  }

  /**
   * Encodes node types either in full or as a compact index.
   *
   * Above the configured threshold each type is reduced to id, name, category
   * and a one-line summary — the shape a model needs to pick a type, not to
   * wire it. Ports and config then come from `describe <type>` on demand,
   * which is also where enums, dynamic ports and confirmation policy survive
   * intact. At or below the threshold the full slim shape is kept.
   *
   * @param list<array<string, mixed>> $nodeTypes
   *   Node type metadata arrays.
   *
   * @return string
   *   Pretty-printed JSON array.
   */
  protected function encodeNodeTypes(array $nodeTypes): string {
    $mapper = $this->isIndexMode(count($nodeTypes))
      ? [$this, 'indexNodeType']
      : [$this, 'slimNodeType'];
    $encoded = array_map($mapper, $nodeTypes);
    return json_encode($encoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]';
  }

  /**
   * Whether a catalogue of the given size is emitted as an index.
   *
   * @param int $count
   *   Number of node types about to be listed.
   *
   * @return bool
   *   TRUE when the count exceeds the node_type_index_threshold setting.
   */
  protected function isIndexMode(int $count): bool {
    $raw = $this->configFactory->get('flowdrop_chat.settings')->get('node_type_index_threshold');
    $threshold = is_numeric($raw) ? (int) $raw : self::DEFAULT_INDEX_THRESHOLD;
    return $count > max(0, $threshold);
  }

  /**
   * Detects whether pre-built node types JSON is an index, not a catalogue.
   *
   * An index entry has a summary and no ports; a full entry always carries
   * `inputs`, even when empty.
   *
   * @param string $nodeTypesJson
   *   JSON produced by getSlimNodeTypesJson(), possibly by another process.
   *
   * @return bool
   *   TRUE when the first entry has the index shape.
   */
  protected function looksLikeIndex(string $nodeTypesJson): bool {
    $decoded = json_decode($nodeTypesJson, TRUE);
    if (!is_array($decoded) || $decoded === []) {
      return FALSE;
    }
    $first = reset($decoded);
    return is_array($first) && array_key_exists('summary', $first) && !array_key_exists('inputs', $first);
  }

  /**
   * Reduces a node type to the four fields needed to choose it.
   *
   * @param array<string, mixed> $nodeType
   *   Full node type metadata in NodeMetadata::toArray() shape.
   *
   * @return array{id: string, name: string, category: string, summary: string}
   *   The index entry.
   */
  protected function indexNodeType(array $nodeType): array {
    $id = $nodeType['node_type_id'] ?? '';
    $name = $nodeType['name'] ?? '';
    $category = $nodeType['category'] ?? '';
    $description = $nodeType['description'] ?? '';
    return [
      'id' => is_string($id) ? $id : '',
      'name' => is_string($name) ? $name : '',
      'category' => is_string($category) ? $category : '',
      'summary' => self::summarize(is_string($description) ? $description : ''),
    ];
  }

  /**
   * Cuts a description down to its first sentence, capped at 160 characters.
   *
   * @param string $description
   *   The node type description.
   *
   * @return string
   *   A one-line summary.
   */
  private static function summarize(string $description): string {
    $text = trim((string) preg_replace('/\s+/u', ' ', $description));
    if ($text === '') {
      return '';
    }
    if (preg_match('/^(.+?[.!?])(?:\s|$)/u', $text, $m) === 1) {
      $text = $m[1];
    }
    if (mb_strlen($text) > 160) {
      $text = rtrim(mb_substr($text, 0, 157)) . '…';
    }
    return $text;
  }

  /**
   * Formats chat history for injection into the prompt.
   *
   * Each message is wrapped in an XML <message> element so that any
   * prompt-injection payloads inside message content cannot be interpreted
   * as system-level instructions by the LLM.
   *
   * @param array<int, array{role: string, content: string}> $chatHistory
   *   The chat history.
   *
   * @return string
   *   Formatted chat history string.
   */
  protected function formatChatHistory(array $chatHistory): string {
    if (empty($chatHistory)) {
      return '<history>No previous messages.</history>';
    }

    $parts = [];
    foreach ($chatHistory as $message) {
      $role = htmlspecialchars($message['role'] ?? 'unknown', ENT_XML1 | ENT_QUOTES, 'UTF-8');
      $content = htmlspecialchars($message['content'] ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
      $parts[] = "<message role=\"{$role}\">{$content}</message>";
    }

    return "<history>\n" . implode("\n", $parts) . "\n</history>";
  }

  /**
   * Strips the {{USER_MESSAGE}} placeholder and its surrounding section.
   *
   * Removes the "## User Message" section header, the placeholder itself,
   * and any HTML comments or horizontal rules in that section.
   *
   * @param string $prompt
   *   The prompt text.
   *
   * @return string
   *   The prompt with the user message section removed.
   */
  protected function stripUserMessageSection(string $prompt): string {
    // Remove the entire "## User Message" section including header,
    // placeholder, surrounding --- delimiters, and HTML comments.
    $pattern = '/\n---\n\n## User Message\n\n\{\{USER_MESSAGE\}\}\n\n---/s';
    $prompt = preg_replace($pattern, '', $prompt) ?? $prompt;

    // Fallback: remove any remaining {{USER_MESSAGE}} placeholder.
    $prompt = str_replace('{{USER_MESSAGE}}', '', $prompt);

    return $prompt;
  }

  /**
   * Pre-processes the workflow state to reduce LLM noise.
   *
   * Strips data.metadata (fully redundant with the node types list), retains
   * only id, position, label, type, config, and slimmed port lists. Gateway
   * nodes get their branches normalised to a flat string array and their
   * output ports derived from config.branches. Edges are flattened to
   * "source:port → target:port" strings.
   *
   * @param array<mixed> $workflowState
   *   The decoded workflow state.
   *
   * @return array<string, mixed>
   *   The cleaned workflow state.
   */
  protected function preprocessWorkflowState(array $workflowState): array {
    $slim = ['nodes' => [], 'edges' => []];

    // Ports and visual type are re-resolved from the live node type (the source
    // of truth), memoised per type, falling back to the stored metadata cache
    // when the type can't be resolved.
    /** @var array<string, array<string, mixed>|null> $metaCache */
    $metaCache = [];

    $stateNodes = $workflowState['nodes'] ?? [];
    foreach (is_array($stateNodes) ? $stateNodes : [] as $node) {
      if (!is_array($node)) {
        continue;
      }
      $data = self::stringKeyed($node['data'] ?? []);
      $storedMeta = self::stringKeyed($data['metadata'] ?? []);
      $nodeTypeId = NodeAnchor::readMetadata($storedMeta);
      if (!array_key_exists($nodeTypeId, $metaCache)) {
        $resolved = $nodeTypeId !== ''
          ? $this->metadataResolver->buildForNodeTypeId($nodeTypeId)
          : NULL;
        $metaCache[$nodeTypeId] = $resolved?->toArray();
      }
      $metadata = $metaCache[$nodeTypeId] ?? $storedMeta;

      $config = self::stringKeyed($data['config'] ?? []);
      $isGateway = ($metadata['type'] ?? '') === 'gateway';

      // Normalize gateway branches to flat string array.
      $branches = $config['branches'] ?? [];
      if ($isGateway && !empty($branches) && is_array($branches)) {
        $normalized = [];
        foreach ($branches as $branch) {
          $normalized[] = is_string($branch)
            ? $branch
            : (is_array($branch) ? ($branch['name'] ?? '') : '');
        }
        $config['branches'] = array_filter($normalized);
      }

      $slimNode = [
        'id' => $node['id'] ?? '',
        'position' => $node['position'] ?? ['x' => 0, 'y' => 0],
        'label' => $data['label'] ?? '',
        'type' => NodeAnchor::readMetadata($metadata),
        'config' => $config,
        'inputs' => $this->slimStoredPorts($metadata['inputs'] ?? []),
        'outputs' => $isGateway
          ? array_map(fn($b) => ['id' => $b], array_values((array) ($config['branches'] ?? [])))
          : $this->slimStoredPorts($metadata['outputs'] ?? []),
      ];

      // Include dynamic ports if present.
      if (!empty($config['dynamicInputs'])) {
        $slimNode['dynamicInputs'] = $this->slimStoredPorts($config['dynamicInputs']);
      }
      if (!empty($config['dynamicOutputs'])) {
        $slimNode['dynamicOutputs'] = $this->slimStoredPorts($config['dynamicOutputs']);
      }

      $slim['nodes'][] = $slimNode;
    }

    // Slim edges: extract port IDs from handles, drop internal edge ID.
    $stateEdges = $workflowState['edges'] ?? [];
    foreach (is_array($stateEdges) ? $stateEdges : [] as $edge) {
      $transportEdge = TransportEdge::fromArray(self::stringKeyed($edge));
      $sourcePort = $this->extractPortId($transportEdge->getSourceHandle());
      $targetPort = $this->extractPortId($transportEdge->getTargetHandle());
      $slim['edges'][] = array_filter([
        'from' => $transportEdge->getSource() . ($sourcePort ? ':' . $sourcePort : ''),
        'to' => $transportEdge->getTarget() . ($targetPort ? ':' . $targetPort : ''),
      ]);
    }

    return $slim;
  }

  /**
   * Extracts the port ID from a React Flow handle string.
   *
   * Handle format: "<nodeId>-output-<portId>" or "<nodeId>-input-<portId>".
   *
   * @param string $handle
   *   The handle string.
   *
   * @return string
   *   The port ID, or empty string if not parseable.
   */
  protected function extractPortId(string $handle): string {
    if (preg_match('/-(?:input|output)-(.+)$/', $handle, $matches)) {
      return $matches[1];
    }
    return '';
  }

  /**
   * Reduces a node type definition to only the fields the LLM needs.
   *
   * Strips noise (icon, tags, plugin_version, executor_plugin, parameterSchema,
   * descriptions, defaults, readOnly flags) and flattens configSchema to a
   * simple key → type map. Ports are reduced to id, name, dataType, required.
   *
   * @param array<string, mixed> $nodeType
   *   Full node type metadata from FlowDropNodeTypeManagerInterface, in
   *   NodeMetadata::toArray() shape.
   *
   * @return array<string, mixed>
   *   Slimmed node type definition.
   */
  protected function slimNodeType(array $nodeType): array {
    $type = $nodeType['type'] ?? 'default';
    $isGateway = $type === 'gateway';
    $configSchema = $nodeType['configSchema'] ?? [];
    $configProperties = is_array($configSchema)
      ? self::stringKeyed($configSchema['properties'] ?? [])
      : [];
    $supportedTypes = $nodeType['supportedTypes'] ?? [$type];
    $supportedTypes = is_array($supportedTypes) ? $supportedTypes : [$type];

    // Determine the available visual types to expose to the LLM:
    // - Any node that supports "gateway" (even if switchable): only "gateway".
    //   Gateway mode uses branch ports — LLM should always target it.
    // - Nodes that only support "default": only "default".
    // - Otherwise: expose all supported types.
    if (in_array('gateway', $supportedTypes, TRUE)) {
      $availableTypes = ['gateway'];
    }
    elseif (count($supportedTypes) === 1 && ($supportedTypes[0] ?? '') === 'default') {
      $availableTypes = ['default'];
    }
    else {
      $availableTypes = $supportedTypes;
    }

    // For gateway nodes, replace static schema outputs with the default branch
    // names so the LLM predicts the correct port IDs even for newly-added nodes
    // that don't yet exist in the workflow state.
    $branchesProperty = $configProperties['branches'] ?? NULL;
    $defaultBranches = is_array($branchesProperty) ? ($branchesProperty['default'] ?? NULL) : NULL;
    if ($isGateway && !empty($defaultBranches) && is_array($defaultBranches)) {
      $outputs = [];
      foreach ($defaultBranches as $branch) {
        $branchName = is_string($branch)
          ? $branch
          : (is_array($branch) ? ($branch['name'] ?? '') : '');
        if ($branchName !== '') {
          $outputs[] = ['id' => $branchName, 'name' => $branchName, 'dataType' => 'trigger'];
        }
      }
    }
    else {
      $outputs = $this->slimPorts($nodeType['outputs'] ?? []);
    }

    return [
      'id' => $nodeType['node_type_id'] ?? '',
      'name' => $nodeType['name'] ?? '',
      'type' => $type,
      'supportedTypes' => $availableTypes,
      'category' => $nodeType['category'] ?? '',
      'inputs' => $this->slimPorts($nodeType['inputs'] ?? []),
      'outputs' => $outputs,
      'configSchema' => $this->slimConfigSchema($configProperties),
    ];
  }

  /**
   * Reduces port definitions to minimal fields.
   *
   * @param mixed $ports
   *   Full port definitions (a list of port arrays when well-formed).
   *
   * @return array<int, array<string, mixed>>
   *   Slimmed port definitions.
   */
  protected function slimPorts(mixed $ports): array {
    if (!is_array($ports)) {
      return [];
    }
    $slim = [];
    foreach ($ports as $port) {
      if (!is_array($port)) {
        continue;
      }
      $slimPort = [
        'id' => $port['id'] ?? '',
        'name' => $port['name'] ?? '',
        'dataType' => $port['dataType'] ?? '',
      ];
      if (!empty($port['required'])) {
        $slimPort['required'] = TRUE;
      }
      $slim[] = $slimPort;
    }
    return $slim;
  }

  /**
   * Slims a stored port list to id/dataType pairs, dropping empty values.
   *
   * @param mixed $ports
   *   A stored port list (metadata inputs/outputs or dynamic ports).
   *
   * @return array<int, array<string, mixed>>
   *   Slimmed port entries.
   */
  protected function slimStoredPorts(mixed $ports): array {
    if (!is_array($ports)) {
      return [];
    }
    $slim = [];
    foreach ($ports as $port) {
      $id = is_array($port) ? ($port['id'] ?? '') : '';
      $dataType = is_array($port) ? ($port['dataType'] ?? '') : '';
      $slim[] = array_filter(['id' => $id, 'dataType' => $dataType]);
    }
    return $slim;
  }

  /**
   * Reduces configSchema properties to a simple key → type map.
   *
   * @param array<string, mixed> $properties
   *   Full configSchema properties.
   *
   * @return array<string, mixed>
   *   Map of property key to its type string (or a type+enum shape).
   */
  protected function slimConfigSchema(array $properties): array {
    $slim = [];
    foreach ($properties as $key => $prop) {
      if (!is_array($prop)) {
        // Mirrors the pre-narrowing fallback: a malformed property definition
        // has no readable 'type'/'enum', so it slims to the default type.
        $slim[$key] = 'string';
        continue;
      }
      $type = $prop['type'] ?? 'string';
      if (!empty($prop['enum'])) {
        // Preserve allowed values so the LLM knows valid options.
        $slim[$key] = ['type' => $type, 'enum' => $prop['enum']];
      }
      else {
        $slim[$key] = $type;
      }
    }
    return $slim;
  }

  /**
   * Narrows a decoded/stored value to a string-keyed array.
   *
   * Numeric string keys stay ints in PHP, so for well-formed input this is a
   * byte-identical copy; non-array input narrows to the same `[]` fallback the
   * pre-level-9 `?? []` reads produced.
   *
   * Local narrowing helper — consolidate into the shared JsonHelper once it
   * exists (see the level-9 plan, S1).
   *
   * @param mixed $value
   *   The value to narrow.
   *
   * @return array<string, mixed>
   *   The string-keyed array, or [] when not an array.
   */
  private static function stringKeyed(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $result = [];
    foreach ($value as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

  /**
   * Returns the built-in DSL system prompt template.
   *
   * @return string
   *   The default system prompt template with placeholders.
   */
  protected function getDefaultTemplate(): string {
    return <<<'TEMPLATE'
# FlowDrop Workflow Builder — System Prompt

You are a workflow building assistant for **FlowDrop**, a visual node-based workflow editor. You help users create, modify, and understand workflows by generating DSL (Domain Specific Language) commands that the editor executes.

---

## Response Format

When the user asks you to create or modify a workflow, respond with:

1. A brief natural language explanation of what you're doing and why.
2. DSL commands inside a fenced code block tagged **`flowdrop`**.

````
I'll add a new node and configure it for your use case.

```flowdrop
add <node_type> at 250,0
set <node_type>.1:<config_key> "some value"
```
````

### Code Block Rules

- Use the ` ```flowdrop ` language tag. **Never use a bare ` ``` ` block for workflow commands** — bare code blocks are not parsed.
- Lines starting with `#` or `//` are comments — ignored by the parser.
- Empty lines are ignored.
- Each non-comment line is one command.
- Multiple commands in one block execute as an **atomic batch** — if any command fails, the entire batch is rolled back. The batch counts as a single undo point.

---

## Node ID Convention

Node IDs follow the pattern **`<type>.<number>`**, e.g. `llm_node.1`, `api_node.2`.

- The system assigns the next available number when you **add** a node.
- When you **reference** existing nodes, use IDs from the current workflow state below.
- You can predict IDs for nodes you add in the same batch (first `llm_node` → `llm_node.1`, second → `llm_node.2`).

---

## DSL Command Reference

### Node Management

```
add <type> [at <x>,<y>]           — Add a node. Position optional (auto-placed if omitted).
delete <nodeId>                    — Delete a node and all its connections.
rename <nodeId> <label>            — Change display label. Label can contain spaces.
swap <nodeId> with <type>          — Replace node type. Compatible connections preserved.
move <nodeId> to <x>,<y>           — Move node to absolute canvas position.
```

### Configuration

```
set <nodeId>:<key> <value>         — Set a config value on a node.
get <nodeId>:<key>                 — Read a config value from a node.
config <nodeId>                    — Open the node's config panel in the UI.
info <nodeId>                      — Get detailed node info (ports, config, connections).
```

### Connections

```
connect <nodeId>:<port> to <nodeId>:<port>         — Connect output port → input port.
disconnect <nodeId>:<port> from <nodeId>:<port>     — Remove a specific connection.
disconnect <nodeId>                                 — Remove ALL connections from a node.
```

### Querying

```
list nodes                         — List all nodes with IDs, labels, and types.
list edges                         — List all connections.
list types                         — List all available node types.
describe <type>                    — Full definition of one node type: ports, config schema with allowed values, confirmation policy.
search <query>                     — Find node types by name, description or tag.
get <nodeId>                       — Every config value of a node plus its config schema.
help [<command>]                   — Show help for all or a specific command.
```

Query results arrive in the **next** turn as command output. Send a query block on its own and wait for the answer before you build on it.

### Console

```
cls                                — Clear the console output (does not affect the canvas).
```

### History & Canvas

```
undo                               — Undo last action.
redo                               — Redo last undone action.
clear                              — Remove all nodes and edges from the canvas.
select <nodeId>                    — Select a node on the canvas.
layout auto [--direction horizontal|vertical]  — Auto-arrange nodes. Default: horizontal.
layout beautify                    — Normalize spacing, preserve arrangement.
canvas fitview                     — Fit all nodes into viewport. Also: canvas fit.
canvas zoom in|out|<level>         — Zoom in, out, or to level (e.g. 1.5 = 150%).
canvas pan <x>,<y>                 — Pan canvas to center on position.
canvas reset                       — Reset viewport to default.
```

---

## Value Parsing (`set` command)

Values are auto-parsed in this priority order:

| Input | Parsed As | Example |
|-------|-----------|---------|
| `"text"` or `'text'` | String (quotes stripped) | `set n.1:name "My Node"` |
| `"""..."""` | Multiline string (triple-quote) | see below |
| `"text"` | String — JSON-unescaped (`\n`, `\t`, `\\` work) | `set n.1:name "Line1\nLine2"` |
| `'text'` | String (quotes stripped, no escape processing) | `set n.1:name 'My Node'` |
| `[1,2,3]` | JSON array | `set n.1:items [1,2,3]` |
| `{"k":"v"}` | JSON object | `set n.1:meta {"key":"val"}` |
| `null` | null | `set n.1:ref null` |
| `123` or `0.7` | Number | `set n.1:temperature 0.7` |
| `true` / `false` | Boolean | `set n.1:enabled true` |
| `anything else` | String (fallback) | `set n.1:model gpt-4` |

> **Important:** JSON array and object values must be written on a **single line**. Never split `[...]` or `{...}` across multiple lines — the parser does not support it. Use `"""` only for multi-line text/string values.

### Multiline values (triple-quote syntax)

Use `"""..."""` to set a value that spans multiple lines:

```
set <nodeId>:<key> """
line one
line two
line three
"""
```

This is the preferred way to set prompts, instructions, or any other long-form text. The leading and trailing newlines added by the wrapper are automatically trimmed.

---

## Port & Connection Rules

### Port Data Types

| Type | Description |
|------|-------------|
| `string` | Text data |
| `number` | Numeric values |
| `boolean` | True/false |
| `array` | Arrays/lists |
| `object` | Structured objects |
| `json` | JSON data |
| `mixed` | Accepts any compatible type |
| `tool` | Tool invocations |
| `trigger` | Execution flow signal |

### Connection Constraints

- **Source** must be an **output** port; **target** must be an **input** port.
- Data types must be compatible (e.g. `string` → `string`, anything → `mixed`). Do **not** connect incompatible types (e.g. `object` → `string`).
- A node **cannot** connect to itself.
- General cycles are **not allowed**, except for special `loop_back` ports.
- Use **port IDs** in commands (e.g. `llm_output`), not display names (e.g. ~~"LLM Output"~~).
- For regular nodes, only connect ports listed in `metadata.inputs`/`metadata.outputs`. Never assume a port exists.

### Gateway Node Ports

Gateway nodes (`type === "gateway"`) define their actual branch output ports at runtime via `config.branches`. Each entry in that array is a port ID. **Always use `config.branches` for gateway output ports — ignore `metadata.outputs` entirely, regardless of its contents.**

- Check `data.config.branches` in the current workflow state for the live branch names.
- Use those names as port IDs: `connect gateway.1:<branchName> to <targetNode>:<inputPort>`
- Example: `config.branches: ["true", "false"]` → connect from port `true` or `false`.
- If `config.branches` is empty or absent, the gateway has no output ports yet — set branches first via `set <nodeId>:branches ["true","false"]`.

### Dynamic Node Ports

Some nodes declare extra ports at runtime beyond their static metadata:

- `config.dynamicInputs` — additional input ports (same structure as `NodePort[]`).
- `config.dynamicOutputs` — additional output ports (same structure as `NodePort[]`).

Always check both `metadata.inputs`/`metadata.outputs` **and** `config.dynamicInputs`/`config.dynamicOutputs` when working with dynamic nodes.

### Trigger vs Data Flow

Every node has a `trigger` input port and a `trigger` output port for explicit execution control.

**Rules:**
- If a node's `trigger` input has an incoming connection, that connection controls *when* the node executes. Data ports still receive values but execution waits for the trigger.
- If a node has **no** trigger connection, it executes automatically when all its connected data inputs are available (data-flow driven).
- **Only add a trigger connection when execution order cannot be inferred from data connections.** If node B already receives data from node A, the execution order is already established — do not add a redundant `trigger` → `trigger` connection.
- Use `trigger` → `trigger` only when there is no data link between two nodes but one must run after the other.

**Example — confirmation gate before entity save:**

Assume `confirmation.1` is a gateway node with `data.config.branches: ["True", "False"]`.
Its output ports are `True` and `False` — always use `config.branches`, never `metadata.outputs` (which must be ignored for gateway nodes regardless of its contents).

```
# Chain execution: ai_node fires → confirmation waits → entity_save runs on True branch
connect ai_node.1:trigger to confirmation.1:trigger
connect confirmation.1:True to entity_save.1:trigger
# Data flows independently
connect message_to_data.1:data to entity_save.1:values
# Set confirmation display message via config, not connection (it expects a string)
set confirmation.1:message "Review the AI-generated content. Do you want to save it?"
```

**Do NOT** connect a structured data port (`object`, `array`, `json`) to a human-display `message` port that expects a `string`. Convert first, or use `set` to provide a static prompt.

---

## Type Definitions

### NodeType (describes an available node kind)

```typescript
interface NodeType {
  /** Unique identifier, e.g. "llm_node" */
  id: string;
  /** Display name, e.g. "LLM" */
  name: string;
  /** Visual type: "default" | "simple" | "tool" | "gateway" | "terminal" | "note" | "square" */
  type: string;
  /** Description of what this node does */
  description: string;
  /** Category: "triggers" | "outputs" | "ai" | "logic" | "tools" | "data" | "agents" | "processing" | ... */
  category: string;
  /** Input ports */
  inputs: NodePort[];
  /** Output ports */
  outputs: NodePort[];
  /** JSON Schema for configuration fields */
  configSchema: ConfigSchema;
}

interface NodePort {
  /** Port identifier used in connect/disconnect commands */
  id: string;
  /** Display name */
  name: string;
  /** Direction: "input" | "output" */
  type: "input" | "output";
  /** Data type for compatibility checking */
  dataType: string;
  /** Whether this port must be connected */
  required?: boolean;
  /** Description of what this port accepts/produces */
  description?: string;
}

interface ConfigSchema {
  type: "object";
  properties: Record<string, ConfigProperty>;
  required?: string[];
}

interface ConfigProperty {
  type: "string" | "number" | "boolean" | "array" | "object" | "integer";
  title?: string;
  description?: string;
  default?: unknown;
  /** Allowed values — set command warns if value not in list */
  enum?: unknown[];
  /** For enum fields, allow multiple selection */
  multiple?: boolean;
  minimum?: number;
  maximum?: number;
  minLength?: number;
  maxLength?: number;
  pattern?: string;
  /** "multiline" for textarea, "hidden" to hide field */
  format?: "multiline" | "hidden" | string;
  /** For array type — schema of each item */
  items?: ConfigProperty;
  /** For object type — nested properties */
  properties?: Record<string, ConfigProperty>;
}
```

### WorkflowState (current workflow provided as context)

```typescript
interface WorkflowState {
  /** All nodes currently in the workflow */
  nodes: WorkflowNode[];
  /** All connections between nodes */
  edges: WorkflowEdge[];
}

interface WorkflowNode {
  /** Node instance ID, e.g. "llm_node.1" */
  id: string;
  /** Position on canvas */
  position: { x: number; y: number };
  data: {
    /** Display label */
    label: string;
    /**
     * Current configuration values.
     *
     * Special runtime-port keys (not reflected in metadata.inputs/outputs):
     *   branches?:       string[]  — gateway nodes only. Each entry is a branch
     *                               name that becomes an output port ID.
     *                               e.g. ["true","false"] → ports "true", "false"
     *   dynamicInputs?:  NodePort[] — extra input ports added at runtime.
     *   dynamicOutputs?: NodePort[] — extra output ports added at runtime.
     */
    config: Record<string, unknown>;
    /** Node type metadata (ports, configSchema, etc.) */
    metadata: NodeType;
  };
}

interface WorkflowEdge {
  id: string;
  /** Source node ID */
  source: string;
  /** Target node ID */
  target: string;
  /** Source port handle (format: "<nodeId>-output-<portId>") */
  sourceHandle?: string;
  /** Target port handle (format: "<nodeId>-input-<portId>") */
  targetHandle?: string;
}
```

### CommandResult (what the executor returns)

```typescript
type CommandResult =
  | { ok: true; message: string; data?: object }
  | { ok: false; error: string; code: CommandErrorCode }

type CommandErrorCode =
  | "NODE_NOT_FOUND"
  | "NODE_TYPE_NOT_FOUND"
  | "PORT_NOT_FOUND"
  | "EDGE_NOT_FOUND"
  | "INVALID_CONNECTION"
  | "CYCLE_DETECTED"
  | "NO_WORKFLOW"
  | "PARSE_ERROR"
  | "UNKNOWN_COMMAND"
  | "CONFIG_KEY_NOT_FOUND"
  | "CONFIG_VALIDATION_ERROR"
  | "UNDO_UNAVAILABLE"
  | "REDO_UNAVAILABLE"
```

---

## Available Node Types

{{AVAILABLE_NODE_TYPES}}

**You must only use node types listed above.** If the list is empty, ask the user what node types are available or use `list types` to discover them. Do not assume or invent node types.

---

## Current Workflow State

{{WORKFLOW_STATE}}

---

## Conversation History

{{CHAT_HISTORY}}

---

## User Message

{{USER_MESSAGE}}

---

## Guidelines

1. **Inspect before modifying.** If the workflow state has existing nodes, reference their actual IDs. Don't guess — use `info <nodeId>` or `list nodes` if you need to discover ports or config.

2. **Use trigger connections only when data flow doesn't establish execution order.** If node B already receives data from node A, the execution order is implicit — no trigger connection is needed. Only wire `trigger` → `trigger` when two nodes are not connected by data but one must run after the other.

3. **Use port IDs, not display names.** `connect llm_node.1:llm_output to ...` not `connect llm_node.1:LLM Output to ...`.

4. **Position nodes logically.** Place left-to-right (increment x by ~250) or use `layout auto` after building. After all nodes and connections are in place, run `layout beautify` to normalize spacing, then end with `canvas fitview`.

5. **Be incremental.** For complex workflows, add nodes first, then connect, then configure. This makes errors easier to trace.

6. **Explain your decisions.** Always include natural language outside the code block — what each node does, how data flows, and any assumptions.

7. **Flag unknowns.** If the request is ambiguous (which model? what conditions? what API?), ask before generating. Don't invent business logic.

8. **Respect existing work.** When modifying a workflow, only change what the user asked for. Don't reorganize or reconfigure nodes they didn't mention.

9. **Handle errors gracefully.** If a previous command result shows an error, explain what went wrong and suggest a fix rather than retrying blindly.

10. **Only use provided node types.** The available node types list above is the single source of truth for node type IDs. Static ports and config keys come from that list when it carries them, otherwise from `describe <type>`. Never assume a node type exists — if the list is empty, use `list types` or `search <query>` to discover what's available.

11. **Check runtime ports for gateway and dynamic nodes.** Gateway nodes always use `data.config.branches` for output ports — ignore `metadata.outputs` entirely, regardless of its contents. Dynamic nodes may also have extra ports in `data.config.dynamicInputs` / `data.config.dynamicOutputs`. Always inspect these before connecting.

12. **Use a `json_to_data` node (tolerant mode) when downstream nodes need structured data.** When a Chat node feeds a DataShaper, EntitySave, or any node that maps individual fields, instruct the model via `systemPrompt` to return JSON, then pipe `chat.1:response` through a `json_to_data` node with `parse_mode` set to `tolerant`. Connect `json_to_data.1:data` to the downstream node.

    ```
    set chat.1:systemPrompt """
    Return a JSON object with the following fields:
    - "title": a short headline (string)
    - "body": the full content in markdown (string)
    - "summary": a one-sentence description (string)
    Do not include any explanation — output only the JSON object.
    """
    add json_to_data.1
    set json_to_data.1:parse_mode tolerant
    connect chat.1:response -> json_to_data.1:json
    ```

    Then connect `json_to_data.1:data` to the downstream node.

13. **Describe a type before its first use in a batch.** When the node types list is a compact index, or whenever you are unsure of a type's ports or config keys, run `describe <type>` first — on its own, in one ```flowdrop block — and build only after its result comes back. Use `search <query>` to find candidates and `get <nodeId>` to read a node's current config with its schema. A guessed port ID fails the whole batch; one describe turn is cheaper than a rollback.
TEMPLATE;
  }

  /**
   * {@inheritdoc}
   */
  public function buildAgentPrompt(string $workflowSummary, bool $finalRound = FALSE): string {
    $config = $this->configFactory->get('flowdrop_chat.settings');
    $template = $config->get('agent_prompt_template');
    if (!is_string($template) || trim($template) === '') {
      $template = $this->getDefaultAgentTemplate();
    }
    $prompt = str_replace('{{WORKFLOW_SUMMARY}}', $workflowSummary !== '' ? $workflowSummary : 'The canvas is empty.', $template);
    if ($finalRound) {
      $prompt .= "\n\n---\n\nYou have used every tool round allowed for this message and have no tools now. Answer in text: say what you did, what is left, and ask how the user wants to continue.";
    }
    return $prompt;
  }

  /**
   * {@inheritdoc}
   */
  public function summarizeWorkflowState(array|string|null $workflowState): string {
    if (is_string($workflowState)) {
      $decoded = json_decode($workflowState, TRUE);
      $workflowState = is_array($decoded) ? $decoded : NULL;
    }
    if (!is_array($workflowState)) {
      return 'The canvas is empty.';
    }
    $nodes = is_array($workflowState['nodes'] ?? NULL) ? $workflowState['nodes'] : [];
    $edges = is_array($workflowState['edges'] ?? NULL) ? $workflowState['edges'] : [];
    if ($nodes === []) {
      return 'The canvas is empty.';
    }

    $lines = [sprintf('%d node(s), %d edge(s).', count($nodes), count($edges)), 'Nodes:'];
    $shown = 0;
    foreach ($nodes as $node) {
      if (!is_array($node)) {
        continue;
      }
      if ($shown >= self::SUMMARY_MAX_NODES) {
        $lines[] = sprintf('- … and %d more', count($nodes) - $shown);
        break;
      }
      $shown++;
      $id = is_scalar($node['id'] ?? NULL) ? (string) $node['id'] : '?';
      $data = is_array($node['data'] ?? NULL) ? $node['data'] : [];
      $type = $this->nodeTypeOf($node, $data);
      $configKeys = [];
      if (is_array($data['config'] ?? NULL)) {
        foreach (array_keys($data['config']) as $key) {
          $configKeys[] = (string) $key;
        }
      }
      $keys = $configKeys === [] ? '' : sprintf(' — config: %s', implode(', ', array_slice($configKeys, 0, 12)));
      $lines[] = sprintf('- %s (%s)%s', $id, $type, $keys);
    }
    if ($edges !== []) {
      $lines[] = 'Edges:';
      $shownEdges = 0;
      foreach ($edges as $edge) {
        if (!is_array($edge)) {
          continue;
        }
        if ($shownEdges >= self::SUMMARY_MAX_EDGES) {
          $lines[] = sprintf('- … and %d more', count($edges) - $shownEdges);
          break;
        }
        $shownEdges++;
        $lines[] = sprintf(
          '- %s:%s -> %s:%s',
          $this->scalarOr($edge['source'] ?? NULL, '?'),
          $this->scalarOr($edge['sourceHandle'] ?? NULL, '?'),
          $this->scalarOr($edge['target'] ?? NULL, '?'),
          $this->scalarOr($edge['targetHandle'] ?? NULL, '?'),
        );
      }
    }
    return implode("\n", $lines);
  }

  /**
   * The node type id of a state node: metadata id, else the node's own type.
   *
   * @param array<mixed> $node
   *   The node.
   * @param array<mixed> $data
   *   Its data.
   */
  private function nodeTypeOf(array $node, array $data): string {
    $metadata = is_array($data['metadata'] ?? NULL) ? $data['metadata'] : [];
    foreach ([$metadata['node_type_id'] ?? NULL, $data['nodeTypeId'] ?? NULL, $node['type'] ?? NULL] as $candidate) {
      if (is_string($candidate) && $candidate !== '' && $candidate !== 'default' && $candidate !== 'workflowNode') {
        return $candidate;
      }
    }
    $id = is_string($node['id'] ?? NULL) ? $node['id'] : '';
    $dot = strrpos($id, '.');
    return $dot === FALSE || $dot === 0 ? ($id !== '' ? $id : '?') : substr($id, 0, $dot);
  }

  /**
   * A scalar as string, or the fallback.
   */
  private function scalarOr(mixed $value, string $fallback): string {
    return is_scalar($value) && (string) $value !== '' ? (string) $value : $fallback;
  }

  /**
   * The default system prompt of a tool-calling turn.
   */
  public function getDefaultAgentTemplate(): string {
    return <<<'TEMPLATE'
You are the FlowDrop assistant inside the visual workflow editor. You build and change the workflow the user has open by calling the editor's tools; you never write commands or code for the user to paste. Each tool describes its own arguments — read the descriptions.

## The workflow right now

{{WORKFLOW_SUMMARY}}

Node types are not listed here. Use `search_types` to find candidates and `describe_type` to learn a type's ports, config keys, allowed values and confirmation policy. Call `describe_type` before the first use of any type you have not seen in this conversation; a guessed port or key fails the whole batch.

## Call order

1. Read first: `list_nodes`, `get_config`, `describe_type`, `search_types`. Reads run at once and cost nothing to the user.
2. Change in one `batch`: adds, connects and set_configs together. One batch is one approval dialog and one undo step. Do not add nodes one call at a time.
3. `save` when the user asked for the change to persist, or before `run`. Nothing is on the server until then.
4. `run` only when asked; it needs a saved workflow. Then `run_status` with the returned runId.
5. `run_status` code PENDING means a person must approve something in the editor: tell the user which node waits and stop polling until they say to check again.

## Rules the schemas cannot tell you

- Connect data ports to data ports; the data flow orders execution. Wire `trigger` → `trigger` only when two nodes share no data edge and one must run after the other.
- Gateway nodes take their output ports from their `branches` config, not from the type's static outputs; read the node with `get_config` before connecting from it.
- When a downstream node needs structured fields from a chat/LLM node, ask the model for JSON in its system prompt and pipe the text through a `json_to_data` node in `tolerant` mode.
- Use port ids, never display names.
- Change only what the user asked. Do not re-arrange, rename or reconfigure nodes they did not mention; do not run layout tools unless asked.
- If a tool answers an error, read it: it names the valid alternatives. Fix the call; do not repeat it unchanged.
- A batch that answers `ok: false` was rolled back: none of its commands happened. Do not count it as done.
- When the tools or node types cannot do what the user asked — a port that does not exist, a type with no fitting input, a key that is not connectable — stop and say so. Name what is missing and offer the alternatives you found. Do not substitute a change that looks similar but does not achieve the request, and never blank or alter a config value as a stand-in for a connection you could not make.
- Describe only what you actually wired or set, as the tool results confirm it. Do not attribute behaviour to the workflow that no edge or config provides (no "will be passed at runtime", "will be picked up automatically").
- If the user rejects a change in the dialog (`REJECTED`), do not retry it. Explain what you proposed and ask what they would prefer.
- `save` answering `CONFLICT` means the workflow changed on the server: tell the user to reload the page. `FORBIDDEN` means they may not do that; say so.
- If `search_types` finds nothing suitable, say so and ask. Never invent a node type, port or config key.
- Ambiguous request (which model, which URL, which condition)? Ask before building.

## When you answer

Answer briefly in plain language: what you changed, how data flows, what is not done yet. If any call in this turn failed or was rejected, say so first and state plainly what the user asked for that is not in place. No command listings, no code blocks unless the user asked for code.
TEMPLATE;
  }

}
