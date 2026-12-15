<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ConfigEdit\ConfigEdit;
use Drupal\flowdrop\DTO\ConfigEdit\ExternalEditLink;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\NodeMetadata\NodePort;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ParameterProvenanceInterface;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use Drupal\flowdrop\Enum\PortDataType;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\CancellableNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ConfigEditProviderInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ResumableNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolForwardingConsumerInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareTrait;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_interrupt\DTO\ExecutionStamp;
use Drupal\flowdrop_interrupt\Message\LinkedInterruptMessage;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface;
use Drupal\flowdrop_runtime\Event\SessionContext;
use Drupal\flowdrop_workflow_executor\Message\PipelineCompletionSentinelMessage;
use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Service\Runtime\ConnectedInputResolver;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus;
use Drupal\flowdrop_workflow_executor\Plugin\Deriver\WorkflowNodeDeriver;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Typed workflow-as-node derivative plugin.
 *
 * Each FlowDropWorkflow config entity surfaces as a `workflow:<id>`
 * derivative. The plugin's parameter and output schemas come straight from
 * the target workflow's declared FlowDrop Schema. Execution delegates to
 * WorkflowExecutionServiceInterface — the same code path WorkflowExecutor
 * uses — so recursion guard, circular-reference detection, and queue
 * dispatch are shared.
 *
 * For runtime/late-binding dispatch (selecting the workflow at runtime),
 * use the existing WorkflowExecutor plugin instead.
 *
 * Its ports and its edit link's target name are read from the target
 * workflow, so it is a cache dependency: metadata built from it (the cached
 * node type API responses) carries the workflow's cache tags and is rebuilt
 * when the workflow is saved.
 *
 * @phpstan-import-type ProcessorSchema from \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface
 * @phpstan-import-type PropertySchema from \Drupal\flowdrop_node_type\Service\NodeMetadataResolver
 *
 * @api
 */
#[FlowDropNodeProcessor(
  id: 'flowdrop_workflow',
  label: new TranslatableMarkup('Run Workflow'),
  description: 'Run another FlowDrop workflow with typed inputs/outputs',
  deriver: WorkflowNodeDeriver::class,
)]
final class WorkflowNode extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface, CancellableNodeProcessorInterface, ResumableNodeProcessorInterface, ConfigEditProviderInterface, ToolForwardingConsumerInterface, CacheableDependencyInterface {

  // A tool CONSUMER, never a passthrough: the tools wired into this node are
  // not offered onward in the parent graph, they are handed to the child run
  // as a typed argument of its execution (see forwardedToolBinding()). The
  // hydrated collection itself is never invoked here — the references are
  // read off the parent's tool plan — but being ToolsAware is what lets the
  // plan builder accept tool edges into this node and what puts it under the
  // forwarding consumer's scheduling rule.
  use ToolsAwareTrait;

  /**
   * JSON Schema's seven type words — the whole of SCH-34's vocabulary.
   *
   * Spelled out here rather than derived from PortDataType, because it is
   * deliberately the OTHER vocabulary: the point of the check below is that
   * a value in one is not a value in the other.
   */
  private const JSON_SCHEMA_TYPES = [
    'string', 'number', 'integer', 'boolean', 'null', 'object', 'array',
  ];

  /**
   * Informal `type` spellings, mapped to the JSON Schema word they meant.
   *
   * These are not lanes and never were — nothing has ever formally declared
   * them — but they exist in stored snapshots, which is why
   * {@see \Drupal\flowdrop_workflow\Utility\SchemaFragmentChecker::kind()}
   * keeps an arm for each and classifies them rather than falling through.
   * This is the same list, read the same way: a stored `type: float` means
   * `number`, so it is REWRITTEN and not discarded. Deleting it here would
   * drop the port to the sink while the launch boundary went on treating it
   * as numeric — the two readers disagreeing again, in a new place.
   */
  private const INFORMAL_TYPE_SPELLINGS = [
    'int' => 'integer',
    'float' => 'number',
    'double' => 'number',
    'decimal' => 'number',
    'bool' => 'boolean',
    'list' => 'array',
    'map' => 'object',
  ];

  /**
   * The execution modes this node can support.
   *
   * WorkflowExecutionMode is shared with WorkflowExecutor, which implements a
   * third case, `job_fire_forget`. That one is not merely unimplemented here —
   * this plugin cannot carry it, for a structural reason worth recording so
   * nobody re-adds it to the list.
   *
   * `job` and `job_async` are output-EQUIVALENT: both fill the sub-workflow's
   * declared output ports, async just later, on resume. Choosing between them
   * changes scheduling, so it is safe to decide per execution, which is why
   * `executionMode` is connectable.
   *
   * Fire-and-forget is not in that set. A parent that never learns the outcome
   * has nothing to put in those ports, so the mode changes the node's SHAPE
   * rather than its scheduling. Suppressing ports is something FlowDrop already
   * knows how to do — an unexposed output does not exist on the instance, is
   * not wireable (R7) and does not deliver (`filterUnexposedOutputs`) — but
   * exposure resolves from CONFIG, so it has to be decided before the run.
   * `connectable`/`configurable` are per-PROPERTY gates (CFG-1), and there is
   * no way to make one *value* of an enum config-only while its siblings stay
   * wireable. So a detached run cannot be a value of this property: it needs
   * its own config-only setting, or its own derivative with no output ports.
   *
   * Until then the declared `enum` is built from this list and process()
   * rejects anything outside it, so the modes offered and the modes supported
   * cannot drift apart.
   *
   * @var list<\Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode>
   */
  private const SUPPORTED_MODES = [
    WorkflowExecutionMode::Job,
    WorkflowExecutionMode::JobAsync,
  ];

  /**
   * The current execution context, if any.
   */
  protected ?ExecutionContextDTO $executionContext = NULL;

