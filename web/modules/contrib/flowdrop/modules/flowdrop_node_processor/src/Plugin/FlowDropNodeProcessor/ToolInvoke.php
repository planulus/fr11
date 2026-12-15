<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\Tool\ToolResultInterface;
use Drupal\flowdrop\DTO\Tool\ToolResultWithArtifactsInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareTrait;
use Drupal\flowdrop\Service\Tool\ExecutionLedgerInterface;
use Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executes a batch of tool calls, via the native tool runtime.
 *
 * The loop-body half of a graph-authored agent: it reads the `tool_calls` a
 * reasoning step chose — the shape a tool-aware Reason node emits:
 * `[{name, args, tool_call_id}]` — and, for each, invokes the matching wired
 * tool through FlowDrop's `ScopedToolInvoker`
 * (`$tools->get($name)->invoke($args)`). Each call runs the chosen tool node as
 * a node execution on the shared session — auditable, with the allow-list
 * enforced by the wired `tool_availability` edges (no PHP allow-list, no
 * off-graph `$plugin->execute()`).
 *
 * EXPOSURE = TOPOLOGY: like every {@see ToolsAwareInterface} node, this must be
 * wired (via `tool_availability` edges) to exactly the tool nodes it may run —
 * the same set a paired reasoning node advertises to the model, so
 * "advertised == executable" is visible on the canvas.
 *
 * It emits one `tool`-role message per call ({role, tool_call_id, content}) so
 * the results can be appended to a conversation buffer paired to their calls;
 * the next reasoning iteration re-reads the buffer. An unknown/unwired tool is
 * a recoverable tool-error fed back to the model, not a hard failure.
 *
 * Unlike {@see ToolCaller} (the single-named-tool reference example), this node
 * executes a whole batch of model-chosen calls in one step, which is what an
 * agent loop needs.
 *
 * Two boundary guarantees sit around the actual invocation:
 * - **Argument normalization** ({@see self::normalizeArgs()}): providers
 *   disagree about how a structured (array/object) argument is sent — some
 *   send a native array, some stringify it as JSON, and the same provider
 *   does both across runs. A JSON-string argument is decoded to the shape the
 *   tool's own input schema declares (never the other way around, and never
 *   for a parameter declared `string`), and every string leaf is HTML-entity
 *   decoded — LLMs habitually escape text they think is destined for a page,
 *   so `Ember &amp; Oak` would otherwise double-encode once a capability
 *   persists it as plain text and a template escapes it again at output.
 * - **At-most-once execution** ({@see self::process()}): each `tool_call_id`
 *   runs at most once per run via the injected {@see
 *   ExecutionLedgerInterface}, so a node execution the stategraph schedules
 *   twice for the same batch (a fan-in clone re-running an already-completed
 *   predecessor's calls) cannot re-apply a tool's side effects. Core's
 *   default ledger never persists a claim (no dedup, unchanged behaviour);
 *   installing `flowdrop_memory` supplies a pipeline-scoped one that does.
 *   The id is claimed only once a call actually RETURNS — never before
 *   invoking — because a gated tool call can instead throw an
 *   `InterruptExceptionInterface` to pause the whole node for HITL approval
 *   (RT-GATE), and the post-approval resume re-asks this SAME `process()`
 *   batch (`ToolInvoke` is not `Resumable`); claiming up front would make the
 *   resumed, now-approved call look already-executed and silently drop it.
 *   A suppressed repeat is not re-invoked but its stored tool-role message
 *   IS re-emitted: a batch that paused mid-way (an earlier call executed,
 *   then a gated one interrupted) never delivered its outputs downstream, so
 *   on resume the executed call's pairing exists only in the ledger — and a
 *   repeat of a COMPLETED execution re-emits harmlessly, because
 *   `conversation_buffer` dedupes appends by `tool_call_id`.
 *
 * Because a suppressed repeat still emits a message, no other port answers
 * "did this pass do any work": an all-repeat batch returns a full
 * `tool_messages` list and `ok` TRUE (correctly — it reports the recorded
 * first-execution outcome), having invoked nothing. That question is exactly
 * "should the agent loop re-enter?", and the fan-in the ledger defends against
 * is what produces an all-repeat pass, so a loop gated on "messages non-empty"
 * re-enters forever. `executed_any` answers it directly — a boolean a Boolean
 * Gateway can read, no set arithmetic over `skipped` (its complement, and not
 * something the declarative graph can compute) — with `executed` naming the
 * ids behind it. TRUE means at least one call in the batch was handled for the
 * first time this run, including one whose tool turned out to be unwired: that
 * error is a new result the model has yet to see.
 *
 * `executed` and `skipped` partition the batch only over the calls that reach
 * the ledger guard, and two shapes never do. An id-less call is unguardable
 * and always runs, so it makes `executed_any` TRUE while appearing in neither
 * list. A malformed call — not an array, or with a blank/non-scalar `name` —
 * is dropped before the guard and appears in neither list either, but unlike
 * the id-less call it contributes nothing to `executed_any`, and if it carried
 * a `tool_call_id` that id goes unanswered. A batch of nothing but malformed
 * calls therefore reports FALSE and ends the turn on a dangling declared id.
 * That drop predates this port and is not made worse by it (a loop gated on
 * "messages non-empty" ended the same turn the same way), but `executed_any`
 * is loop control now, so the exception is stated rather than left for a
 * reader to infer from "complement".
 *
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ToolCaller
 * @see \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareInterface
 * @see \Drupal\flowdrop\Service\Tool\ExecutionLedgerInterface
 *
 * @internal
 */
#[FlowDropNodeProcessor(
  id: "tool_invoke",
  label: new TranslatableMarkup("Invoke tools"),
  description: "Run a batch of tool calls (each an auditable node execution via the tool invoker), at most once per tool_call_id",
  version: "1.1.0",
)]
class ToolInvoke extends AbstractFlowDropNodeProcessor implements ToolsAwareInterface, ExecutionContextAwareInterface {

