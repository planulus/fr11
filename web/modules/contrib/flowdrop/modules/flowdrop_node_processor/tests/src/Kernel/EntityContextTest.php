<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\EntityContext;

/**
 * Pins the `entity_context` plugin id contract and a real entity load.
 *
 * `entity_context` ships with no flowdrop_node_type config of its own, so
 * unlike its W1a siblings (`entity_save`, `entity_query`,
 * `dataframe_operations`) a Kernel test here must build the node type
 * fixture at runtime (see setUp()) rather than relying on installed config —
 * the same pattern used by flowdrop_node_type's NodeMetadataBuildTest and
 * ErrorPortInjectionTest for reference-processor plugins.
 *
 * This plugin's liveness was flagged "confirm live first" in the coverage
 * plan because no shipped config references it; the confirmation is done
 * and it IS live: flowdrop_node_session (a separate git repo, own release
 * cadence) string-matches
 * `$node["data"]["metadata"]["executor_plugin"]` against the literal
 * `'flowdrop_node_processor:entity_context'` at runtime in
 * NodeSessionService::findEntityContextNodes() (NodeSessionService.php:343).
 * That match is against the NAMESPACED id the plugin manager assigns
 * (`{provider}:{original_id}`, FlowDropNodeProcessorPluginManager.php), so
 * testPluginIdResolvesToNamespacedEntityContext() below pins exactly the
 * string that consumer depends on, through the real manager rather than as
 * an assumption about namespacing rules.
 *
 * Reading the plugin closely while building this fixture surfaced a real
 * gap, pinned as current behavior rather than fixed (out of scope for a
 * coverage wave — see testKnownLimitation...() below and the deliverable
 * report for the full write-up): with an execution context active — which
 * is ALWAYS true for this plugin, since NodeRuntimeService injects one
 * unconditionally for any ExecutionContextAwareInterface processor — a
 * per-node config override of `entity_type` is silently ignored whenever
 * `entity_id` resolves from anywhere, because
 * getEntityInfoFromExecutionContext() only re-checks node config for
 * entity_id, never for entity_type. Usually this is harmless (a mismatched
 * id just fails to load and the run falls through to the parameters path
 * correctly) — but on an id COLLISION across entity types it silently
 * returns the WRONG entity. See
 * testKnownLimitationIdCollisionSilentlyLoadsTheWrongEntityType() below for
 * a full reproduction. The success/not-found tests use a real `node`
 * entity so `entity_type` never has to disagree between config and the
 * context branch's hardcoded fallback (both are "node").
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[RunTestsInSeparateProcesses]
class EntityContextTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   *
   * Adds `node` to the base closure: this plugin's own schema default for
   * `entity_type` is "node", so exercising it for real (rather than
   * overriding to something else, which the known-limitation test shows
   * does not survive an active execution context) needs the `node` entity
   * type installed.
   */
  protected static $modules = [
    'node',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->container->get('entity_type.manager')
      ->getStorage('node_type')
      ->create(['type' => 'article', 'name' => 'Article'])
      ->save();

    // No flowdrop_node_type config ships for entity_context (see class
    // docblock), so the fixture is built here rather than relying on
    // installConfig(). Shape mirrors entity_save's shipped config
    // (modules/flowdrop_node_processor/config/install/
    // flowdrop_node_type.flowdrop_node_type.entity_save.yml) for the
    // parameters this plugin actually declares in getParameterSchema()/
    // getOutputSchema().
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'entity_context_fixture',
        'label' => 'Entity Context',
        'category' => 'data',
        'enabled' => TRUE,
        'parameters' => [
          'entity_type' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE, 'default' => 'node'],
          'entity_id' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE, 'default' => ''],
          'bundle' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE, 'default' => ''],
          'revision_id' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE, 'default' => ''],
        ],
        'outputs' => [
          'entity' => ['exposed' => TRUE],
          'entity_type' => ['exposed' => TRUE],
          'entity_id' => ['exposed' => TRUE],
          'bundle' => ['exposed' => TRUE],
          'revision_id' => ['exposed' => TRUE],
          'is_default_revision' => ['exposed' => TRUE],
          'loaded_from' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_node_processor:entity_context',
      ])->save();
  }

  /**
   * The plugin manager resolves the namespaced id to EntityContext.
   *
   * `flowdrop_node_processor:entity_context` resolves to a class-string
   * EntityContext instance, and the definition's own (non-namespaced)
   * `original_id` is exactly `entity_context`.
   *
   * This is the cross-repo contract check: flowdrop_node_session compares
   * against the FIRST string (the namespaced form), so pinning it through
   * the real manager — not an inline string assumption — is what protects
   * against a namespacing-rule change silently breaking that consumer.
   *
   * spec-registry: none — no registry rule governs plugin-id namespacing;
   * documented as a load-bearing cross-repo contract in this file's class
   * docblock instead (per the coverage plan's instruction not to add new
   * registry rules in this wave).
   */
  public function testPluginIdResolvesToNamespacedEntityContext(): void {
    $manager = $this->container->get('flowdrop.node_processor_plugin_manager');
    $this->assertInstanceOf(FlowDropNodeProcessorPluginManager::class, $manager);

    $definition = $manager->getDefinition('flowdrop_node_processor:entity_context');
    $this->assertIsArray($definition);
    $this->assertSame('entity_context', $definition['original_id']);
    $this->assertSame(EntityContext::class, $definition['class']);

    $instance = $manager->createInstance('flowdrop_node_processor:entity_context');
    $this->assertInstanceOf(EntityContext::class, $instance);
  }

  /**
   * A workflow node loads and serializes a real `node` entity end to end.
   *
   * Node config -> ExecutionContextDTO (always injected, per the class
   * docblock) -> EntityContext::process() -> EntitySerializer against a
   * real (non-mocked) Drupal entity.
   */
  public function testProcessLoadsRealNodeEntityThroughFullPipeline(): void {
    $node = $this->container->get('entity_type.manager')
      ->getStorage('node')
      ->create(['type' => 'article', 'title' => 'Entity Context Fixture Node']);
    $node->save();
    $nid = (string) $node->id();

    $workflow = $this->createStateGraphWorkflow('entity_context_load', [
      $this->node('ctx', 'entity_context_fixture', ['entity_id' => $nid]),
    ], []);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'ctx'), $this->jobTrail($pipeline));

    $output = $this->jobOutputForNode($pipeline, 'ctx');
    $this->assertSame('node', $output['entity_type']);
    $this->assertSame($nid, $output['entity_id']);
    // Resolved via the always-injected execution context (entity_id falls
    // back from node config), NOT the plain "parameters" path — see the
    // class docblock.
    $this->assertSame('execution_context', $output['loaded_from']);
    $this->assertIsArray($output['entity']);
    $this->assertSame('Entity Context Fixture Node', $output['entity']['label']);
    $this->assertSame('article', $output['bundle']);
  }

  /**
   * A non-existent entity_id fails the run.
   *
   * EntityProcessingException is a \RuntimeException (ERR-1), but with no
   * error edge configured the node's failure fails the whole pipeline
   * rather than being routed (ERR-8). spec-registry: ERR-8 (no
   * error edge -> job FAILED without error_routed, run fails).
   */
  public function testProcessEntityNotFoundFailsRunWithoutErrorEdge(): void {
    $workflow = $this->createStateGraphWorkflow('entity_context_missing', [
      $this->node('ctx', 'entity_context_fixture', ['entity_id' => '999999']),
    ], []);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Failed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Failed->value, $this->jobStatusForNode($pipeline, 'ctx'), $this->jobTrail($pipeline));
  }

  /**
   * KNOWN LIMITATION: an id collision silently loads the wrong entity type.
   *
   * Pinned as CURRENT behavior — not fixed here, since fixing it is a
   * production-code change and this wave is coverage-only (see the
   * deliverable report for the full write-up).
   *
   * With an active execution context (always true for this plugin — see
   * the class docblock) and no `entity_type` in `getInitialData()`,
   * `EntityContext::getEntityInfoFromExecutionContext()` falls back to the
   * LITERAL "node" default (the `$initialData["entity_type"] ?? "node"`
   * line), NOT the node's configured `entity_type` — it only ever
   * re-checks node CONFIG for `entity_id`, never for `entity_type`. Most of
   * the time this is harmless: if no `node` entity shares the target
   * numeric id, `loadEntity('node', ...)` returns NULL, the context branch
   * returns NULL, and process() correctly falls through to
   * loadAndSerializeEntity(), which DOES read the configured entity_type
   * (see the success test above, `loaded_from = execution_context`... wait,
   * NO — see the actual proof below).
   *
   * The unsafe case is an id COLLISION: Drupal entity ids are unique only
   * per entity type, so a `node` and a `user` can legitimately share the
   * same numeric id. When that happens, the context branch's hardcoded
   * "node" silently loads and returns the WRONG entity — a `user`
   * configured by the author is served the colliding `node` instead, with
   * no error, no log, and `loaded_from = execution_context` looking exactly
   * like a normal successful resolution.
   */
  public function testKnownLimitationIdCollisionSilentlyLoadsTheWrongEntityType(): void {
    $entityTypeManager = $this->container->get('entity_type.manager');

    // First node created and first non-anonymous user created both get
    // id "1" — independent auto-increment sequences per entity type.
    $node = $entityTypeManager->getStorage('node')
      ->create(['type' => 'article', 'title' => 'Colliding Node']);
    $node->save();
    $account = $entityTypeManager->getStorage('user')
      ->create(['name' => 'colliding-user']);
    $account->save();
    $this->assertSame('1', (string) $node->id(), 'Fixture assumption: node id 1.');
    $this->assertSame('1', (string) $account->id(), 'Fixture assumption: user id 1.');

    $workflow = $this->createStateGraphWorkflow('entity_context_id_collision', [
      $this->node('ctx', 'entity_context_fixture', [
        'entity_type' => 'user',
        'entity_id' => '1',
      ]),
    ], []);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    $output = $this->jobOutputForNode($pipeline, 'ctx');
    // The author configured `user`; the plugin silently served `node`.
    $this->assertSame('node', $output['entity_type'], 'Demonstrates the limitation: config said user, output says node.');
    $this->assertIsArray($output['entity']);
    $this->assertSame('Colliding Node', $output['entity']['label']);
    $this->assertSame('execution_context', $output['loaded_from']);
  }

}
