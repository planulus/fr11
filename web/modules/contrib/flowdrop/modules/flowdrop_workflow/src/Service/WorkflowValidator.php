<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\flowdrop\Constants\EdgeType;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ValidationError;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\DTO\ValidationWarning;
use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TerminalNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TriggerNodeProcessorInterface;
use Drupal\flowdrop\Service\ExpressionEvaluatorPluginManager;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\Utility\DynamicPorts;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;

/**
 * Default WorkflowValidator implementation.
 *
 * @internal
 */
final class WorkflowValidator implements WorkflowValidatorInterface {

  public function __construct(
    private readonly FlowDropNodeProcessorPluginManager $pluginManager,
    private readonly NodeMetadataResolver $metadataResolver,
    private readonly ExpressionEvaluatorPluginManager $evaluatorManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function validate(array $nodes, array $edges, array $inputPorts, array $outputPorts): ValidationResult {
    $errors = [];
    $warnings = [];

    // Every edge check below locates its finding as `edge.{index}`, where
    // {index} is the foreach key over $edges — and the diagnostic layer
    // ({@see \Drupal\flowdrop_workflow\Diagnostic\ValidatorDiagnostic},
    // {@see \Drupal\flowdrop_workflow\Diagnostic\DiagnosticContext}) reads
    // that index straight back with `$edges[$index]` to resolve the same
    // edge. $edges is a documented claim, not a checked guarantee (see
    // {@see \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow::getEdges()}):
    // hand-edited JSON or a decoded payload could hand this method an
    // associative or sparse array. Re-indexing once, here, before any check
    // runs, makes the "foreach key == position in a 0-based list" assumption
    // every edge check relies on actually true, instead of merely assumed.
    $edges = array_values($edges);

    $nodesById = $this->indexNodes($nodes);

    $this->checkStructure($nodes, $edges, $errors);
    $this->checkNodeIdUniqueness($nodes, $errors);
    $this->checkEdgeIdentity($edges, $errors);
    $this->checkNodeTypeExistence($nodes, $errors);
    $this->checkPluginExistence($nodes, $errors);
    $this->checkConfig($nodes, $errors, $warnings);
    $this->checkExpressions($nodes, $errors);
    $this->checkEdgeEndpointsExist($edges, $nodesById, $errors);
    $this->checkEdgeExposure($edges, $nodesById, $errors);
    $this->checkEdgeType($edges, $errors);
    $this->checkEventInputEdges($edges, $nodesById, $errors);

    // Plugin instances are memoised across both sides so each distinct plugin
    // is constructed at most once per validation, regardless of how many
    // ports it exposes. A workflow with no exposed ports constructs nothing.
    // The per-node-type exposure defaults (R10) are memoised the same way.
    $instances = [];
    $exposureDefaults = [];
    $this->checkExposure($inputPorts, 'input', $nodesById, $instances, $exposureDefaults, $errors, $warnings);
    $this->checkExposure($outputPorts, 'output', $nodesById, $instances, $exposureDefaults, $errors, $warnings);
    $this->checkTerminalReachability($edges, $nodesById, $warnings);

    return $errors === []
      ? ValidationResult::success($warnings)
      : ValidationResult::failure($errors, $warnings);
  }

  /**
   * R5: structural limits — node/edge counts and node id presence.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for validation errors, by reference.
   */
  private function checkStructure(array $nodes, array $edges, array &$errors): void {
    if (count($nodes) > self::MAX_NODES) {
      $errors[] = new ValidationError(
        'workflow',
        sprintf('Workflow exceeds the maximum node count (%d).', self::MAX_NODES),
        self::CODE_TOO_MANY_NODES,
      );
    }
    if (count($edges) > self::MAX_EDGES) {
      $errors[] = new ValidationError(
        'workflow',
        sprintf('Workflow exceeds the maximum edge count (%d).', self::MAX_EDGES),
        self::CODE_TOO_MANY_EDGES,
      );
    }
    foreach ($nodes as $index => $node) {
      if ($this->nodeId($node) === '') {
        $errors[] = new ValidationError(
          'node.' . $index,
          sprintf('Node at position %d has no identifier.', $index),
          self::CODE_NODE_MISSING_ID,
        );
      }
    }
  }

  /**
   * R2: node ids must be unique.
   *
   * Every read path keys nodes by id ({@see indexNodes},
   * {@see \Drupal\flowdrop_workflow\DTO\WorkflowDTO}), so a duplicate id
   * silently collapses last-wins: one of the author's nodes disappears with
   * no error anywhere. The editor never mints a duplicate — this guards
   * hand-edited JSON and imports at the save boundary. Nodes without an id
   * are R5's concern and are skipped here.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for validation errors, by reference.
   */
  private function checkNodeIdUniqueness(array $nodes, array &$errors): void {
    $seen = [];
    foreach ($nodes as $node) {
      $id = $this->nodeId($node);
      if ($id === '') {
        continue;
      }
      if (isset($seen[$id])) {
        $errors[] = new ValidationError(
          'node.' . $id,
          sprintf('Node id "%s" is used by more than one node. Node ids must be unique.', $id),
          self::CODE_NODE_DUPLICATE_ID,
        );
      }
      $seen[$id] = TRUE;
    }
  }

  /**
   * R3/R12/R13: edge identity and topology sanity.
   *
   * R3: every edge must carry a unique id at save. The read path
   * ({@see \Drupal\flowdrop_workflow\DTO\WorkflowDTO::fromArray}) mints ids
   * for legacy id-less edges so already-stored content still runs, but new
   * saves must persist a stable
   * edge identity — remedies, status maps and the editor address edges by id.
   * R12: an edge must not connect a node to itself.
   * R13: two edges must not connect the same source port to the same target
   * port; the duplicate delivers nothing the first edge does not. Edges with
   * an empty endpoint are left to R5/R8 and not compared.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for validation errors, by reference.
   */
  private function checkEdgeIdentity(array $edges, array &$errors): void {
    $seenIds = [];
    $seenPairs = [];
    foreach ($edges as $index => $edge) {
      $locator = 'edge.' . $index;

      $id = $edge['id'] ?? '';
      $id = is_scalar($id) ? (string) $id : '';
      if ($id === '') {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Edge at position %d has no identifier.', $index),
          self::CODE_EDGE_MISSING_ID,
        );
      }
      elseif (isset($seenIds[$id])) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Edge id "%s" is used by more than one edge. Edge ids must be unique.', $id),
          self::CODE_EDGE_DUPLICATE_ID,
        );
      }
      $seenIds[$id] = TRUE;

      $transportEdge = TransportEdge::fromArray($edge);
      $source = $transportEdge->getSource();
      $target = $transportEdge->getTarget();