  /**
   * Output ports every node carries that say nothing about the tool's answer.
   *
   * Excluded when deciding whether a result-less tool has one text answer
   * (see {@see self::resultToString()}): a converter whose data is
   * `{markdown, success, trigger, error}` has ONE answer, the markdown.
   */
  private const FRAMEWORK_OUTPUT_KEYS = ['success', 'trigger', 'tool', 'error', 'status'];

  /**
   * JSON flags for tool content the model reads: no `\/`, no `\uXXXX`.
   */
  private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
  use ToolsAwareTrait;

  /**
   * The execution context, injected by the runtime before process() runs.
   */
  protected ?ExecutionContextDTO $executionContext = NULL;

  /**
   * Constructs a ToolInvoke plugin instance.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface|null $toolArtifactCollector
   *   The request-scoped tool-artifact collector, or NULL when the
   *   flowdrop_runtime module (which provides it) is unavailable — artifacts
   *   still surface on the `tool_artifacts` output port either way; only the
   *   session write-back persistence channel is skipped.
   * @param \Drupal\flowdrop\Service\Tool\ExecutionLedgerInterface|null $executionLedger
   *   The at-most-once execution ledger. Always available in practice — core
   *   registers an always-allowing default (`flowdrop.execution_ledger`) —
   *   but nullable for the same DependencySerializationTrait reason as
   *   $toolArtifactCollector; a NULL value is treated exactly like the null
   *   default (never skip, never persist).
   * @param \Drupal\Core\Logger\LoggerChannelInterface|null $logger
   *   The logger channel a suppressed duplicate is logged to.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    // Not readonly: AbstractFlowDropNodeProcessor's parent uses
    // DependencySerializationTrait, whose __wakeup() cannot re-initialize a
    // readonly property declared on a child class before PHP 8.4.
    protected ?ToolArtifactCollectorInterface $toolArtifactCollector = NULL,
    protected ?ExecutionLedgerInterface $executionLedger = NULL,
    protected ?LoggerChannelInterface $logger = NULL,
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
   *   The plugin ID for the plugin instance.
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
      $container->has('flowdrop_runtime.tool_artifact_collector')
        ? $container->get('flowdrop_runtime.tool_artifact_collector')
        : NULL,
      $container->get('flowdrop.execution_ledger'),
      $container->get('logger.factory')->get('flowdrop_node_processor'),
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
   */
  public function process(ParameterBagInterface $params): array {
    $toolCalls = $params->getArray('tool_calls', []);
    $tools = $this->getTools();
    $ledger = $this->executionLedger;
    // The run identity the ledger is scoped to. Mirrors the pipeline id
    // already used below for the tool-artifact collector — SG-15: the
    // execution id IS the pipeline id in this architecture.
    $scopeId = $this->executionContext?->getExecutionId() ?? '';

    $messages = [];
    $results = [];
    $artifacts = [];
    $skipped = [];
    $executed = [];
    // The positive half of the ledger's answer — see the `executed_any`
    // contract in the class docblock. Tracked separately from $executed
    // because an id-less call cannot be named in a list but is still work
    // this pass performed.
    $executedAny = FALSE;
    $ok = TRUE;
    foreach ($toolCalls as $call) {
      if (!is_array($call)) {
        continue;
      }
      $rawName = $call['name'] ?? '';
      $name = is_scalar($rawName) || $rawName instanceof \Stringable ? trim((string) $rawName) : '';
      if ($name === '') {
        continue;
      }
      $args = is_array($call['args'] ?? NULL)
        ? array_filter($call['args'], 'is_string', ARRAY_FILTER_USE_KEY)
        : [];
      $rawCallId = $call['tool_call_id'] ?? '';
      $toolCallId = is_scalar($rawCallId) || $rawCallId instanceof \Stringable ? (string) $rawCallId : '';

      // Only an id-bearing call can be guarded — the id IS the identity. An
      // unkeyed call (a provider that omits one) runs, as it always did: the
      // alternative, keying on name+args, would refuse a legitimate second
      // call with identical arguments.
      $record = $toolCallId !== '' ? $ledger?->getExecuted($scopeId, $toolCallId) : NULL;
      if ($record !== NULL) {
        // Already executed in this run: re-emit the STORED result instead of
        // re-invoking. If the first execution completed, its message is
        // already in the buffer and this re-emission dedupes away
        // (conversation_buffer dedupes appends by tool_call_id); if the
        // first execution paused mid-batch (a later gated call interrupted,
        // discarding the outputs), this re-emission is the only pairing the
        // declared call will ever get. Either way the side effect ran once.
        $skipped[] = $toolCallId;
        $ok = $ok && $record['success'];
        $messages[] = [
          'role' => 'tool',
          'tool_call_id' => $toolCallId,
          'content' => $record['content'],
        ];
        $results[] = [
          'name' => $name,
          'tool_call_id' => $toolCallId,
          'content' => $record['content'],
        ];
        $this->logger?->notice('Skipped a repeat invocation of @tool (@id) — already executed in this run; re-emitted its stored result.', [
          '@tool' => $name,
          '@id' => $toolCallId,
        ]);
        continue;
      }

      // Past the ledger guard: this call is being handled for the first time
      // in this run, so the pass IS doing work. Recorded before the call
      // rather than after it because an unwired tool name (below) never
      // reaches an invoke yet still produces a new result the model has not
      // seen and must re-plan against — a loop gated on `executed_any` has to
      // re-enter to deliver it. A gated call that instead throws to pause the
      // node discards these outputs wholesale, so an early record cannot
      // leak.
      $executedAny = TRUE;
      if ($toolCallId !== '') {
        $executed[] = $toolCallId;
      }

      // An unknown/unwired tool name is recoverable: tell the model so it can
      // re-plan (the wiring is the allow-list — never trust a forged name).
      $binding = $tools->get($name);
      if ($binding === NULL) {
        $content = sprintf('Error: "%s" is not an available tool.', $name);
        $callOk = FALSE;
      }
      else {
        // NOT wrapped in try/catch: a gated tool node can raise an
        // InterruptExceptionInterface here (ScopedToolInvoker::invokeTool()
        // rethrows it — RT-GATE-6) to pause the whole run for HITL approval.
        // That must propagate un-claimed — see the ledger claim below.
        $result = $binding->invoke($this->normalizeArgs($args, $binding->getInputSchema()));
        $content = $this->resultToString($result);
        $callOk = $result->isSuccess();

        // Typed artifacts ride alongside the prose `$content` fed back to
        // the model — never folded into it (resultToString() only ever
        // reads the result's `data`, artifacts are a separate accessor).
        // Surfaced on the `tool_artifacts` output port AND handed to the
        // collector, which the session write-back path drains once the
        // turn's run completes (a no-op unless that path registered this
        // pipeline id as expected).
        if ($result instanceof ToolResultWithArtifactsInterface) {
          foreach ($result->getArtifacts() as $artifact) {
            // Built key by key, never `$artifact + [...]`: a union would
            // let a `tool_call_id` the tool itself put in the artifact win
            // over the real one, and would carry any other key the tool
            // invented straight through to persisted metadata.
            $entry = [
              'type' => $artifact['type'],
              'payload' => $artifact['payload'],
              'tool_call_id' => $toolCallId,
            ];
            $artifacts[] = $entry;
            $this->toolArtifactCollector?->collect($scopeId, $entry, $name);
          }
        }
      }

      $ok = $ok && $callOk;

      // Claim the id only once the call has actually RETURNED (a result, be
      // it success or a recoverable error) — deliberately NOT before
      // invoking, unlike the reference fork. A gated tool pauses the whole
      // node by throwing before this line is ever reached, so an unclaimed
      // id is exactly what lets the post-approval resume — a fresh call to
      // this same process() with the identical batch (ToolInvoke is not
      // Resumable, so INT-4 falls through to a safe re-ask) — actually run
      // the tool instead of finding it already "executed" and silently
      // dropping the approved call. Claiming up front would have made every
      // gated tool behind this node permanently unapprovable. The claim
      // carries the result so a repeat can re-emit it — see the skip above.
      if ($toolCallId !== '') {
        $ledger?->markExecuted($scopeId, $toolCallId, $content, $callOk);
      }

      $messages[] = [
        'role' => 'tool',
        'tool_call_id' => $toolCallId,
        'content' => $content,
      ];
      $results[] = [
        'name' => $name,
        'tool_call_id' => $toolCallId,
        'content' => $content,
      ];
    }

    return [
      'tool_messages' => $messages,
      'tool_results' => $results,
      'tool_artifacts' => $artifacts,
      'ok' => $ok,
      'skipped' => $skipped,
      'executed' => $executed,
      'executed_any' => $executedAny,
    ];
  }

