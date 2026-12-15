<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;

/**
 * Pins run-path re-enrichment: stored metadata is never authoritative.
 *
 * Before a raw workflow array is parsed into a WorkflowDTO, the compiler
 * re-injects fresh metadata from the live node type (anchored on
 * `data.metadata.node_type_id`), then normalizes via
 * WorkflowDTO::fromArray(). A stale — possibly attacker-controlled —
 * executor plugin or description persisted in stored node metadata therefore
 * never reaches execution: the entity's definition wins at run time.
 *
 * Covers spec-registry: SCH-29 (run path re-enriches from the live node
 * type, stored metadata never authoritative at run).
 * Covers spec-registry: CMP-2 (the compiler's array entry point enriches, then
 * normalizes through WorkflowDTO::fromArray)
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
#[CoversClass(WorkflowCompiler::class)]
class WorkflowCompilerRunEnrichmentTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_orchestration',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
    'flowdrop_pipeline',
    'flowdrop_runtime',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');

    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'live_probe',
        'label' => 'Live probe',
        'description' => 'Fresh description',
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_processor:nop',
      ])->save();
  }

  /**
   * Builds a compiler, with or without the metadata resolver wired.
   *
   * Mirrors the production service wiring
   * (flowdrop_runtime.workflow_compiler) minus the tool-wiring
   * collaborators, which are irrelevant to the enrichment seam.
   *
   * @param bool $withResolver
   *   Whether to wire the real metadata resolver.
   *
   * @return \Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler
   *   The compiler under test.
   */
  private function compiler(bool $withResolver): WorkflowCompiler {
    $pluginManager = $this->container->get('flowdrop.node_processor_plugin_manager');
    assert($pluginManager instanceof FlowDropNodeProcessorPluginManager);
    $resolver = NULL;
    if ($withResolver) {
      $resolver = $this->container->get('flowdrop_node_type.metadata_resolver');
      assert($resolver instanceof NodeMetadataResolver);
    }
    return new WorkflowCompiler(
      $this->container->get('logger.factory'),
      NULL,
      NULL,
      $pluginManager,
      $resolver,
    );
  }

  /**
   * A raw stored workflow whose node metadata carries stale claims.
   *
   * @return array<string, mixed>
   *   The raw workflow array.
   */
  private function staleWorkflow(): array {
    return [
      'id' => 'wf_enrich',
      'nodes' => [
        [
          'id' => 'n1',
          'type' => 'universalNode',
          'position' => ['x' => 0, 'y' => 0],
          'data' => [
            'label' => 'Probe',
            'config' => [],
            'metadata' => [
              'node_type_id' => 'live_probe',
              'executor_plugin' => 'flowdrop_node_processor:stale_bogus',
              'description' => 'Stale description',
            ],
          ],
        ],
      ],
      'edges' => [],
    ];
  }

  /**
   * Compilation resolves the executor from the live node type entity.
   *
   * The stored metadata claims a bogus executor plugin and a stale
   * description; the compiled node mapping carries the entity's executor
   * plugin and description instead, proving the enrichment ran before
   * WorkflowDTO::fromArray() and that stored metadata was not trusted.
   *
   * Covers spec-registry: SCH-29 (live node type wins at run).
   * Covers spec-registry: SCH-28 (executor plugin from the entity, at run).
   */
  public function testCompileResolvesExecutorFromLiveNodeType(): void {
    $compiled = $this->compiler(TRUE)->compile($this->staleWorkflow());

    $mapping = $compiled->getNodeMappings()['n1'];
    $this->assertSame('flowdrop_node_processor:nop', $mapping->getProcessorId());
    $this->assertSame('live_probe', $mapping->getNodeTypeId());
    $this->assertSame('Fresh description', $mapping->getMetadata()['description']);
  }

  /**
   * Enrichment also reaches nodes stored under the `data` wrapper.
   *
   * The enrichWorkflow() pass mirrors WorkflowDTO::fromArray(): when
   * the workflow rides a full API response (`data.nodes`), the same slot the
   * DTO reads is the one enriched.
   *
   * Covers spec-registry: SCH-29 (enrichment matches the DTO's shape
   * handling).
   */
  public function testCompileEnrichesNodesUnderDataWrapper(): void {
    $wrapped = ['id' => 'wf_enrich', 'data' => $this->staleWorkflow()];

    $compiled = $this->compiler(TRUE)->compile($wrapped);

    $mapping = $compiled->getNodeMappings()['n1'];
    $this->assertSame('flowdrop_node_processor:nop', $mapping->getProcessorId());
  }

  /**
   * The enriched array is then normalized through WorkflowDTO::fromArray().
   *
   * The second half of the run-path entry point: after enrichment, the raw
   * array goes through the DTO's lossy read/execution normalizer, so the
   * compiler never sees the stored shape. Its pruning of edges with a missing
   * endpoint is the observable proof — the compiled graph carries one edge, not
   * the two that were stored. This normalization is correct here precisely
   * because this is the run path; the save/validate boundary must see the raw
   * stored shape instead and does not go through here.
   *
   * Covers spec-registry: CMP-2 (WorkflowDTO::fromArray normalizes the run
   * path after enrichment)
   */
  public function testCompileNormalizesTheEnrichedArrayThroughTheDto(): void {
    $workflow = $this->staleWorkflow();
    $nodes = is_array($workflow['nodes'] ?? NULL) ? $workflow['nodes'] : [];
    $nodes[] = [
      'id' => 'n2',
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => 'Second probe',
        'config' => [],
        'metadata' => ['node_type_id' => 'live_probe'],
      ],
    ];
    $workflow['nodes'] = $nodes;
    $workflow['edges'] = [
      [
        'source' => 'n1',
        'sourceHandle' => 'n1-output-result',
        'target' => 'n2',
        'targetHandle' => 'n2-input-value',
      ],
      // Dangling: no node with this id exists.
      [
        'source' => 'n1',
        'sourceHandle' => 'n1-output-result',
        'target' => 'ghost',
        'targetHandle' => 'ghost-input-value',
      ],
    ];

    $compiled = $this->compiler(TRUE)->compile($workflow);

    $this->assertSame(1, $compiled->getMetadata()['edgeCount'],
      'The DTO must have pruned the edge whose endpoint does not exist.');
    $this->assertSame(2, $compiled->getMetadata()['totalNodeCount']);
  }

  /**
   * A pre-built WorkflowDTO is re-enriched like a raw array.
   *
   * CMP-2 holds at EVERY entry point into compilation, so a caller cannot
   * compile stale metadata by handing the compiler a DTO it built earlier.
   * Enrichment used to hang off the ARRAY arm alone, which made it a caller
   * contract: every service building its own DTO had to remember to enrich
   * first, and one that forgot compiled the stored metadata with nothing to
   * say so. A DTO is only ever built by `WorkflowDTO::fromArray()`, so it
   * carries the array it came from and the DTO arm re-derives from that.
   *
   * The stale DTO here names `stale_bogus`; the live node type names the
   * real processor, and it is the live one that must reach the mapping.
   *
   * Covers spec-registry: CMP-2 (re-enrichment is a property of compilation,
   * not of which entry point the caller used).
   */
  public function testCompilingPrebuiltDtoIsEnrichedToo(): void {
    $dto = WorkflowDTO::fromArray($this->staleWorkflow());

    $compiled = $this->compiler(TRUE)->compile($dto);

    $mapping = $compiled->getNodeMappings()['n1'];
    $this->assertNotSame(
      'flowdrop_node_processor:stale_bogus',
      $mapping->getProcessorId(),
      'A DTO handed to compile() must not carry stale metadata into the mapping.',
    );
    $this->assertSame(
      $this->compiler(TRUE)->compile($this->staleWorkflow())->getNodeMappings()['n1']->getProcessorId(),
      $mapping->getProcessorId(),
      'Both entry points must compile to the same processor.',
    );
  }

  /**
   * Without the resolver, a DTO is used exactly as handed over.
   *
   * The re-enrichment seam is the resolver, not the DTO arm: with no
   * resolver wired there is nothing to re-derive from, and the stored
   * metadata drives the run on both entry points alike. This is the half of
   * CMP-2's decided target that is NOT built — the target makes the resolver
   * mandatory, and it is still nullable for dependency-light unit tests.
   */
  public function testResolverlessCompileTrustsTheDtoAsHandedOver(): void {
    $dto = WorkflowDTO::fromArray($this->staleWorkflow());

    $compiled = $this->compiler(FALSE)->compile($dto);

    $this->assertSame(
      'flowdrop_node_processor:stale_bogus',
      $compiled->getNodeMappings()['n1']->getProcessorId(),
    );
  }

  /**
   * Without the resolver, stored metadata drives the run (documented gap).
   *
   * The resolver argument is nullable only for dependency-light unit tests;
   * this contrast pins that the re-enrichment seam — not WorkflowDTO — is
   * what stops stale stored metadata from steering execution.
   *
   * Covers spec-registry: SCH-29 (the resolver is the protecting seam).
   */
  public function testCompileWithoutResolverTrustsStoredMetadata(): void {
    $compiled = $this->compiler(FALSE)->compile($this->staleWorkflow());

    $mapping = $compiled->getNodeMappings()['n1'];
    $this->assertSame('flowdrop_node_processor:stale_bogus', $mapping->getProcessorId());
  }

}
