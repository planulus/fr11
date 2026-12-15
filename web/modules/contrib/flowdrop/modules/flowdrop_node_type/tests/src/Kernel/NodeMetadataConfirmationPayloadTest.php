<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;

/**
 * Pins the `confirmation` and `can` blocks on the node type metadata payload.
 *
 * The node type payload the editor fetches must carry enough for a WebMCP
 * tool to know, ahead of time, whether adding/running a node will pause for
 * operator approval (F5 in the webmcp-agent-authoring plan): a `confirmation`
 * summary mirroring NodeRuntimeService::requiresConfirmation() minus the
 * instance-level author choice and dynamic escalation (which are per-node,
 * not per-type), plus a `can` block naming what the current listing entitles
 * the user to do with this type (today just `add`, since the catalog route
 * is already permission-gated).
 *
 * Covers spec-registry: none yet — see webmcp-agent-authoring plan §3/§5.
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(NodeMetadataResolver::class)]
class NodeMetadataConfirmationPayloadTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_node_type_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * The metadata resolver service under test.
   */
  private function resolver(): NodeMetadataResolver {
    $resolver = $this->container->get('flowdrop_node_type.metadata_resolver');
    assert($resolver instanceof NodeMetadataResolver);
    return $resolver;
  }

  /**
   * Creates a node type and builds its metadata.
   *
   * @param string $id
   *   The node type ID.
   * @param string $executorPlugin
   *   The executor plugin ID.
   * @param \Drupal\flowdrop_node_type\ConfirmationSettings|null $confirmation
   *   Stored confirmation governance, or NULL to leave it unset.
   *
   * @return \Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata|null
   *   The built metadata, or NULL when the build failed.
   */
  private function buildMetadataFor(string $id, string $executorPlugin, ?ConfirmationSettings $confirmation = NULL): ?NodeMetadata {
    $values = [
      'id' => $id,
      'label' => ucfirst($id),
      'enabled' => TRUE,
      'executor_plugin' => $executorPlugin,
    ];
    if ($confirmation !== NULL) {
      $values['confirmation'] = $confirmation->toArray();
    }
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create($values)->save();

    return $this->resolver()->buildForNodeTypeId($id);
  }

  /**
   * A side-effecting plugin with no stored policy derives to "ask".
   */
  public function testSideEffectingPluginWithNoPolicyDerivesAsk(): void {
    $metadata = $this->buildMetadataFor('flips', 'flowdrop_node_type_test:side_effect_probe');
    $this->assertNotNull($metadata);
    $this->assertSame(ConfirmationSettings::POLICY_ASK, $metadata->confirmation['policy'] ?? NULL);
    $this->assertSame('plugin', $metadata->confirmation['source'] ?? NULL);
  }

  /**
   * A plugin without the side-effects marker derives to "skip".
   */
  public function testNonSideEffectingPluginDerivesSkip(): void {
    $metadata = $this->buildMetadataFor('quiet', 'flowdrop_node_type_test:exposure_probe');
    $this->assertNotNull($metadata);
    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $metadata->confirmation['policy'] ?? NULL);
    $this->assertSame('plugin', $metadata->confirmation['source'] ?? NULL);
  }

  /**
   * A stored `skip` policy on a side-effecting plugin wins over the derive.
   */
  public function testStoredSkipPolicyOverridesSideEffectingPlugin(): void {
    $metadata = $this->buildMetadataFor(
      'overridden',
      'flowdrop_node_type_test:side_effect_probe',
      new ConfirmationSettings(ConfirmationSettings::POLICY_SKIP, [], []),
    );
    $this->assertNotNull($metadata);
    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $metadata->confirmation['policy'] ?? NULL);
    $this->assertSame('policy', $metadata->confirmation['source'] ?? NULL);
  }

  /**
   * Every node type built by the resolver gets `can.add === TRUE`.
   */
  public function testCanAddIsAlwaysTrue(): void {
    $metadata = $this->buildMetadataFor('addable', 'flowdrop_node_type_test:exposure_probe');
    $this->assertNotNull($metadata);
    $this->assertSame(['add' => TRUE], $metadata->can);
  }

  /**
   * ToArray()/fromArray() round-trips both keys, and omits them when NULL.
   */
  public function testToArrayFromArrayRoundTrip(): void {
    $metadata = $this->buildMetadataFor('roundtrip', 'flowdrop_node_type_test:side_effect_probe');
    $this->assertNotNull($metadata);

    $array = $metadata->toArray();
    $this->assertArrayHasKey('confirmation', $array);
    $this->assertArrayHasKey('can', $array);
    $this->assertSame(['add' => TRUE], $array['can']);

    $rehydrated = NodeMetadata::fromArray($array);
    $this->assertSame($metadata->confirmation, $rehydrated->confirmation);
    $this->assertSame($metadata->can, $rehydrated->can);

    // NULL confirmation/can are omitted from toArray(), not emitted as NULL.
    $bare = NodeMetadata::fromArray([
      'node_type_id' => 'bare',
      'name' => 'Bare',
    ]);
    $this->assertNull($bare->confirmation);
    $this->assertNull($bare->can);
    $bareArray = $bare->toArray();
    $this->assertArrayNotHasKey('confirmation', $bareArray);
    $this->assertArrayNotHasKey('can', $bareArray);
  }

}