  /**
   * Render a tool result as the string content the model reads back.
   *
   * A node's result whose data carries a `result` key surfaces that. Without
   * one, a result whose only substantive value is a single string — every
   * other value a framework port ({@see self::FRAMEWORK_OUTPUT_KEYS}), a
   * bool, a null, or empty — surfaces that string as-is: a converter or
   * fetcher that answers with one document speaks to the model in plain
   * text, not as a JSON string literal. Models copy what they read, and a
   * model handed `{"markdown":"# Title\n\n..."}` has been observed to reply
   * with the escaped literal, `\n` and `\/` included, as its final answer.
   * Any other data is JSON-encoded, without escaping slashes or non-ASCII
   * (`\/` and `\u2588` are noise to a model, and were likewise copied back).
   * A failed result becomes an "Error: …" string the model can recover from.
   */
  private function resultToString(ToolResultInterface $result): string {
    if (!$result->isSuccess()) {
      return 'Error: ' . ($result->getError() ?? 'the tool failed.');
    }
    $data = $result->getData();
    if (array_key_exists('result', $data)) {
      $resultValue = $data['result'];
      if (is_scalar($resultValue) || $resultValue instanceof \Stringable) {
        return (string) $resultValue;
      }
      // A non-stringable result falls back to the JSON encoding used for
      // result-less data below.
      return (string) json_encode($resultValue, self::JSON_FLAGS);
    }
    $single = self::singleTextAnswer($data);
    if ($single !== NULL) {
      return $single;
    }
    return (string) json_encode($data, self::JSON_FLAGS);
  }