  /**
   * Constructs a WorkflowNode object.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface $workflowExecutionService
   *   The workflow execution service.
   * @param \Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface $schemaResolver
   *   The workflow schema resolver.
   * @param \Drupal\flowdrop_interrupt\Service\InterruptManagerInterface|null $interruptManager
   *   The interrupt manager, if the interrupt module is installed.
   * @param \Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface|null $messageBus
   *   The interrupt message bus, if the interrupt module is installed.
   * @param \Drupal\Core\Config\ConfigFactoryInterface|null $configFactory
   *   Reads the site default for session sharing. NULL (dependency-light unit
   *   tests) means the shipped default, TRUE.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected WorkflowExecutionServiceInterface $workflowExecutionService,
    protected WorkflowSchemaResolverInterface $schemaResolver,
    protected ?InterruptManagerInterface $interruptManager = NULL,
    protected ?InterruptMessageBusInterface $messageBus = NULL,
    protected ?ConfigFactoryInterface $configFactory = NULL,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('flowdrop_workflow_executor.service'),
      $container->get('flowdrop_workflow.schema_resolver'),
      $container->has('flowdrop_interrupt.manager') ? $container->get('flowdrop_interrupt.manager') : NULL,
      $container->has('flowdrop_interrupt.message_bus') ? $container->get('flowdrop_interrupt.message_bus') : NULL,
      $container->get('config.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function setExecutionContext(ExecutionContextDTO $context): void {
    $this->executionContext = $context;
  }

  /**
   * {@inheritdoc}
   *
   * Surface an "Edit Workflow" link that opens the referenced sub-workflow in
   * the editor. Unlike WorkflowExecutor — which selects its target at config
   * time and templates the URL from `config.workflow_id` — each WorkflowNode
   * derivative targets a fixed workflow baked into the plugin definition by
   * WorkflowNodeDeriver, so the URL is resolved literally here with no
   * parameter mapping.
   */
  public function getConfigEdit(): ConfigEdit {
    $definition = $this->getPluginDefinition();
    $workflowId = is_array($definition) ? ($definition['workflow_id'] ?? '') : '';
    if (!is_string($workflowId) || $workflowId === '') {
      // No resolvable target (should not happen for a real derivative) — omit
      // the link rather than emit a broken URL.
      return new ConfigEdit();
    }

    return new ConfigEdit(
      externalEditLink: new ExternalEditLink(
        url: sprintf('/admin/flowdrop/workflows/%s/editor', $workflowId),
        label: 'Edit Workflow',
        icon: 'mdi:sitemap-outline',
        openInNewTab: TRUE,
        // The target's own label, so the editor need not parse it out of the
        // node-type label. Empty (and so omitted) when it cannot be loaded.
        targetName: (string) $this->loadWorkflow()?->label(),
      ),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   *
   * The target workflow's tags. When it cannot be loaded, the workflow list
   * tag, so creating it again rebuilds what was built without it.
   */
  public function getCacheTags(): array {
    return $this->loadWorkflow()?->getCacheTags() ?? ['config:flowdrop_workflow_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return Cache::PERMANENT;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    $workflow = $this->loadWorkflow();
    $schema = $workflow !== NULL
      ? ($workflow->getParameterSchema() ?? ['type' => 'object', 'properties' => []])
      : ['type' => 'object', 'properties' => []];
    // Declare ReservedName::INTERRUPT_ID so the runtime's parameter resolver
    // passes it through on resume invocations. Without this entry the
    // resolver strips it (only declared params are forwarded), and both the
    // ResumableNodeProcessor dispatch and the inline resume guard below
    // would receive NULL — causing the node to re-dispatch the sub-workflow
    // instead of returning cached outputs.
    $properties = [];
    $rawProperties = $schema['properties'] ?? NULL;
    if (is_array($rawProperties)) {
      foreach ($rawProperties as $name => $property) {
        if (is_array($property)) {
          $properties[(string) $name] = $property;
        }
      }
    }
    // A tool-typed exposure is published under the RESERVED tool port name,
    // whatever the author called the exposure: the edge grammar classifies a
    // connection as a tool edge by the target port's reserved name
    // (EdgePortClassifier), so this is the only spelling under which the
    // parent's tool nodes can be wired in as tools rather than as data. One
    // port: a component exposes one tool port; the first exposure is the one
    // forwarded tools land on.
    $toolExposures = self::toolExposures($workflow);
    if ($toolExposures !== []) {
      $first = $properties[$toolExposures[0]] ?? [];
      foreach ($toolExposures as $exposure) {
        unset($properties[$exposure]);
      }
      $properties[ReservedName::PORT_TOOL] = [
        'x-data-type' => 'tool',
        'title' => is_string($first['title'] ?? NULL) ? $first['title'] : 'Tools',
        'description' => is_string($first['description'] ?? NULL)
          ? $first['description']
          : 'Tools handed to the sub-workflow; it receives them on its exposed tool port.',
        'connectable' => TRUE,
        'configurable' => FALSE,
      ];
    }
    $properties[ReservedName::INTERRUPT_ID] = [
      'type' => 'string',
      'description' => 'Internal: Interrupt ID for resume operations',
      'connectable' => FALSE,
      'configurable' => FALSE,
    ];
    // Execution mode is deliberately NOT a `__`-prefixed internal param.
    // Internal params can never take a config value (CFG-5 gates Priority 2
    // on !isInternal), and this setting needs both directions: an author
    // configures a child's mode on the node, and a parent whose business
    // logic decides the mode at run time wires a value in. That is the
    // ordinary precedence chain — wire, then config, then default
    // (CFG-4/5/6) — which is available only to a normal connectable +
    // configurable param.
    //
    // The constraint is spelled `enum` and not `oneOf`: ParameterResolver's
    // validator speaks enum (strict in_array) and does not speak oneOf, so
    // this is the form that actually rejects a bad value rather than merely
    // describing one.
    //
    // The enum is SUPPORTED_MODES, not WorkflowExecutionMode::cases(). The type
    // is shared with WorkflowExecutor, which implements a mode this node
    // structurally cannot (see SUPPORTED_MODES); publishing every case offered
    // `job_fire_forget` in the UI and then ran the sub-workflow synchronously
    // and reported success. The dropdown and the behaviour are one list.
    //
    // The two flags below are form-time suggestions only; CFG-1 reads the
    // effective gates from the node type entity and fails them closed. A node
    // type where nobody ticked either box therefore resolves through CFG-6 to
    // the default, WorkflowExecutionMode::Job, and the parent waits for the
    // child exactly as it did before this parameter existed. Async is opt-in
    // twice — a gate opened, then a value supplied — so nothing needs
    // migrating for an existing site to keep behaving as it always has.
    //
    // Skipped when the sub-workflow declares a port of the same name. These
    // properties are the target workflow's own input ports, so the namespace
    // belongs to its author; injecting over it would silently replace a
    // declared port. Author's declaration wins, per the same precedence
    // SCH-32 applies to a plugin-declared `loop_back`.
    if (!self::subWorkflowClaimsExecutionMode($workflow)) {
      $properties[ReservedName::EXECUTION_MODE] = [
        'type' => 'string',
        'title' => 'Execution Mode',
        'description' => 'How to run the sub-workflow: "job" waits for it inline, "job_async" dispatches it to the queue and pauses this workflow until it completes.',
        'enum' => array_map(
          static fn(WorkflowExecutionMode $mode): string => $mode->value,
          self::SUPPORTED_MODES,
        ),
        'default' => WorkflowExecutionMode::Job->value,
        'connectable' => TRUE,
        'configurable' => TRUE,
      ];
    }
    // Session sharing (D9): whether the child runs in the parent run's
    // session, and so whether the rows it writes appear in the parent's
    // conversation. Same family, same gates and same author-wins rule as the
    // execution mode above. The declared default is the SITE default, read
    // at schema time so a form shows what an unconfigured node will do;
    // process() re-reads the setting for a value the bag only defaulted, so
    // a default captured by an older schema never outlives a settings change.
    if (!self::subWorkflowClaims($workflow, ReservedName::SHARE_SESSION)) {
      $properties[ReservedName::SHARE_SESSION] = [
        'type' => 'boolean',
        'title' => 'Share session',
        'description' => "Run the sub-workflow in this workflow's session, so its messages appear in the same conversation. Off gives it a session of its own. Synchronous runs only.",
        'default' => $this->siteSharesSessions(),
        'connectable' => TRUE,
        'configurable' => TRUE,
      ];
    }
    $schema['properties'] = $properties;
    // The stored snapshot is constrained to the FlowDrop Schema contract
    // subset (WorkflowDefinitionInterface::getParameterSchema()), so after
    // the structural pass above the properties conform to the shape.
    /** @var ProcessorSchema $schema */
    return $schema;
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    $workflow = $this->loadWorkflow();
    $stored = $workflow?->getOutputSchema();
    if (!is_array($stored)) {
      return ['type' => 'object', 'properties' => []];
    }

    // The snapshot is read from storage, so its shape is a CLAIM rather than
    // a guarantee, and this node's output schema is the sub-workflow's — the
    // one schema in the tree that no plugin author writes and no analyser
    // can see. Every other SCH-34 site is enforced statically; this one has
    // to be enforced at the read, or a workflow snapshotted before SCH-34
    // re-introduces a lane name in `type` on the far side of the gate.
    $properties = [];
    $storedProperties = $stored['properties'] ?? [];
    if (is_array($storedProperties)) {
      foreach ($storedProperties as $name => $property) {
        if (is_array($property)) {
          $properties[(string) $name] = self::normalizeStoredProperty($property);
        }
      }
    }

    return ['type' => 'object', 'properties' => $properties];
  }

  /**
   * Brings one stored property fragment up to SCH-34.
   *
   * A stored `type` gets one of three answers, in order:
   *
   * - one of JSON Schema's seven words, or an informal spelling of one
   *   ({@see self::INFORMAL_TYPE_SPELLINGS}): kept, normalized to the word.
   *   A `float` is a `number`, and the launch boundary has always read it
   *   that way — dropping it here would be a new disagreement, not a fix.
   * - a shipped LANE name, which a pre-2.x author wrote into the wrong key:
   *   moved to where a lane belongs, `x-data-type`, leaving the shape
   *   undeclared, which is what it always actually was.
   * - anything else: removed. SCH-35 answers an absent `type` with the sink,
   *   which is the lane the unrecognised value was resolving to anyway.
   *
   * The ARRAY form (`['string', 'null']`) is normalized member by member,
   * because it is the form no analyser can see through and therefore the one
   * a lane name survives in.
   *
   * @param array<mixed> $property
   *   The stored property fragment.
   *
   * @return array<string, mixed>
   *   The fragment with `type` restricted to SCH-34's vocabulary.
   *
   * @phpstan-return PropertySchema
   */
  private static function normalizeStoredProperty(array $property): array {
    /** @var array<string, mixed> $normalized */
    $normalized = [];
    foreach ($property as $key => $value) {
      $normalized[(string) $key] = $value;
    }

    $type = $normalized['type'] ?? NULL;
    if (!is_string($type) && !is_array($type)) {
      /** @var PropertySchema $normalized */
      return $normalized;
    }

    $words = [];
    $lane = NULL;
    foreach (is_array($type) ? $type : [$type] as $member) {
      if (!is_string($member)) {
        continue;
      }
      $word = self::INFORMAL_TYPE_SPELLINGS[strtolower(trim($member))] ?? $member;
      if (in_array($word, self::JSON_SCHEMA_TYPES, TRUE)) {
        $words[] = $word;
        continue;
      }
      // Not a shape in any spelling, so it is a lane in the wrong key. The
      // first one wins; a fragment naming two lanes has no answer to give.
      if ($lane === NULL && PortDataType::isShipped($member)) {
        $lane = $member;
      }
    }

    $words = array_values(array_unique($words));
    if ($words === []) {
      unset($normalized['type']);
    }
    else {
      $normalized['type'] = is_array($type) ? $words : $words[0];
    }
    if ($lane !== NULL && !isset($normalized['x-data-type'])) {
      $normalized['x-data-type'] = $lane;
    }

    /** @var PropertySchema $normalized */
    return $normalized;
  }

  /**
   * {@inheritdoc}
   *
   * Resume hook invoked when a previously raised WorkflowExecution interrupt
   * (sentinel-linked, async-dispatched, or sync→HITL-bubbled) has resolved.
   * The cascade subscriber stores the sub-pipeline's outputs in the
   * interrupt's response_data; this method returns those outputs as the
   * node's outputs so downstream nodes see the same result they would have
   * had the sub-workflow run synchronously to completion.
   *
   * When the cached outputs are missing or empty (sub failed, cancelled,
   * or wrote no outputs), return an empty array — downstream gateways will
   * see "no inputs from this branch" and behave as if the sub produced
   * nothing.
   */
  public function resume(
    ResolvedInterruptInterface $interrupt,
    ParameterBagInterface $params,
  ): array {
    $response = $interrupt->getResponseData();
    if (!is_array($response)) {
      return [];
    }
    $outputs = $response['outputs'] ?? NULL;
    if (!is_array($outputs)) {
      return [];
    }
    // Translate the sub-workflow's node-keyed outputs to its declared
    // output-port keys so this node's downstream consumers see the public
    // contract (e.g. `text` / `result`) instead of the sub's internal node
    // ids (`text_output.3` / `prompt_template.1`). Falls back to the raw
    // node-keyed outputs when the workflow isn't loadable.
    $workflow = $this->loadWorkflow();
    if ($workflow !== NULL) {
      return $this->schemaResolver->extractOutputs($workflow, self::nodeKeyedOutputs($outputs));
    }
    $raw = [];
    foreach ($outputs as $key => $value) {
      $raw[(string) $key] = $value;
    }
    return $raw;
  }

  /**
   * Re-keys stored node-keyed outputs for the schema resolver.
   *
   * The interrupt's response_data and the execution result are decoded
   * storage — `array<mixed, mixed>` to PHPStan. Non-array node entries are
   * skipped (the resolver could not index into them anyway); string-casting
   * the keys is a no-op for the node-id-keyed maps actually produced.
   *
   * @param array<mixed, mixed> $outputs
   *   The raw node-keyed outputs.
   *
   * @return array<string, array<string, mixed>>
   *   The re-keyed outputs.
   */
  private static function nodeKeyedOutputs(array $outputs): array {
    $rows = [];
    foreach ($outputs as $nodeId => $nodeOutputs) {
      if (!is_array($nodeOutputs)) {
        continue;
      }
      $row = [];
      foreach ($nodeOutputs as $key => $value) {
        $row[(string) $key] = $value;
      }
      $rows[(string) $nodeId] = $row;
    }
    return $rows;
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $workflow = $this->loadWorkflow();
    if ($workflow === NULL) {
      throw new \RuntimeException(sprintf(
        'WorkflowNode: target workflow not found for plugin %s',
        $this->getPluginId(),
      ));
    }

    // Resume invocations land in resume() via ResumableNodeProcessorInterface
    // — the runtime's NodeRuntimeService::resolveResumeInterrupt() detects
    // the resolved interrupt and dispatches there. process() runs for the
    // initial invocation and for pending interrupts (no resolved entity to
    // hand off to resume() yet).
    //
    // Translate the named inputs the canvas passes into node-keyed
    // initialData via the schema resolver — but only the SUPPLIED ones
    // (spec-registry: MAN-22). Every declared input is present in the bag
    // whether anything fed it or not (CFG-14), so key existence cannot
    // distinguish a wired/configured value from a manufactured default. A
    // forwarded default lands in the sub-workflow's Priority-1 slot and
    // outranks the inner node's own config (#3592438); the inner chain
    // re-derives its defaults itself, so a default forwards never. NULL is
    // deliberately not the test — an explicit NULL delivered on the wire or
    // authored in config is supplied and still crosses (CFG-7). A bag
    // without provenance (hand-built) falls back to key existence.
    $named = [];
    foreach ($workflow->getInputPorts() as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $name = NodePort::fromArray($entry)->name;
      if ($name === '') {
        continue;
      }
      $source = $params instanceof ParameterProvenanceInterface
        ? $params->sourceOf($name)
        : NULL;
      $supplied = $source === NULL
        ? $params->has($name)
        : $source !== ParameterProvenanceInterface::SOURCE_DEFAULT;
      if ($supplied && $params->has($name)) {
        $named[$name] = $params->get($name);
      }
    }
    $initialData = $this->schemaResolver->resolveInputs($workflow, $named);

    // Plumb parent context so the service's chain tracking + recursion
    // guard sees the outer workflow.
    $rawParentContext = $params->getArray('__session_metadata', [])['workflow_executor_parent_context'] ?? NULL;
    $parentContext = [];
    if (is_array($rawParentContext)) {
      foreach ($rawParentContext as $key => $value) {
        $parentContext[(string) $key] = $value;
      }
    }

    // Stamp the parent's session id so WorkflowExecutionService can reuse
    // it for the sub-pipeline when the node shares the session (the sub's
    // messages and HITL interrupts then land in the parent's conversation).
    // Sourced from the parent pipeline's typed session_id column added in
    // Phase A. We piggyback the hierarchy, lineage and turn reads onto the
    // same load — no extra storage access.
    if (
      empty($parentContext['session_id'])
      || empty($parentContext['hierarchy'])
      || empty($parentContext['parent_pipeline_id'])
      || empty($parentContext['root_pipeline_id'])
      || empty($parentContext['message_id'])
    ) {
      $parentPipelineId = $this->executionContext?->getPipelineId();
      if ($parentPipelineId !== NULL && $parentPipelineId !== '') {
        // The spawning pipeline id is known without a load.
        if (empty($parentContext['parent_pipeline_id'])) {
          $parentContext['parent_pipeline_id'] = (string) $parentPipelineId;
        }
        $parentPipeline = $this->entityTypeManager
          ->getStorage('flowdrop_pipeline')
          ->load($parentPipelineId);
        if ($parentPipeline instanceof FlowDropPipelineInterface) {
          if (empty($parentContext['session_id'])) {
            $parentSessionId = $parentPipeline->getSessionId();
            if (is_string($parentSessionId) && $parentSessionId !== '') {
              $parentContext['session_id'] = $parentSessionId;
            }
          }
          $parentSession = SessionContext::bag($parentPipeline->getExecutionContext());
          if (empty($parentContext['hierarchy'])) {
            $parentHierarchy = is_array($parentSession) ? ($parentSession['hierarchy'] ?? NULL) : NULL;
            if (is_array($parentHierarchy) && $parentHierarchy !== []) {
              $parentContext['hierarchy'] = $parentHierarchy;
            }
          }
          // The person's message the parent run answers — the turn a child
          // sharing the session belongs to. Its replies point at it.
          if (empty($parentContext['message_id'])) {
            $parentMessageId = is_array($parentSession) ? ($parentSession['message_id'] ?? NULL) : NULL;
            if ((is_int($parentMessageId) || is_string($parentMessageId)) && (string) $parentMessageId !== '') {
              $parentContext['message_id'] = (string) $parentMessageId;
            }
          }
          if (empty($parentContext['root_pipeline_id'])) {
            // The sub-workflow's root is the parent's root. The parent always
            // has a stored root (self-root on insert), but fall back to the
            // parent's own id defensively so a sub-pipeline never inherits a
            // NULL root.
            $parentRoot = $parentPipeline->getRootPipelineId();
            $parentContext['root_pipeline_id'] = ($parentRoot !== NULL && $parentRoot !== '')
              ? $parentRoot
              : (string) $parentPipelineId;
          }
        }
      }
    }

    // Whether the child runs in the parent's session (D9). Decided here, where
    // the node's config and the site default are known; the execution service
    // only acts on it.
    $parentContext['share_session'] = $this->sharesSession($params, $workflow);

    // When the sub-workflow claims the reserved name its author owns the
    // value, which is arbitrary data rather than a mode — read no mode at all
    // instead of reinterpreting it, and run synchronously as this node always
    // has. Nothing is injected in that case, so there is also nothing the
    // author could have configured.
    if (self::subWorkflowClaimsExecutionMode($workflow)) {
      $mode = WorkflowExecutionMode::Job;
    }
    else {
      $modeValue = $params->getString(ReservedName::EXECUTION_MODE, WorkflowExecutionMode::Job->value);
      // The declared enum means ParameterResolver already rejected an unknown
      // value before reaching here (ParameterValidationException extends
      // \RuntimeException, so it takes the error edge). This guard covers the
      // paths that bypass the resolver — direct invocation and tools — and
      // does not fall back: the mode decides whether the parent waits for the
      // sub-workflow, so guessing it runs the author's graph in a mode they
      // did not ask for and still reports success.
      $mode = WorkflowExecutionMode::tryFrom($modeValue);
      if ($mode === NULL) {
        throw new \RuntimeException(sprintf('Unknown execution mode "%s".', $modeValue));
      }
      // A mode this node cannot support is refused for the same reason an
      // unknown one is. The enum type is shared with WorkflowExecutor, so a
      // recognised value is not automatically a supported one, and the paths
      // that bypass the resolver — direct invocation, tools — can supply
      // `job_fire_forget`. Running it synchronously would report success for a
      // mode the author did not ask for.
      if (!in_array($mode, self::SUPPORTED_MODES, TRUE)) {
        throw new \RuntimeException(sprintf(
          'Execution mode "%s" is not supported by a Workflow node.',
          $mode->value,
        ));
      }
    }

    // Tools wired into this node are forwarded to the child as a typed
    // argument of ITS execution, bound to the tool port it exposes.
    $tools = $this->forwardedToolBinding($workflow);

    if ($mode === WorkflowExecutionMode::JobAsync) {
      // No fallback to the synchronous path. Async decides that the parent does
      // NOT wait for the child, so running the child inline and returning its
      // outputs is a different execution than the one that was requested — and
      // it reports success, so nobody finds out. The absence of the interrupt
      // module is a deployment problem to fix, not a mode to substitute; the
      // paused-sync path below already refuses on the same grounds.
      if ($this->interruptManager === NULL) {
        throw new \RuntimeException(sprintf(
          'Sub-workflow %s was asked to run asynchronously, but the '
          . 'flowdrop_interrupt module is not available to pause the parent '
          . 'while it runs.',
          (string) $workflow->id(),
        ));
      }
      return $this->dispatchAsync($workflow, $initialData, $parentContext, $tools);
    }

    // Synchronous path (default).
    $result = $this->workflowExecutionService->execute(
      $workflow,
      $initialData,
      WorkflowExecutionMode::Job,
      300,
      2000,
      $parentContext,
      $tools,
    );

    if ($result->getStatus() === WorkflowExecutionStatus::Failed) {
      throw new \RuntimeException(sprintf(
        'Sub-workflow %s failed: %s',
        (string) $workflow->id(),
        $result->getErrorMessage(),
      ));
    }

    if ($result->getStatus() === WorkflowExecutionStatus::Paused) {
      // Sub-workflow stopped in a non-terminal state mid-sync (today:
      // a HITL interrupt). Convert into a linked interrupt so the
      // parent pipeline also pauses — the same sentinel + cascade
      // machinery used by dispatchAsync handles the resume path.
      // Without this, the parent would either spin-poll until timeout
      // (and fail) or report success on stale outputs.
      if ($this->interruptManager === NULL || $this->messageBus === NULL) {
        throw new \RuntimeException(sprintf(
          'Sub-workflow %s paused, but the flowdrop_interrupt module is '
          . 'not available to bubble the pause up to the parent.',
          (string) $workflow->id(),
        ));
      }
      // Sub-pipeline id is what the cascade subscriber matches on now —
      // resilient to whether the sub-workflow used its own session or
      // shared the parent's.
      $subPipelineId = $result->getPipelineId();
      if ($subPipelineId === '') {
        throw new \RuntimeException(sprintf(
          'Sub-workflow %s paused but did not report its pipeline id.',
          (string) $workflow->id(),
        ));
      }
      $this->raiseLinkedInterruptForSubPipeline(
        $workflow,
        $subPipelineId,
        $result->getSessionId(),
        'Sub-workflow paused, awaiting completion',
      );
      // raiseLinkedInterruptForSubPipeline() always throws.
    }

    if (!$result->isSuccess()) {
      throw new \RuntimeException(sprintf(
        'Sub-workflow %s did not complete successfully (status: %s)',
        (string) $workflow->id(),
        $result->getStatus()->value,
      ));
    }

    return $this->schemaResolver->extractOutputs($workflow, self::nodeKeyedOutputs($result->getOutputs()));
  }

  /**
   * Dispatches the sub-workflow asynchronously and throws an interrupt.
   *
   * Idempotency: if a queue retry re-enters this method before the
   * orchestrator persisted the previous attempt's interrupt-id on the job,
   * we'd otherwise spawn a duplicate sub-pipeline + sentinel pair. Before
   * doing anything destructive, look for an existing pending
   * WorkflowExecution interrupt belonging to this parent node and reuse it.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The sub-workflow to dispatch.
   * @param array<string, mixed> $initialData
   *   Initial input data for the sub-workflow.
   * @param array<string, mixed> $parentContext
   *   Resolved parent context to forward.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $tools
   *   The tools forwarded to the child, or NULL.
   *
   * @return array<string, mixed>
   *   The outputs collected from the sub-workflow result.
   */
  private function dispatchAsync(
    WorkflowDefinitionInterface $workflow,
    array $initialData,
    array $parentContext,
    ?ToolPlanBinding $tools = NULL,
  ): array {
    $parentPipelineId = $this->executionContext?->getPipelineId();
    $parentNodeId = $this->executionContext?->getMetadata()['node_id'] ?? '';
    if (
      $this->interruptManager !== NULL
      && $parentPipelineId !== NULL
      && $parentPipelineId !== ''
      && $parentNodeId !== ''
    ) {
      foreach ($this->interruptManager->getPendingInterruptsForPipeline($parentPipelineId) as $existing) {
        if (
          $existing->getType() === InterruptType::WorkflowExecution
          && $existing->getNodeId() === $parentNodeId
        ) {
          // Found a pending dispatch from a prior attempt — propagate it
          // and skip the redundant sub-execute. The sentinel created with
          // it (linked via linked_interrupt_id) still cascades normally
          // when the sub-pipeline finishes.
          throw new InterruptRequiredException(
            $existing,
            $this->buildExecutionContext(),
            'Sub-workflow dispatch already pending — reusing existing interrupt.',
          );
        }
      }
    }

    $result = $this->workflowExecutionService->execute(
      $workflow,
      $initialData,
      WorkflowExecutionMode::JobAsync,
      300,
      2000,
      $parentContext,
      $tools,
    );

    if (!$result->isSuccess()) {
      throw new \RuntimeException(sprintf(
        'Sub-workflow %s async dispatch failed: %s',
        (string) $workflow->id(),
        $result->getErrorMessage(),
      ));
    }

    $sessionId = $result->getSessionId();
    if ($sessionId === '') {
      throw new \RuntimeException('Sub-workflow dispatch returned empty session ID.');
    }

    if ($this->messageBus === NULL) {
      throw new \RuntimeException(
        'WorkflowNode async dispatch requires flowdrop_interrupt.message_bus '
        . '— the interrupt module must be enabled.',
      );
    }

    // Async dispatch returns a session id but no pipeline id (the queue
    // worker creates the pipeline later). For the sentinel target, fall
    // back to the session's id — the completion event correlation works
    // via the playground session for async-dispatched runs.
    // @todo when async dispatch pre-creates the pipeline, switch this
    // to the sub-pipeline id like the sync path.
    $subPipelineId = $result->getPipelineId() !== '' ? $result->getPipelineId() : $sessionId;
    $this->raiseLinkedInterruptForSubPipeline(
      $workflow,
      $subPipelineId,
      $sessionId,
      'Sub-workflow dispatched, awaiting completion',
    );
  }

  /**
   * Creates the sentinel + linked interrupt pair and pauses the parent.
   *
   * The sub-pipeline's completion resolves a sentinel interrupt. The
   * parent's WorkflowExecution interrupt links to that sentinel via
   * `linked_interrupt_id` so the generic cascade subscriber resolves it
   * without a per-type lookup.
   *
   * Used by both async dispatch and sync→HITL bubble-up so the resume
   * mechanics are identical regardless of how the parent paused.
   *
   * The sentinel matches on the sub-pipeline id (carried in
   * `PipelineCompletedEvent::executionId`) — so the same primitive works
   * whether the sub-pipeline runs in its own session or shares the
   * parent's. `subSessionId` is retained in context for back-compat with
   * older interrupt entries; cascade lookup itself no longer reads it.
   *
   * @throws \Drupal\flowdrop_interrupt\Exception\InterruptRequiredException
   *   Always — this function never returns normally.
   */
  private function raiseLinkedInterruptForSubPipeline(
    WorkflowDefinitionInterface $workflow,
    string $subPipelineId,
    string $subSessionId,
    string $reason,
  ): never {
    assert($this->messageBus !== NULL);

    $context = $this->buildExecutionContext();
    $context['sub_pipeline_id'] = $subPipelineId;
    $context['sub_session_id'] = $subSessionId;
    $context['target_workflow_id'] = (string) $workflow->id();

    $parentWorkflowId = $this->executionContext?->getWorkflowId() ?? '';
    $rawNodeId = $this->executionContext?->getMetadata()['node_id'] ?? NULL;
    $parentNodeIdForStamp = is_string($rawNodeId) ? $rawNodeId : 'workflow';

    $sentinel = $this->messageBus->dispatch(
      new PipelineCompletionSentinelMessage(
        message: sprintf('Awaiting sub-workflow %s completion', (string) $workflow->id()),
        subPipelineId: $subPipelineId,
        context: [
          'sub_pipeline_id' => $subPipelineId,
          'sub_session_id' => $subSessionId,
        ],
      ),
      new ExecutionStamp(
        workflowId: $parentWorkflowId,
        nodeId: $parentNodeIdForStamp,
      ),
    );

    $interrupt = $this->messageBus->dispatch(
      new LinkedInterruptMessage(
        type: InterruptType::WorkflowExecution,
        message: sprintf('Sub-workflow %s running asynchronously', (string) $workflow->id()),
        linkedInterruptId: (string) ($sentinel->uuid() ?? ''),
        context: $context,
      ),
      new ExecutionStamp(
        workflowId: $parentWorkflowId,
        nodeId: $parentNodeIdForStamp,
        pipelineId: $this->executionContext?->getPipelineId(),
      ),
    );

    throw new InterruptRequiredException(
      $interrupt,
      $context,
      $reason,
    );
  }

  /**
   * Builds the execution context payload for interrupts.
   *
   * @return array<string, mixed>
   *   The execution context.
   */
  private function buildExecutionContext(): array {
    $context = [];
    if ($this->executionContext !== NULL) {
      $context['workflow_id'] = $this->executionContext->getWorkflowId();
      $context['pipeline_id'] = $this->executionContext->getPipelineId();
      $context['metadata'] = $this->executionContext->getMetadata();
    }
    return $context;
  }

  /**
   * {@inheritdoc}
   */
  public function acceptsForwardedTools(): bool {
    return self::toolExposures($this->loadWorkflow()) !== [];
  }

  /**
   * The child's exposure names that are tool-typed, in declaration order.
   *
   * Read from the child's parameter-schema snapshot — the same fragment the
   * schema builder resolved each exposure to — so a port is a tool port here
   * iff the workflow schema says `x-data-type: tool`.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null $workflow
   *   The child workflow, or NULL when it cannot be loaded.
   *
   * @return list<string>
   *   The tool-typed exposure names.
   */
  private static function toolExposures(?WorkflowDefinitionInterface $workflow): array {
    if ($workflow === NULL) {
      return [];
    }
    $schema = $workflow->getParameterSchema();
    $properties = is_array($schema) ? ($schema['properties'] ?? NULL) : NULL;
    if (!is_array($properties)) {
      return [];
    }
    $names = [];
    foreach ($properties as $name => $property) {
      if (is_array($property) && ($property['x-data-type'] ?? NULL) === 'tool') {
        $names[] = (string) $name;
      }
    }
    return $names;
  }

  /**
   * Turns the tools wired into this node into the child's tool binding.
   *
   * The references are read off the PARENT run's tool plan — the entry the
   * plan builder decided for this node at launch — never re-derived from the
   * canvas or un-hydrated from live bindings. A `node` ref (a node of the
   * parent graph) becomes an `external_node` ref pointing into the parent
   * workflow; a ref that already arrived external (this node is itself inside
   * a child) is forwarded unchanged, so nesting never re-labels a tool as a
   * node of the wrong workflow.
   *
   * A tool whose inputs are wired from other parent nodes has those values
   * snapshotted NOW, from the parent's job trail, and pinned onto the ref:
   * the child has no upstream to resolve them from. The scheduler ordered the
   * feeding nodes before this one (the forwarding consumer's implicit
   * dependency), so the snapshot is never taken early.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $child
   *   The child workflow.
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null
   *   The binding, or NULL when the child exposes no tool port, nothing was
   *   wired into this node, or the parent run carries no plan (a run created
   *   before plans existed).
   */
  private function forwardedToolBinding(WorkflowDefinitionInterface $child): ?ToolPlanBinding {
    $exposures = self::toolExposures($child);
    if ($exposures === []) {
      return NULL;
    }
    $parentPipelineId = $this->executionContext?->getPipelineId() ?? '';
    $parentNodeId = $this->executionContext?->getNodeId() ?? '';
    $parentWorkflowId = $this->executionContext?->getWorkflowId() ?? '';
    if ($parentPipelineId === '' || $parentNodeId === '' || $parentWorkflowId === '') {
      return NULL;
    }
    $parentPipeline = $this->entityTypeManager
      ->getStorage('flowdrop_pipeline')
      ->load($parentPipelineId);
    if (!$parentPipeline instanceof FlowDropPipelineRuntimeInterface) {
      return NULL;
    }
    $stored = $parentPipeline->getToolPlan();
    if ($stored === NULL) {
      return NULL;
    }
    try {
      $refs = ToolPlan::fromArray($stored)->getRefs($parentNodeId);
    }
    catch (\InvalidArgumentException $e) {
      // Written by this module for this very run, so unreadable means a bug or
      // a downgrade — forwarding a guessed set would hide it.
      throw new \RuntimeException(sprintf('Parent run %s carries an unreadable tool plan: %s', $parentPipelineId, $e->getMessage()), 0, $e);
    }
    if ($refs === []) {
      return NULL;
    }

    $latest = NULL;
    $forwarded = [];
    foreach ($refs as $ref) {
      if ($ref->isExternal()) {
        $forwarded[] = $ref;
        continue;
      }
      $pinned = [];
      if ($ref->connected !== []) {
        $latest ??= ConnectedInputResolver::latestOutputsByNode(
          $parentPipeline->getJobsByStatus(JobStatus::Completed->value),
        );
        $pinned = ConnectedInputResolver::pin($ref->connected, $latest);
      }
      $forwarded[] = ToolRef::externalNode($parentWorkflowId, $ref->nodeId, $pinned, $ref->connected);
    }

    return new ToolPlanBinding($exposures[0], $forwarded, [
      'bound_by' => ToolPlan::BOUND_BY_PARENT,
      'workflow_id' => $parentWorkflowId,
      'node_id' => $parentNodeId,
      'execution_id' => $parentPipelineId,
    ]);
  }

  /**
   * Whether the sub-workflow declares an input port of the reserved name.
   *
   * WorkflowNode's parameter schema is the TARGET workflow's own input-port
   * schema, so the namespace belongs to that workflow's author. Reserved names
   * are a documented convention rather than an enforced one
   * (docs/development/reserved-names.md), so an author CAN declare a port
   * called `executionMode`, and injecting over it would silently replace a
   * port they wired. When they have, their declaration wins and the engine
   * setting is simply unavailable on that node.
   *
   * Read from the raw stored schema rather than the structurally-filtered
   * properties, so a malformed declaration still counts as claimed — skipping
   * injection is the conservative direction.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null $workflow
   *   The target workflow, or NULL when it cannot be loaded.
   *
   * @return bool
   *   TRUE if the sub-workflow claims the name.
   */
  private static function subWorkflowClaimsExecutionMode(?WorkflowDefinitionInterface $workflow): bool {
    return self::subWorkflowClaims($workflow, ReservedName::EXECUTION_MODE);
  }

  /**
   * Whether the sub-workflow declares an input port of the given name.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null $workflow
   *   The target workflow, or NULL when it cannot be loaded.
   * @param string $name
   *   The reserved name.
   *
   * @return bool
   *   TRUE if the sub-workflow claims the name.
   *
   * @see self::subWorkflowClaimsExecutionMode()
   */
  private static function subWorkflowClaims(?WorkflowDefinitionInterface $workflow, string $name): bool {
    if ($workflow === NULL) {
      return FALSE;
    }

    $schema = $workflow->getParameterSchema();
    $properties = is_array($schema) ? ($schema['properties'] ?? NULL) : NULL;

    return is_array($properties) && array_key_exists($name, $properties);
  }

  /**
   * The site default for session sharing.
   *
   * @return bool
   *   `flowdrop_workflow_executor.settings:sub_workflow_share_session`, TRUE
   *   when the setting is absent or no config factory is wired.
   */
  private function siteSharesSessions(): bool {
    $value = $this->configFactory?->get('flowdrop_workflow_executor.settings')->get('sub_workflow_share_session');
    return is_bool($value) ? $value : TRUE;
  }

  /**
   * Whether this invocation runs its child in the parent's session.
   *
   * A value the bag only defaulted (or none at all) follows the site default;
   * a wired or configured one wins. A sub-workflow that claims the reserved
   * name owns the value, so the site default decides.
   *
   * @param \Drupal\flowdrop\DTO\ParameterBagInterface $params
   *   The node's parameters.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The target workflow.
   *
   * @return bool
   *   TRUE to share the parent's session.
   */
  private function sharesSession(ParameterBagInterface $params, WorkflowDefinitionInterface $workflow): bool {
    if (self::subWorkflowClaims($workflow, ReservedName::SHARE_SESSION)) {
      return $this->siteSharesSessions();
    }
    $source = $params instanceof ParameterProvenanceInterface
      ? $params->sourceOf(ReservedName::SHARE_SESSION)
      : NULL;
    $value = $params->has(ReservedName::SHARE_SESSION) ? $params->get(ReservedName::SHARE_SESSION) : NULL;
    if ($source === ParameterProvenanceInterface::SOURCE_DEFAULT || $value === NULL) {
      return $this->siteSharesSessions();
    }
    // Supplied but not a boolean: refused rather than guessed, for the same
    // reason an unknown execution mode is — it decides where the child's
    // messages go.
    if (!is_bool($value)) {
      throw new \RuntimeException(sprintf('%s must be a boolean, %s given.', ReservedName::SHARE_SESSION, get_debug_type($value)));
    }
    return $value;
  }

  /**
   * Resolves the target workflow entity from the derivative definition.
   *
   * `workflow_id` is set by WorkflowNodeDeriver on every derivative — we
   * rely on it exclusively rather than parsing the plugin ID, which is
   * fragile under provider namespacing.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null
   *   The workflow, or NULL when the derivative has no resolvable target.
   */
  private function loadWorkflow(): ?WorkflowDefinitionInterface {
    $definition = $this->getPluginDefinition();
    $workflowId = is_array($definition) ? ($definition['workflow_id'] ?? '') : '';
    if (!is_string($workflowId) || $workflowId === '') {
      return NULL;
    }
    $entity = $this->entityTypeManager
      ->getStorage('flowdrop_workflow')
      ->load($workflowId);
    return $entity instanceof WorkflowDefinitionInterface ? $entity : NULL;
  }

  /**
   * {@inheritdoc}
   *
   * Cascade: when the parent pipeline is being cancelled, this hook
   * propagates the Cancel signal to the in-flight sub-workflow.
   * Prefers `sub_pipeline_id` from the interrupt context (stamped by
   * `raiseLinkedInterruptForSubPipeline()`) so the signal targets the
   * specific sub-pipeline; falls back to `sub_session_id` for older
   * interrupt entries that pre-date the sub-pipeline-id plumbing.
   *
   * Best-effort by contract — failures are absorbed by the runtime's
   * dispatcher rather than blocking the parent's teardown.
   */
  public function cancel(
    ResolvedInterruptInterface $interrupt,
    ParameterBagInterface $params,
  ): void {
    // The interrupt entity carries the sub-pipeline / sub-session ids in
    // its context. We need a concrete entity (not just the
    // ResolvedInterruptInterface) to access getContext(); the orchestration
    // interface intentionally doesn't expose it.
    if (!$interrupt instanceof FlowDropInterruptInterface) {
      return;
    }
    $context = $interrupt->getContext();
    $subPipelineId = $context['sub_pipeline_id'] ?? NULL;
    if (is_string($subPipelineId) && $subPipelineId !== '') {
      $this->workflowExecutionService->cancelPipeline(
        $subPipelineId,
        $interrupt->getReason() ?? 'Parent workflow cancelled',
        $interrupt->getInitiatorUid(),
      );
      return;
    }
    // Legacy fallback: pre-Phase-B interrupts only stamped session id.
    $subSessionId = $context['sub_session_id'] ?? NULL;
    if (is_string($subSessionId) && $subSessionId !== '') {
      $this->workflowExecutionService->cancelExecution(
        $subSessionId,
        $interrupt->getReason() ?? 'Parent workflow cancelled',
        $interrupt->getInitiatorUid(),
      );
    }
  }

}