      if ($source !== '' && $source === $target) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Edge connects node "%s" to itself. Remove the self-edge.', $source),
          self::CODE_EDGE_SELF,
        );
      }

      if ($source === '' || $target === '') {
        continue;
      }
      $pair = $source . '|' . $transportEdge->getSourceHandle() . '|' . $target . '|' . $transportEdge->getTargetHandle();
      if (isset($seenPairs[$pair])) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Edge duplicates the edge at position %d (same source and target ports). Remove one of them.', $seenPairs[$pair]),
          self::CODE_EDGE_PARALLEL_DUPLICATE,
        );
      }
      else {
        $seenPairs[$pair] = $index;
      }
    }
  }

  /**
   * R9: every node's node-type anchor must resolve to an existing node type.
   *
   * A node anchored to an unknown node type carries no schema, no ports and no
   * executor plugin — it can never run, and every downstream check (R1, R4.d,
   * R6, R7) silently skips it. Rejecting it at save turns that silence into an
   * actionable error while the author can still replace the type or remove the
   * node. Anchor-less nodes (Notes and other non-executable nodes) legitimately
   * carry no type reference and are skipped. Distinct from R1 by construction:
   * when the entity is missing the executor plugin resolves to nothing and R1
   * stays quiet, so one defect is never reported twice.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for validation errors, by reference.
   */
  private function checkNodeTypeExistence(array $nodes, array &$errors): void {
    // Memoise existence per node type id: many nodes can share a type, and
    // each probe is an entity load.
    $known = [];
    foreach ($nodes as $node) {
      $nodeTypeId = NodeAnchor::read($node);
      if ($nodeTypeId === '') {
        continue;
      }
      $known[$nodeTypeId] ??= $this->metadataResolver->nodeTypeExists($nodeTypeId);
      if (!$known[$nodeTypeId]) {
        $nodeId = $this->nodeId($node);
        $errors[] = new ValidationError(
          'node.' . ($nodeId !== '' ? $nodeId : '?'),
          sprintf('Node %s references node type %s, which does not exist. Replace the node type or remove the node.', $nodeId !== '' ? $nodeId : '(unidentified)', $nodeTypeId),
          self::CODE_NODE_TYPE_UNKNOWN,
        );
      }
    }
  }

  /**
   * R1: every node's declared executor plugin must resolve.
   *
   * Uses hasDefinition() rather than constructing the plugin — existence is a
   * cheap definition lookup. Nodes whose anchor resolves no plugin id are
   * skipped here: an unknown node type is R9's error, and a type that exists
   * but declares no plugin is left to node-type validation (a later phase).
   * Only a non-empty id that fails to resolve is an error here.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for validation errors, by reference.
   */
  private function checkPluginExistence(array $nodes, array &$errors): void {
    foreach ($nodes as $node) {
      $pluginId = $this->executorPlugin($node);
      if ($pluginId === '') {
        continue;
      }
      if (!$this->pluginManager->hasDefinition($pluginId)) {
        $nodeId = $this->nodeId($node);
        $errors[] = new ValidationError(
          'node.' . ($nodeId !== '' ? $nodeId : '?'),
          sprintf('Node %s references node processor %s, which is not available. Install the module that provides it.', $nodeId !== '' ? $nodeId : '(unidentified)', $pluginId),
          self::CODE_PLUGIN_MISSING,
        );
      }
    }
  }

  /**
   * R6: a node's user config is valid against the node type's config schema.
   *
   * The config schema is derived from the live node type + plugin (the single
   * source of truth), keyed by the node's `data.metadata.node_type_id`
   * anchor — the stored metadata cache is never trusted. Required keys must be
   * present and
   * known keys must satisfy their constraints (both block). Keys absent from
   * the schema are warnings only: the runtime ignores them, so they cannot
   * affect execution.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for blocking errors, by reference.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationWarning> $warnings
   *   Accumulator for non-blocking warnings, by reference.
   */
  private function checkConfig(array $nodes, array &$errors, array &$warnings): void {
    // Memoise the derived config schema per node type: many nodes can share a
    // type, and deriving the schema instantiates the plugin.
    $schemaCache = [];

    foreach ($nodes as $node) {
      $nodeId = $this->nodeId($node);
      $locatorNode = $nodeId !== '' ? $nodeId : '?';
      $data = $node['data'] ?? NULL;
      $config = is_array($data) ? ($data['config'] ?? []) : [];

      // The shape guard applies to every node with a config key, anchor or
      // not: R6.a is a requirement on config's shape, not on whether a
      // schema can be derived for it.
      if (!is_array($config)) {
        $errors[] = new ValidationError(
          'node.' . $locatorNode . '.config',
          sprintf('Node %s has a non-object config.', $nodeId !== '' ? $nodeId : '(unidentified)'),
          self::CODE_CONFIG_INVALID,
        );
        continue;
      }

      $nodeTypeId = NodeAnchor::read($node);
      if ($nodeTypeId === '') {
        // No anchor to resolve a schema from; identity issues are R1/R5.
        // The remaining checks are all schema-driven, so nothing further
        // applies to an anchor-less node.
        continue;
      }

      if (!array_key_exists($nodeTypeId, $schemaCache)) {
        $metadata = $this->metadataResolver->buildForNodeTypeId($nodeTypeId);
        $schemaCache[$nodeTypeId] = $metadata?->toArray()['configSchema'] ?? NULL;
      }
      $configSchema = $schemaCache[$nodeTypeId];
      if (!is_array($configSchema)) {
        // Node type or plugin not resolvable; R9 reports an unknown node
        // type, R1 a missing plugin.
        continue;
      }

      $properties = is_array($configSchema['properties'] ?? NULL) ? $configSchema['properties'] : [];
      $required = is_array($configSchema['required'] ?? NULL) ? $configSchema['required'] : [];
      $locatorBase = 'node.' . $locatorNode . '.config';

      // Required config keys must be present. The derived schema only marks a
      // key required when it cannot also be supplied by an input edge, so this
      // never flags params that arrive at runtime.
      foreach ($required as $reqName) {
        if (!is_scalar($reqName)) {
          continue;
        }
        $reqName = (string) $reqName;
        if (!array_key_exists($reqName, $config)) {
          $errors[] = new ValidationError(
            $locatorBase . '.' . $reqName,
            sprintf('Required config "%s" is missing on node %s.', $reqName, $nodeId !== '' ? $nodeId : '(unidentified)'),
            self::CODE_CONFIG_REQUIRED,
          );
        }
      }

      // Per-key validation.
      foreach ($config as $key => $value) {
        $key = (string) $key;
        $this->warnOnMalformedSecretReference($key, $value, $locatorBase, $warnings);
        if (!isset($properties[$key])) {
          $warnings[] = new ValidationWarning(
            $locatorBase . '.' . $key,
            sprintf('Config key "%s" is not declared by node type "%s" and will be ignored at runtime.', $key, $nodeTypeId),
          );
          continue;
        }
        if (is_array($properties[$key])) {
          $this->validateConfigValue($key, $value, $properties[$key], $locatorBase, $errors);
        }
      }
    }
  }

  /**
   * R11: every configured expression must pass its engine's validate().
   *
   * A syntactically broken expression is mis-transcribed intent: it can never
   * evaluate, so leaving it in place only converts a save-time author error
   * into a runtime node failure. Config carries no generic "this value is an
   * expression" marker, so the check is scoped to the known expression-bearing
   * config keys of the in-tree processors (see {@see nodeExpressions}); the
   * expression surface of contrib processors is out of scope until a schema
   * marker exists.
   *
   * All four engines are consulted. For property_path and expression_language
   * the verdict is meaningful (their validate() rejects real syntax errors);
   * twig is compile-only and jsonpath is unconditionally TRUE for non-`$`
   * paths, so those engines gate almost nothing — wiring them is harmless and
   * keeps the rule uniform. Empty expressions are valid by every engine's
   * contract and are skipped. An unresolvable engine id is skipped here: the
   * engine config key's schema enum (R6) already rejects it, and reporting it
   * again per expression would double-report one mistake.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for blocking errors, by reference.
   */
  private function checkExpressions(array $nodes, array &$errors): void {
    // Memoise evaluator instances per engine id; NULL marks an engine that
    // could not be constructed (R6's enum check owns that error).
    $evaluators = [];

    foreach ($nodes as $node) {
      $data = $node['data'] ?? NULL;
      $config = is_array($data) ? ($data['config'] ?? []) : [];
      if (!is_array($config)) {
        // A non-array config is R6's error; nothing to read here.
        continue;
      }

      $nodeId = $this->nodeId($node);
      $locatorNode = $nodeId !== '' ? $nodeId : '?';

      foreach ($this->nodeExpressions($this->executorPlugin($node), $config) as [$key, $engineId, $expression]) {
        $evaluator = $this->expressionEvaluator($engineId, $evaluators);
        if ($evaluator === NULL) {
          continue;
        }

        try {
          $valid = $evaluator->validate($expression);
        }
        catch (\Throwable) {
          // The evaluator contract is a boolean verdict, never a throw; treat
          // a throwing engine as a rejection rather than failing the save
          // path with a 500.
          $valid = FALSE;
        }

        if (!$valid) {
          $errors[] = new ValidationError(
            'node.' . $locatorNode . '.config.' . $key,
            sprintf('Config "%s" on node %s contains "%s", which is not a valid "%s" expression. Fix the expression syntax.', $key, $nodeId !== '' ? $nodeId : '(unidentified)', $expression, $engineId),
            self::CODE_EXPRESSION_INVALID,
          );
        }
      }
    }
  }

  /**
   * Collects a node's configured expressions with their engine and locator.
   *
   * This map mirrors what each in-tree processor feeds its evaluator at run
   * time — including each processor's default engine — because the module
   * layering (flowdrop_workflow must not depend on flowdrop_node_processor)
   * forbids reading it from the processor classes directly:
   * - data_extractor: `path`, engine `engine` (default jsonpath).
   * - data_mapper: each dynamic output's `value`, engine `engine`
   *   (default expression_language).
   * - data_shaper: `mapping` source expressions, engine `engine`
   *   (default property_path). Special values (`_NOW_`, `_LITERAL:`, …) are
   *   resolved before the evaluator ever sees them, so they are skipped;
   *   nested `_source`/`_each` iteration mappings are walked.
   * - prompt_template: `template`, hard-wired to twig.
   *
   * Empty expressions are omitted: every engine's validate() accepts an empty
   * expression by contract (it short-circuits at evaluation).
   *
   * @param string $pluginId
   *   The node's executor plugin id.
   * @param array<mixed> $config
   *   The node's user config (raw stored value; only string offsets are read).
   *
   * @return list<array{string, string, string}>
   *   Tuples of [config key for the locator, engine id, expression].
   */
  private function nodeExpressions(string $pluginId, array $config): array {
    switch ($pluginId) {
      case 'data_extractor':
        $path = $config['path'] ?? '';
        return is_string($path) && $path !== ''
          ? [['path', $this->configuredEngine($config, 'jsonpath'), $path]]
          : [];

      case 'data_mapper':
        $engineId = $this->configuredEngine($config, 'expression_language');
        $defs = $config[ReservedName::DYNAMIC_OUTPUTS] ?? [];
        $expressions = [];
        foreach (is_array($defs) ? $defs : [] as $def) {
          $value = is_array($def) ? ($def['value'] ?? '') : '';
          if (is_string($value) && $value !== '') {
            $expressions[] = [ReservedName::DYNAMIC_OUTPUTS, $engineId, $value];
          }
        }
        return $expressions;

      case 'data_shaper':
        $engineId = $this->configuredEngine($config, 'property_path');
        $mapping = $config['mapping'] ?? [];
        $expressions = [];
        $sources = [];
        $this->collectShaperSources(is_array($mapping) ? array_values($mapping) : [], $sources);
        foreach ($sources as $source) {
          if ($source !== '') {
            $expressions[] = ['mapping', $engineId, $source];
          }
        }
        return $expressions;

      case 'prompt_template':
        $template = $config['template'] ?? '';
        return is_string($template) && $template !== ''
          ? [['template', 'twig', $template]]
          : [];
    }
    return [];
  }

  /**
   * Reads the configured engine id, falling back to the plugin's default.
   *
   * @param array<mixed> $config
   *   The node's user config (raw stored value; only string offsets are read).
   * @param string $default
   *   The plugin's default engine id.
   */
  private function configuredEngine(array $config, string $default): string {
    $engineId = $config['engine'] ?? '';
    return is_string($engineId) && $engineId !== '' ? $engineId : $default;
  }

  /**
   * Walks a Data Shaper mapping's values, collecting source expressions.
   *
   * Mirrors the runtime's decision tree (DataShaper::resolveValue): an array
   * carrying `_source` is an iteration mapping whose `_source` is evaluated
   * and whose `_each` values recurse; a string is an expression unless it is
   * one of the special values the runtime resolves before the evaluator sees
   * it; anything else is a literal.
   *
   * @param array<int|string, mixed> $values
   *   The mapping values (or `_each` values) to walk.
   * @param list<string> $expressions
   *   Accumulator for collected source expressions, by reference.
   */
  private function collectShaperSources(array $values, array &$expressions): void {
    foreach ($values as $sourceConfig) {
      if (is_array($sourceConfig) && isset($sourceConfig['_source'])) {
        if (is_string($sourceConfig['_source'])) {
          $expressions[] = $sourceConfig['_source'];
        }
        $each = $sourceConfig['_each'] ?? [];
        if (is_array($each)) {
          $this->collectShaperSources(array_values($each), $expressions);
        }
        continue;
      }
      if (is_string($sourceConfig) && !$this->isShaperSpecialValue($sourceConfig)) {
        $expressions[] = $sourceConfig;
      }
    }
  }

  /**
   * Whether a Data Shaper mapping value is a runtime-resolved special value.
   *
   * Duplicates DataShaper::resolveSpecialValue's recognition (the layering
   * forbids calling it): special values never reach the evaluator, so they
   * must never reach validate() either.
   *
   * @param string $value
   *   The mapping value.
   */
  private function isShaperSpecialValue(string $value): bool {
    return in_array($value, ['_NOW_', '_NULL_', '_EMPTY_ARRAY_', '_EMPTY_OBJECT_'], TRUE)
      || str_starts_with($value, '_LITERAL:');
  }

  /**
   * Returns the memoised expression evaluator for an engine id, or NULL.
   *
   * @param string $engineId
   *   The expression engine plugin id.
   * @param array<string, \Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface|null> $evaluators
   *   Memoised evaluator instances, by reference.
   */
  private function expressionEvaluator(string $engineId, array &$evaluators): ?ExpressionEvaluatorInterface {
    if (array_key_exists($engineId, $evaluators)) {
      return $evaluators[$engineId];
    }

    $instance = NULL;
    try {
      $candidate = $this->evaluatorManager->createInstance($engineId);
      if ($candidate instanceof ExpressionEvaluatorInterface) {
        $instance = $candidate;
      }
    }
    catch (PluginException) {
      // Unknown engine: the engine config key's schema enum (R6) owns that
      // error; don't re-report it per expression.
    }
    return $evaluators[$engineId] = $instance;
  }

  /**
   * R8: every edge endpoint references a node that exists.
   *
   * The editor cannot produce a dangling edge — deleting a node removes its
   * connected edges atomically, and the swap flow drops edges whose ports do
   * not carry over. Orphans therefore only enter through hand-edited JSON,
   * imports or migrations. This rejects them at save/import time so the
   * corruption is reported rather than persisted; the read path repairs the
   * same condition by pruning (see {@see WorkflowDTO::fromArray}).
   *
   * An empty source/target is treated as missing: such an edge references no
   * node and is equally unusable.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   * @param array<string, array<string, mixed>> $nodesById
   *   Nodes indexed by identifier.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for blocking errors, by reference.
   */
  private function checkEdgeEndpointsExist(array $edges, array $nodesById, array &$errors): void {
    foreach ($edges as $index => $edge) {
      $transportEdge = TransportEdge::fromArray($edge);
      $source = $transportEdge->getSource();
      if (!isset($nodesById[$source])) {
        $errors[] = new ValidationError(
          'edge.' . $index,
          sprintf('Edge references source node "%s", which does not exist. Remove the edge or restore the node.', $source),
          self::CODE_EDGE_SOURCE_MISSING,
        );
      }

      $target = $transportEdge->getTarget();
      if (!isset($nodesById[$target])) {
        $errors[] = new ValidationError(
          'edge.' . $index,
          sprintf('Edge references target node "%s", which does not exist. Remove the edge or restore the node.', $target),
          self::CODE_EDGE_TARGET_MISSING,
        );
      }
    }
  }

  /**
   * R7: every edge connects exposed ports only.
   *
   * In v2 exposure is semantic: a not-exposed port is not wireable. The editor
   * enforces this by withholding the handle, but a hand-edited graph or stale
   * imported JSON can still carry an edge to/from a port the author left
   * not-exposed (e.g. an `error` output that ships not-exposed). This closes
   * that gap by rejecting such edges at save/import time.
   *
   * Effective exposure is read through {@see PortExposure}: the destination
   * node's `data.config.ports` override, else the port's metadata
   * `exposedByDefault`. Ports not declared by the node type's metadata
   * (dynamic, user-defined ports) are out of scope — they are inherently
   * wireable and carry no exposure default to check against.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   * @param array<string, array<string, mixed>> $nodesById
   *   Nodes indexed by identifier.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for blocking errors, by reference.
   */
  private function checkEdgeExposure(array $edges, array $nodesById, array &$errors): void {
    // Memoise each node type's metadata exposure defaults: nodeTypeId =>
    // ['input' => [portId => bool], 'output' => [portId => bool]]. NULL marks
    // a type whose metadata could not be resolved (R1 reports the cause).
    $defaults = [];

    foreach ($edges as $index => $edge) {
      $locator = 'edge.' . $index;

      $transportEdge = TransportEdge::fromArray($edge);
      $targetHandle = $transportEdge->getTargetHandle();
      $this->checkEndpointExposed(
        $transportEdge->getTarget(),
        EdgePortClassifier::portName($targetHandle, ReservedName::PORT_INPUT),
        ReservedName::PORT_INPUT,
        $nodesById,
        $defaults,
        $locator,
        self::CODE_EDGE_TARGET_NOT_EXPOSED,
        'lands on',
        $errors,
      );

      $sourceHandle = $transportEdge->getSourceHandle();
      $this->checkEndpointExposed(
        $transportEdge->getSource(),
        EdgePortClassifier::portName($sourceHandle, ReservedName::PORT_OUTPUT),
        ReservedName::PORT_OUTPUT,
        $nodesById,
        $defaults,
        $locator,
        self::CODE_EDGE_SOURCE_NOT_EXPOSED,
        'emits from',
        $errors,
      );
    }
  }

  /**
   * Flags one edge endpoint when it addresses a not-exposed declared port.
   *
   * @param string $nodeId
   *   The endpoint node id.
   * @param string $port
   *   The port name parsed from the handle (empty when unparseable → skip).
   * @param string $direction
   *   ReservedName::PORT_INPUT or ::PORT_OUTPUT.
   * @param array<string, array<string, mixed>> $nodesById
   *   Nodes indexed by identifier.
   * @param array<string, array{input: array<string, bool>, output: array<string, bool>, dynamic: array{input: bool, output: bool}}|null> $defaults
   *   Memoised per-node-type exposure defaults, by reference.
   * @param string $locator
   *   The error locator for this edge.
   * @param string $code
   *   The validation error code to raise.
   * @param string $verb
   *   Human phrasing ("lands on" / "emits from") for the message.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for blocking errors, by reference.
   */
  private function checkEndpointExposed(string $nodeId, string $port, string $direction, array $nodesById, array &$defaults, string $locator, string $code, string $verb, array &$errors): void {
    // No identifiable node or port → nothing to enforce (structural concerns
    // are R5; an unparseable handle carries no port to check).
    if ($nodeId === '' || $port === '' || !isset($nodesById[$nodeId])) {
      return;
    }

    $portDefaults = $this->portExposureDefaults($nodesById[$nodeId], $defaults);
    $key = $direction === ReservedName::PORT_OUTPUT ? 'output' : 'input';
    // A port absent from the metadata defaults is dynamic/user-defined: out of
    // scope (inherently wireable, no default to check).
    if ($portDefaults === NULL || !array_key_exists($port, $portDefaults[$key])) {
      return;
    }

    if (!PortExposure::isExposed(PortExposure::instancePorts($nodesById[$nodeId]), $direction, $port, $portDefaults[$key][$port])) {
      $errors[] = new ValidationError(
        $locator,
        sprintf('Edge %s the not-exposed %s port "%s" of node "%s". Expose the port or remove the edge.', $verb, $key, $port, $nodeId),
        $code,
      );
    }
  }

  /**
   * R14: a declared `data.edgeType` must be a type the engine knows.
   *
   * A non-empty string that {@see EdgeType::isKnown()} refuses is rejected
   * here. Left alone it would fall through to
   * {@see \Drupal\flowdrop\Utility\EdgePortClassifier::edgeType()}'s
   * handle-based classification with no signal that anything was wrong — a
   * typo like `loopbak` silently becomes an ordering edge in the compiled
   * graph, and if it was meant as a loopback it later hard-errors as a
   * forward cycle with no hint of the real cause. Absent, empty and
   * non-string declarations are deliberately NOT errors: they are not a
   * typo, and the handle fallback they trigger is the intended default
   * behavior, not a defect. This check does not replace the classifier's
   * fallback — {@see EdgePortClassifier::edgeType()} keeps it, unconditionally,
   * so a workflow already stored with a bad value still loads and compiles;
   * only a new save is refused.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for blocking errors, by reference.
   */
  private function checkEdgeType(array $edges, array &$errors): void {
    foreach ($edges as $index => $edge) {
      $data = $edge['data'] ?? NULL;
      $edgeType = is_array($data) ? ($data['edgeType'] ?? NULL) : NULL;
      if (!is_string($edgeType) || $edgeType === '' || EdgeType::isKnown($edgeType)) {
        continue;
      }
      $errors[] = new ValidationError(
        'edge.' . $index,
        sprintf('Edge at position %d declares edgeType "%s", which is not a recognised edge type. Use one of: %s.', $index, $edgeType, implode(', ', EdgeType::all())),
        self::CODE_EDGE_TYPE_UNKNOWN,
      );
    }
  }

  /**
   * R16: no edge may target a trigger node's `event` input (SCH-47).
   *
   * The event is filled only by the start of a run. An edge into it would
   * win over the event (DATA-6) and quietly turn the trigger into an ordinary
   * step, so it is refused whatever the port's exposure says.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   * @param array<string, array<string, mixed>> $nodesById
   *   Nodes indexed by identifier.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for blocking errors, by reference.
   */
  private function checkEventInputEdges(array $edges, array $nodesById, array &$errors): void {
    foreach ($edges as $index => $edge) {
      $transportEdge = TransportEdge::fromArray($edge);
      $targetId = $transportEdge->getTarget();
      if (!isset($nodesById[$targetId])) {
        continue;
      }
      if (EdgePortClassifier::portName($transportEdge->getTargetHandle(), ReservedName::PORT_INPUT) !== ReservedName::PORT_EVENT) {
        continue;
      }
      if (!$this->isTriggerNode($nodesById[$targetId])) {
        continue;
      }
      $errors[] = new ValidationError(
        'edge.' . $index,
        sprintf('Edge targets the event input of trigger node "%s". A trigger\'s event comes only from what starts the run; remove the edge.', $targetId),
        self::CODE_EDGE_EVENT_INPUT,
      );
    }
  }

  /**
   * Builds (memoised) a node type's per-port exposure defaults from metadata.
   *
   * @param array<string, mixed> $node
   *   The node whose type's defaults are wanted.
   * @param array<string, array{input: array<string, bool>, output: array<string, bool>, dynamic: array{input: bool, output: bool}}|null> $defaults
   *   Memoised defaults keyed by node type id, by reference.
   *
   * @return array{input: array<string, bool>, output: array<string, bool>, dynamic: array{input: bool, output: bool}}|null
   *   The exposure-default maps, or NULL when the type can't be resolved.
   */
  private function portExposureDefaults(array $node, array &$defaults): ?array {
    $nodeTypeId = NodeAnchor::read($node);
    if ($nodeTypeId === '') {
      return NULL;
    }
    if (array_key_exists($nodeTypeId, $defaults)) {
      return $defaults[$nodeTypeId];
    }

    $metadata = $this->metadataResolver->buildForNodeTypeId($nodeTypeId);
    if ($metadata === NULL) {
      return $defaults[$nodeTypeId] = NULL;
    }

    // `dynamic` records, per side, whether the type opts in to dynamic ports
    // (DYN-7) — what lets checkExposure() accept a port the plugin schema
    // does not declare.
    $map = [
      'input' => [],
      'output' => [],
      'dynamic' => [
        'input' => DynamicPorts::optsIn($metadata->configSchema, 'input'),
        'output' => DynamicPorts::optsIn($metadata->configSchema, 'output'),
      ],
    ];
    foreach ($metadata->inputs as $port) {
      $map['input'][$port->id] = $port->exposedByDefault;
    }
    foreach ($metadata->outputs as $port) {
      $map['output'][$port->id] = $port->exposedByDefault;
    }
    return $defaults[$nodeTypeId] = $map;
  }

  /**
   * Warns when a secret reference is written without its `$` prefix.
   *
   * A secret is referenced as `${{ secrets.NAME }}`. Written as
   * `{{ secrets.NAME }}` it is not a reference at all — it is ordinary
   * PromptTemplate variable syntax, so it silently interpolates to empty and
   * no error surfaces anywhere. That is the one mistake the syntax cannot
   * defend against on its own, and the save boundary is the only place it can
   * be caught.
   *
   * Intentionally a local string check rather than a call into the runtime
   * resolver: flowdrop_workflow sits below flowdrop_runtime in the module
   * layering and must not depend upward.
   *
   * @param string $key
   *   The config key.
   * @param mixed $value
   *   The config value; arrays are walked so references nested in JSON-shaped
   *   config (such as HTTP headers) are covered too.
   * @param string $locatorBase
   *   The locator prefix (e.g. "node.x.config").
   * @param array<int, \Drupal\flowdrop\DTO\ValidationWarning> $warnings
   *   Accumulator for warnings, by reference.
   */
  private function warnOnMalformedSecretReference(string $key, mixed $value, string $locatorBase, array &$warnings): void {
    if (is_array($value)) {
      foreach ($value as $item) {
        $this->warnOnMalformedSecretReference($key, $item, $locatorBase, $warnings);
      }
      return;
    }

    if (!is_string($value) || preg_match('/(?<!\$)\{\{\s*secrets\./', $value) !== 1) {
      return;
    }

    $warnings[] = new ValidationWarning(
      $locatorBase . '.' . $key,
      sprintf('Config "%s" looks like a secret reference but is missing the leading "$". Use ${{ secrets.NAME }}; without it the value is treated as a template variable and resolves to nothing.', $key),
    );
  }

  /**
   * Validates a single config value against its JSON-schema property.
   *
   * Conservative on purpose: only flags unambiguous violations (wrong type,
   * value outside enum/bounds/length, pattern mismatch) so a save is never
   * blocked by a borderline case. A NULL value is treated as unset.
   *
   * @param string $key
   *   The config key.
   * @param mixed $value
   *   The config value.
   * @param array<mixed> $schema
   *   The property schema for this key (an untyped JSON-Schema fragment from
   *   the derived config schema; only string offsets are read).
   * @param string $locatorBase
   *   The locator prefix (e.g. "node.x.config").
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for blocking errors, by reference.
   */
  private function validateConfigValue(string $key, mixed $value, array $schema, string $locatorBase, array &$errors): void {
    if ($value === NULL) {
      return;
    }
    $locator = $locatorBase . '.' . $key;

    $expectedType = $schema['type'] ?? 'mixed';
    if (is_string($expectedType) && !$this->isValidType($value, $expectedType)) {
      $errors[] = new ValidationError(
        $locator,
        sprintf('Config "%s" must be of type "%s".', $key, $expectedType),
        self::CODE_CONFIG_INVALID,
      );
      return;
    }

    if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], TRUE)) {
      $errors[] = new ValidationError(
        $locator,
        sprintf('Config "%s" has a value outside its allowed set.', $key),
        self::CODE_CONFIG_INVALID,
      );
      return;
    }

    if (is_int($value) || is_float($value)) {
      $num = (float) $value;
      if (isset($schema['minimum']) && is_numeric($schema['minimum']) && $num < (float) $schema['minimum']) {
        $errors[] = new ValidationError($locator, sprintf('Config "%s" is below the minimum of %s.', $key, $schema['minimum']), self::CODE_CONFIG_INVALID);
        return;
      }
      if (isset($schema['maximum']) && is_numeric($schema['maximum']) && $num > (float) $schema['maximum']) {
        $errors[] = new ValidationError($locator, sprintf('Config "%s" exceeds the maximum of %s.', $key, $schema['maximum']), self::CODE_CONFIG_INVALID);
        return;
      }
    }

    if (is_string($value)) {
      $len = mb_strlen($value);
      if (isset($schema['minLength']) && is_numeric($schema['minLength']) && $len < (int) $schema['minLength']) {
        $errors[] = new ValidationError($locator, sprintf('Config "%s" is shorter than the minimum length of %d.', $key, (int) $schema['minLength']), self::CODE_CONFIG_INVALID);
        return;
      }
      if (isset($schema['maxLength']) && is_numeric($schema['maxLength']) && $len > (int) $schema['maxLength']) {
        $errors[] = new ValidationError($locator, sprintf('Config "%s" exceeds the maximum length of %d.', $key, (int) $schema['maxLength']), self::CODE_CONFIG_INVALID);
        return;
      }
      if (isset($schema['pattern']) && is_string($schema['pattern']) && $schema['pattern'] !== '') {
        $delimited = '#' . str_replace('#', '\\#', $schema['pattern']) . '#';
        // preg_match returns 0 for an explicit non-match; FALSE means the
        // schema's own pattern is invalid, which is not the author's fault.
        if (@preg_match($delimited, $value) === 0) {
          $errors[] = new ValidationError($locator, sprintf('Config "%s" does not match the required pattern.', $key), self::CODE_CONFIG_INVALID);
        }
      }
    }
  }

  /**
   * Checks a value against a JSON-schema scalar type (lenient).
   *
   * @param mixed $value
   *   The value.
   * @param string $expectedType
   *   The JSON schema type.
   *
   * @return bool
   *   TRUE if the value is acceptable for the type.
   */
  private function isValidType(mixed $value, string $expectedType): bool {
    return match ($expectedType) {
      'string' => is_string($value),
      'integer', 'int' => is_int($value),
      'number' => is_int($value) || is_float($value),
      'boolean', 'bool' => is_bool($value),
      'array' => is_array($value),
      'object' => is_array($value) || is_object($value),
      'null' => $value === NULL,
      default => TRUE,
    };
  }

  /**
   * R4 + R10: exposure-map integrity for one side.
   *
   * R4 guards the map's own integrity (name format, per-side uniqueness,
   * name not reserved by the runtime, referenced node exists, referenced
   * port is declared by the plugin). R10 then requires the targeted port to
   * be *exposed on the instance* —
   * the exposure-map twin of R7's edge rule: hidden means hidden, so a port
   * the author hid on the canvas cannot be the source of a workflow-level
   * input or output either. Effective exposure is resolved exactly as R7
   * resolves it ({@see portExposureDefaults} + {@see PortExposure::isExposed}:
   * instance `config.ports[].exposed` override, else the port's metadata
   * `exposedByDefault`). The two rules stay disjoint by construction — R7
   * inspects edges, R10 inspects exposure entries — so one hidden port never
   * earns the same entry two reports. A port the metadata does not declare
   * (dynamic/user-defined) carries no exposure default and is out of R10's
   * scope, mirroring R7.d.
   *
   * A port the plugin schema does not declare is still accepted when the
   * node instance defines it in its own `dynamicInputs` / `dynamicOutputs`
   * and the node type opts in to dynamic ports for that side (DYN-6, DYN-7);
   * a declared port of the same name wins (DYN-5). Such a port is judged by
   * the fragment its definition stands for ({@see DynamicPorts}) for R15.d,
   * and skips R10. Anything else stays `R4_PORT_MISSING`.
   *
   * @param array<int, array<string, mixed>> $entries
   *   The exposure entries for this side. Entries may carry author metadata
   *   (title/description/examples); it is ignored here.
   * @param string $side
   *   The exposure side ('input' or 'output').
   * @param array<string, array<string, mixed>> $nodesById
   *   Nodes indexed by identifier.
   * @param array<string, \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface|null> $instances
   *   Memoised plugin instances, by reference. NULL marks a plugin that could
   *   not be constructed (already reported by R1).
   * @param array<string, array{input: array<string, bool>, output: array<string, bool>, dynamic: array{input: bool, output: bool}}|null> $exposureDefaults
   *   Memoised per-node-type exposure defaults, by reference (shared with the
   *   other side's pass).
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for validation errors, by reference.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationWarning> $warnings
   *   Accumulator for validation warnings, by reference.
   *
   * @phpstan-param list<array{name?: string, node_id?: string, port?: string, ...<string, mixed>}> $entries
   */
  private function checkExposure(array $entries, string $side, array $nodesById, array &$instances, array &$exposureDefaults, array &$errors, array &$warnings): void {
    $seenNames = [];
    // Turn value => the exposed name that holds it first (R15.c).
    $seenTurns = [];

    foreach ($entries as $index => $entry) {
      $locator = sprintf('schema.%s.%d', $side, $index);
      $name = (string) ($entry['name'] ?? '');
      $nodeId = (string) ($entry['node_id'] ?? '');
      $port = (string) ($entry['port'] ?? '');

      // \z (not $) anchors to the true end of the subject: $ also matches
      // just before a trailing "\n", which would let "port\n" through as
      // if it were the valid name "port" (DYN-3).
      if (!preg_match('/^[a-z0-9_-]+\z/', $name)) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Exposed name "%s" must match [a-z0-9_-]+.', $name),
          self::CODE_NAME_FORMAT,
        );
      }

      if (isset($seenNames[$name])) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Exposed name "%s" is duplicated.', $name),
          self::CODE_NAME_DUPLICATE,
        );
      }
      $seenNames[$name] = TRUE;

      // R4.e: an exposed name must not collide with a name the runtime
      // injects into the manifest itself (e.g. ReservedName::INTERRUPT_ID).
      // R4.a's format regex admits `__`-prefixed names, so without this
      // check an author could expose a port under a reserved name and have
      // it silently shadowed by the injected value.
      if (in_array($name, ReservedName::reservedExposureNames(), TRUE)) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Exposed name "%s" is reserved by the runtime and cannot be used.', $name),
          self::CODE_NAME_RESERVED,
        );
      }

      $turn = $this->checkTurn($entry, $side, $locator, $name, $seenTurns, $errors);
      // R15.g: `turn` itself is deprecated; its shape is still held to R15.a-f
      // above until it is removed.
      if (($entry['turn'] ?? NULL) !== NULL) {
        $warnings[] = new ValidationWarning(
          $locator,
          sprintf('Workflow %s "%s" has a chat turn, which is deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. Set the chat up in the workflow\'s Playground settings instead.', $side, $name),
          self::CODE_TURN_DEPRECATED,
        );
      }

      if (!isset($nodesById[$nodeId])) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Node "%s" referenced by exposure "%s" no longer exists.', $nodeId, $name),
          self::CODE_NODE_MISSING,
        );
        continue;
      }

      $plugin = $this->resolvePlugin($nodesById[$nodeId], $instances);
      if (!$plugin instanceof FlowDropNodeProcessorInterface) {
        // No (resolvable) plugin to check the port against. A missing plugin
        // is already reported once by R1; don't double-report per port.
        continue;
      }

      $schema = $side === 'input' ? $plugin->getParameterSchema() : $plugin->getOutputSchema();
      $properties = is_array($schema['properties'] ?? NULL) ? $schema['properties'] : [];
      $fragment = $properties[$port] ?? NULL;
      $dynamic = FALSE;
      if (!isset($properties[$port])) {
        // A port the plugin does not declare may still be one this instance
        // defines (DYN-6): accepted only on a type that opts in to dynamic
        // ports for this side (DYN-7). A declared port always wins (DYN-5).
        $def = DynamicPorts::definition($nodesById[$nodeId], $side, $port);
        $optedIn = $def !== NULL
          && ($this->portExposureDefaults($nodesById[$nodeId], $exposureDefaults)['dynamic'][$side] ?? FALSE);
        if ($def === NULL || !$optedIn) {
          $errors[] = new ValidationError(
            $locator,
            sprintf('Port "%s" is not declared by plugin "%s" (exposure "%s").', $port, $this->executorPlugin($nodesById[$nodeId]), $name),
            self::CODE_PORT_MISSING,
          );
          continue;
        }
        $fragment = DynamicPorts::schemaFragment($def);
        $dynamic = TRUE;
      }

      // R15.d: a turn value only lands on a port whose lane can carry it.
      // Judged against the lane the editor shows for the port (the same
      // resolution the schema snapshot stamps, MAN-21), so the two never
      // disagree about what the port holds.
      if ($turn !== NULL && is_array($fragment)) {
        $lane = $this->metadataResolver->resolvePortLane(array_filter($fragment, 'is_string', ARRAY_FILTER_USE_KEY));
        if (!$turn->acceptsLane($lane)) {
          $errors[] = new ValidationError(
            $locator,
            sprintf('Workflow %s "%s" has chat turn "%s", but its port "%s" of node "%s" carries "%s" data, which cannot hold it.', $side, $name, $turn->value, $port, $nodeId, $lane),
            self::CODE_TURN_TYPE,
          );
        }
      }

      // R10: the entry must target a port that is exposed on the instance.
      // Resolution is R7's, verbatim: instance config.ports override, else
      // the metadata default. A port absent from the metadata defaults is
      // dynamic/user-defined — no default to enforce against, out of scope.
      if ($dynamic) {
        continue;
      }
      $portDefaults = $this->portExposureDefaults($nodesById[$nodeId], $exposureDefaults);
      if ($portDefaults === NULL || !array_key_exists($port, $portDefaults[$side])) {
        continue;
      }
      $direction = $side === 'output' ? ReservedName::PORT_OUTPUT : ReservedName::PORT_INPUT;
      if (!PortExposure::isExposed(PortExposure::instancePorts($nodesById[$nodeId]), $direction, $port, $portDefaults[$side][$port])) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Workflow %s "%s" targets the not-exposed %s port "%s" of node "%s". Expose the port on the node or remove the exposure entry.', $side, $name, $side, $port, $nodeId),
          self::CODE_EXPOSURE_HIDDEN_PORT,
        );
      }
    }
  }

  /**
   * R15.a-c,e: an exposure entry's chat-turn annotation and its `meta`.
   *
   * `turn` is optional; absent (or NULL) is a port that plays no part in a
   * turn. Present, it must be a value of the closed vocabulary (R15.a), on
   * the side that value belongs to (R15.b), and — inputs only — held by at
   * most one entry per side (R15.c, the repeat is charged, the first holder
   * keeps it; `reply` is unbounded). `meta`, when present, must be a mapping
   * (R15.e), and on a `history` entry its `limit`, when given, a positive
   * integer (R15.e). Everything else in `meta` is the author's and is not
   * judged.
   *
   * @param array<string, mixed> $entry
   *   The exposure entry.
   * @param string $side
   *   The exposure side, 'input' or 'output'.
   * @param string $locator
   *   The entry's `schema.{side}.{index}` locator.
   * @param string $name
   *   The entry's exposed name, for the messages.
   * @param array<string, string> $seenTurns
   *   Turn value => first holder's name, by reference.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationError> $errors
   *   Accumulator for validation errors, by reference.
   *
   * @return \Drupal\flowdrop_workflow\Enum\InterfaceTurn|null
   *   The entry's turn when it is valid on this side (for R15.d), else NULL.
   */
  private function checkTurn(array $entry, string $side, string $locator, string $name, array &$seenTurns, array &$errors): ?InterfaceTurn {
    $meta = $entry['meta'] ?? NULL;
    if ($meta !== NULL && (!is_array($meta) || ($meta !== [] && array_is_list($meta)))) {
      $errors[] = new ValidationError(
        $locator,
        sprintf('Workflow %s "%s" has a "meta" value that is not a mapping.', $side, $name),
        self::CODE_TURN_META_INVALID,
      );
      $meta = NULL;
    }

    $raw = $entry['turn'] ?? NULL;
    if ($raw === NULL) {
      return NULL;
    }

    $turn = is_string($raw) ? InterfaceTurn::tryFrom($raw) : NULL;
    if ($turn === NULL) {
      $errors[] = new ValidationError(
        $locator,
        sprintf(
          'Workflow %s "%s" has chat turn "%s", which is not one of: %s.',
          $side,
          $name,
          is_scalar($raw) ? (string) $raw : get_debug_type($raw),
          implode(', ', array_map(static fn(InterfaceTurn $t): string => $t->value, InterfaceTurn::forSide($side))),
        ),
        self::CODE_TURN_UNKNOWN,
      );
      return NULL;
    }

    if ($turn->side() !== $side) {
      $errors[] = new ValidationError(
        $locator,
        sprintf('Workflow %s "%s" has chat turn "%s", which only applies to %ss.', $side, $name, $turn->value, $turn->side()),
        self::CODE_TURN_DIRECTION,
      );
      return NULL;
    }

    if (!$turn->isUnbounded()) {
      if (isset($seenTurns[$turn->value])) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Workflow %s "%s" has chat turn "%s", which %s "%s" already has; a workflow takes at most one %s per turn value.', $side, $name, $turn->value, $side, $seenTurns[$turn->value], $side),
          self::CODE_TURN_DUPLICATE,
        );
      }
      else {
        $seenTurns[$turn->value] = $name;
      }
    }

    if ($turn === InterfaceTurn::History && is_array($meta) && array_key_exists(InterfaceTurn::META_LIMIT, $meta)) {
      $limit = $meta[InterfaceTurn::META_LIMIT];
      if (!is_int($limit) || $limit < 1) {
        $errors[] = new ValidationError(
          $locator,
          sprintf('Workflow %s "%s" is the chat history, and its meta.limit must be a positive integer.', $side, $name),
          self::CODE_TURN_META_INVALID,
        );
      }
    }

    return $turn;
  }

  /**
   * Warns about nodes wired downstream of a terminal node.
   *
   * A terminal node (TerminalNodeProcessorInterface, e.g. Stop) ends the run
   * when reached, so any node wired after it can never execute. Non-blocking:
   * the graph is still valid — the downstream nodes are simply dead — so this
   * is a warning, not an error.
   *
   * Terminal-ness is read from the plugin definition's class via
   * is_subclass_of (no instantiation), keeping the validator's laziness
   * contract: a plugin is constructed only for exposed-port checks, never here.
   * Only edge SOURCES are inspected — a node with nothing wired after it can
   * carry no dead downstream — so an edgeless workflow looks nothing up.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   * @param array<string, array<string, mixed>> $nodesById
   *   Nodes indexed by identifier.
   * @param array<int, \Drupal\flowdrop\DTO\ValidationWarning> $warnings
   *   Accumulator for non-blocking warnings, by reference.
   */
  private function checkTerminalReachability(array $edges, array $nodesById, array &$warnings): void {
    $isTerminal = [];
    foreach ($edges as $index => $edge) {
      $transportEdge = TransportEdge::fromArray($edge);
      $source = $transportEdge->getSource();
      // A dangling source is R8's concern, not ours.
      if (!isset($nodesById[$source])) {
        continue;
      }
      $isTerminal[$source] ??= $this->isTerminalNode($nodesById[$source]);
      if ($isTerminal[$source]) {
        $warnings[] = new ValidationWarning(
          'edge.' . $index,
          sprintf('Node "%s" is wired after terminal node "%s"; it can never execute because the run stops there.', $transportEdge->getTarget(), $source),
        );
      }
    }
  }

  /**
   * Whether a node's processor is a terminal node, without constructing it.
   *
   * @param array<string, mixed> $node
   *   The node.
   *
   * @return bool
   *   TRUE if the node's executor plugin implements
   *   TerminalNodeProcessorInterface.
   */
  private function isTerminalNode(array $node): bool {
    $pluginId = $this->executorPlugin($node);
    if ($pluginId === '') {
      return FALSE;
    }
    $definition = $this->pluginManager->getDefinition($pluginId, FALSE);
    if (!is_array($definition) || !isset($definition['class'])) {
      return FALSE;
    }
    $class = $definition['class'];
    return is_string($class) && is_subclass_of($class, TerminalNodeProcessorInterface::class);
  }

  /**
   * Whether a node's executor plugin is a trigger node processor.
   *
   * @param array<string, mixed> $node
   *   The node.
   *
   * @return bool
   *   TRUE when the node type's plugin class implements
   *   TriggerNodeProcessorInterface.
   */
  private function isTriggerNode(array $node): bool {
    $pluginId = $this->executorPlugin($node);
    if ($pluginId === '') {
      return FALSE;
    }
    $definition = $this->pluginManager->getDefinition($pluginId, FALSE);
    $class = is_array($definition) ? ($definition['class'] ?? NULL) : NULL;
    return is_string($class) && is_subclass_of($class, TriggerNodeProcessorInterface::class);
  }

  /**
   * Returns the memoised plugin instance for a node, or NULL.
   *
   * @param array<string, mixed> $node
   *   The node.
   * @param array<string, \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface|null> $instances
   *   Memoised plugin instances, by reference.
   */
  private function resolvePlugin(array $node, array &$instances): ?FlowDropNodeProcessorInterface {
    $pluginId = $this->executorPlugin($node);
    if ($pluginId === '') {
      return NULL;
    }
    if (array_key_exists($pluginId, $instances)) {
      return $instances[$pluginId];
    }

    $instance = NULL;
    try {
      $candidate = $this->pluginManager->createInstance($pluginId);
      if ($candidate instanceof FlowDropNodeProcessorInterface) {
        $instance = $candidate;
      }
    }
    catch (PluginException) {
      // Leave $instance NULL; R1 reports the missing plugin.
    }
    return $instances[$pluginId] = $instance;
  }

  /**
   * Indexes nodes by their identifier.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes to index.
   *
   * @return array<string, array<string, mixed>>
   *   Nodes keyed by identifier; nodes without an id are skipped.
   */
  private function indexNodes(array $nodes): array {
    $indexed = [];
    foreach ($nodes as $node) {
      $id = $this->nodeId($node);
      if ($id !== '') {
        $indexed[$id] = $node;
      }
    }
    return $indexed;
  }

  /**
   * Extracts a node's identifier.
   *
   * @param array<string, mixed> $node
   *   The node.
   */
  private function nodeId(array $node): string {
    $id = $node['id'] ?? '';
    return is_scalar($id) ? (string) $id : '';
  }

  /**
   * Resolves a node's executor plugin id.
   *
   * Resolves the authoritative plugin declared by the node type entity (keyed
   * by the persisted `metadata.node_type_id` anchor). Returns an empty string
   * when the node type can no longer be resolved.
   *
   * @param array<string, mixed> $node
   *   The node.
   */
  private function executorPlugin(array $node): string {
    $nodeTypeId = NodeAnchor::read($node);
    if ($nodeTypeId !== '') {
      $resolved = $this->metadataResolver->resolveExecutorPlugin($nodeTypeId);
      if ($resolved !== NULL) {
        return $resolved;
      }
    }
    return '';
  }

}