  /**
   * The one string a result-less tool answered with, if that is all it said.
   *
   * @param array<string, mixed> $data
   *   The tool result data.
   *
   * @return string|null
   *   The single non-empty string value, when every other value is a
   *   framework port, a bool, a null, or empty; NULL otherwise.
   */
  private static function singleTextAnswer(array $data): ?string {
    $text = NULL;
    foreach ($data as $key => $value) {
      if (in_array((string) $key, self::FRAMEWORK_OUTPUT_KEYS, TRUE)) {
        continue;
      }
      if ($value === NULL || is_bool($value) || $value === '' || $value === []) {
        continue;
      }
      if (!is_string($value) || $text !== NULL) {
        return NULL;
      }
      $text = $value;
    }
    return $text;
  }

  /**
   * Reconciles a model's tool arguments with the tool's declared input schema.
   *
   * Providers disagree about STRUCTURED arguments: given a parameter declared
   * `array`/`object`, some send a native array and some send the same JSON as
   * a STRING — the same provider does both across runs. The runtime type
   * check downstream is strict, so the mismatched shape would be rejected
   * before the tool — which accepts either form quite happily — ever sees it.
   *
   * Deliberately narrow, mirroring the schema-guarded repair this is ported
   * from: it acts only when (a) the schema declares `array` or `object` for
   * that named parameter, (b) the value arrived as a string, and (c) that
   * string parses to the declared shape. A parameter declared `string` is
   * untouched even if its value looks like JSON — a heading that happens to
   * read `[1,2]` stays text — and a JSON OBJECT literal is never accepted
   * where the schema declares `array` (or vice versa).
   *
   * Every string leaf — whether it was just JSON-decoded or arrived as a
   * plain string — is also HTML-entity decoded (see
   * {@see self::decodeEntities()}), so an already-array argument is
   * normalized the same way a stringified one is: lossless for entity-free
   * text, a no-op for args that need no repair.
   *
   * @param array<string, mixed> $args
   *   The arguments as the model produced them.
   * @param array<string, mixed> $schema
   *   The tool's JSON-schema input definition ({@see ToolBindingInterface}).
   *
   * @return array<string, mixed>
   *   The arguments, with structured parameters decoded where needed and
   *   every string leaf entity-decoded.
   */
  private function normalizeArgs(array $args, array $schema): array {
    $properties = is_array($schema['properties'] ?? NULL) ? $schema['properties'] : [];
    $normalized = [];
    foreach ($args as $name => $value) {
      $expected = '';
      $property = is_string($name) ? ($properties[$name] ?? NULL) : NULL;
      if (is_array($property) && is_string($property['type'] ?? NULL)) {
        $expected = $property['type'];
      }
      $normalized[$name] = $this->normalizeArg($value, $expected);
    }
    return $normalized;
  }

  /**
   * Normalizes one tool argument: JSON-string coercion, then entity decode.
   *
   * @param mixed $value
   *   The raw argument value.
   * @param string $expectedType
   *   The schema `type` declared for this parameter ('' when unknown/absent).
   *
   * @return mixed
   *   The normalized value.
   */
  private function normalizeArg(mixed $value, string $expectedType): mixed {
    if (is_array($value)) {
      return $this->decodeEntitiesDeep($value);
    }
    if (!is_string($value)) {
      // Non-string, non-array (bool/int/float/NULL) args pass through
      // untouched — there is nothing to decode.
      return $value;
    }
    if ($expectedType === 'array' || $expectedType === 'object') {
      $decoded = $this->decodeJsonToDeclaredShape($value, $expectedType);
      if ($decoded !== NULL) {
        $this->logger?->notice('Decoded a JSON-string @type argument the model sent for a structured parameter.', [
          '@type' => $expectedType,
        ]);
        return $this->decodeEntitiesDeep($decoded);
      }
    }
    return $this->decodeEntities($value);
  }

  /**
   * Decodes a string to the array/object shape a schema declared, or NULL.
   *
   * Not JSON at all, or JSON of the wrong shape (an object where an array
   * was declared, or vice versa), returns NULL — the caller then leaves the
   * value as the plain string it was, so validation reports the real
   * problem rather than a silently substituted shape the model never sent.
   *
   * @param string $value
   *   The candidate JSON string.
   * @param string $expectedType
   *   Either 'array' or 'object'.
   *
   * @return array<mixed>|null
   *   The decoded structure when it matches the declared shape, else NULL.
   */
  private function decodeJsonToDeclaredShape(string $value, string $expectedType): ?array {
    $trimmed = ltrim($value);
    if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
      return NULL;
    }
    $decoded = json_decode($value, TRUE);
    if (!is_array($decoded)) {
      return NULL;
    }
    // A JSON array decodes to a list, an object to a map. Only accept the one
    // the schema actually asked for, so `"{…}"` can't slip into an array slot.
    $isList = array_is_list($decoded);
    if (($expectedType === 'array') !== $isList) {
      return NULL;
    }
    return $decoded;
  }

  /**
   * Recursively decodes HTML entities in the leaf string values of a value.
   *
   * Array keys are left as-is (field names, not content). Ported from
   * `CapabilityTool::decodeEntitiesDeep()` in the reference fork this feature
   * is based on.
   *
   * @param mixed $value
   *   The value to decode (typically an array decoded from JSON, or one the
   *   model sent natively).
   *
   * @return mixed
   *   The value with every string leaf entity-decoded.
   */
  private function decodeEntitiesDeep(mixed $value): mixed {
    if (is_array($value)) {
      $decoded = [];
      foreach ($value as $key => $item) {
        $decoded[$key] = $this->decodeEntitiesDeep($item);
      }
      return $decoded;
    }
    return is_string($value) ? $this->decodeEntities($value) : $value;
  }

  /**
   * Decodes HTML entities in a single string (named + numeric, HTML5 set).
   *
   * LLMs habitually HTML-escape text they think is destined for a web page,
   * so `Ember & Oak` arrives as `Ember &amp; Oak` (and `O'Brien` as
   * `O&#39;Brien`). Tools typically store these as PLAIN TEXT and escape at
   * OUTPUT, so persisting the raw argument would double-encode it. Decoding
   * loops until the string stops changing (bounded at 5 passes) so a
   * DOUBLY-escaped value (`&amp;amp;`, produced when an upstream step
   * escaped already-escaped text) resolves fully rather than one level short
   * — a single pass is what the reference fork this is ported from does, but
   * it leaves a double-encoding partially decoded.
   *
   * Idempotent and cheap for the common case: entity-free text has no `&` and
   * is returned unchanged without ever calling `html_entity_decode()`.
   *
   * @param string $value
   *   The string to decode.
   *
   * @return string
   *   The fully decoded string (UTF-8).
   */
  private function decodeEntities(string $value): string {
    if (!str_contains($value, '&')) {
      return $value;
    }
    $decoded = $value;
    $previous = NULL;
    $pass = 0;
    while ($decoded !== $previous && $pass < 5) {
      $previous = $decoded;
      $decoded = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
      $pass++;
    }
    return $decoded;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'tool_calls' => [
          'type' => 'array',
          'title' => 'Tool calls',
          'description' => 'The tool calls to run: [{name, args, tool_call_id}]. Each is invoked against the wired tools, at most once per run.',
          'default' => [],
        ],
        // The tool input port (ReservedName::PORT_TOOL): the tools this node
        // may execute, wired tool.output → invoke.input-tool. Wire the same
        // tool set the paired reasoning node advertised — "advertised ==
        // executable", enforced by the topology. Marked connectable in config.
        ReservedName::PORT_TOOL => [
          'x-data-type' => 'tool',
          'title' => 'Tools',
          'description' => 'Tools this node may execute. Wire the same tool set as the paired reasoning node.',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'tool_messages' => [
          'type' => 'array',
          'description' => 'One tool-role message per call ({role, tool_call_id, content}) — append to a conversation buffer to persist. A call whose tool_call_id already executed this run is not re-invoked; its stored result is re-emitted (the buffer dedupes appends by id). Not exposed by default.',
          // Hidden in shipped config like tool_artifacts below; the suggestion
          // has to say so too or a regenerated node type seeds it exposed.
          'x-exposed-by-default' => FALSE,
        ],
        'tool_results' => [
          'type' => 'array',
          'description' => 'Per-call results ({name, tool_call_id, content}); a suppressed repeat carries its stored first-execution content.',
        ],
        'tool_artifacts' => [
          'type' => 'array',
          'description' => 'Typed artifacts ({type, payload, tool_call_id}) any call produced, separate from the prose tool_messages/tool_results content. Not exposed by default.',
          // A wireable-but-usually-not-wired port: exposure is config-only
          // (this is a form-time suggestion, see ReservedName docs), but the
          // channel that matters for persistence is the request-scoped
          // collector fed above, not this port.
          'x-exposed-by-default' => FALSE,
        ],
        'ok' => [
          'type' => 'boolean',
          'description' => 'TRUE if every tool call succeeded — a suppressed repeat counts via its recorded first-execution outcome.',
        ],
        'skipped' => [
          'type' => 'array',
          'description' => 'tool_call_ids suppressed as repeats of a call this run already executed (re-emitted from the ledger, not re-invoked) — the at-most-once guarantee.',
        ],
        'executed_any' => [
          'type' => 'boolean',
          'description' => 'TRUE when this pass handled at least one call for the first time this run. The loop-control port: FALSE means every call was a suppressed repeat, so the pass did no work and the agent loop should end the turn rather than re-enter — which neither tool_messages (a repeat still emits one) nor ok (it reports the recorded first-execution outcome) can tell you.',
        ],
        'executed' => [
          'type' => 'array',
          'description' => 'The tool_call_ids handled for the first time this pass — the complement of skipped over every call that reaches the ledger guard. An id-less call runs but cannot be named here (it still sets executed_any); a malformed call is dropped before the guard and appears in neither list. Not exposed by default.',
          'x-exposed-by-default' => FALSE,
        ],
      ],
    ];
  }

}
