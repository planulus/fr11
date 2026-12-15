<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_type\Entity\PortShape;
use Drupal\flowdrop_node_type\Service\PortConfiguration;
use Drupal\flowdrop_node_type\Service\PortConfigurationInterface;
use Drupal\flowdrop_node_type\Service\PortShapePluginManager;
use Drupal\flowdrop_node_type\Service\PortShapeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Pins what a declared port shape does to the served lane vocabulary.
 *
 * A shape is the open half of that vocabulary, and the thing it has to get
 * right is composition: a site declaring `order` must end up with a lane the
 * editor styles, lists and gates, whose ports may still be wired into the
 * `json` consumers that predate it — without any of that being restated in a
 * second place. The failure this class exists to catch is the one that made
 * the promise empty before the registry existed: a lane in the payload that no
 * port could ever declare.
 *
 * Covers spec-registry: SCH-41 (the served payload is the vocabulary).
 * Covers spec-registry: SCH-42 (a shape is a named JSON Schema; its id is the
 * lane id).
 * Covers spec-registry: SCH-43 (nominal compatibility, derived widening).
 * Covers spec-registry: SCH-44 (reserved lane ids).
 * Covers spec-registry: SCH-46 (the schema is served on the lane entry).
 *
 * @group flowdrop_node_type
 */
#[CoversClass(PortShapeRegistry::class)]
class PortShapeRegistryTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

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
   * A registry that has not yet loaded anything.
   *
   * Both services memoize per request — right in production, wrong for a test
   * that saves a shape and then asks what is served — so each assertion builds
   * its own rather than reusing the container's.
   */
  private function registry(): PortShapeRegistry {
    $entityTypeManager = $this->container->get('entity_type.manager');
    $this->assertInstanceOf(EntityTypeManagerInterface::class, $entityTypeManager);
    $plugins = $this->container->get('plugin.manager.flowdrop_port_shape');
    $this->assertInstanceOf(PortShapePluginManager::class, $plugins);
    // The plugin discovery cache is per-container and the derivative source is
    // entities this test creates, so it is cleared rather than trusted.
    $plugins->clearCachedDefinitions();

    return new PortShapeRegistry($entityTypeManager, $plugins);
  }

  /**
   * A port-configuration service over a freshly loaded registry.
   */
  private function portConfiguration(): PortConfigurationInterface {
    $configFactory = $this->container->get('config.factory');
    $this->assertInstanceOf(ConfigFactoryInterface::class, $configFactory);
    return new PortConfiguration($configFactory, $this->registry());
  }

  /**
   * The payload's compatibility rules as readable `from→to` pairs.
   *
   * @param array<string, mixed> $payload
   *   The built port configuration.
   *
   * @return list<string>
   *   One string per rule.
   */
  private function rulePairs(array $payload): array {
    $pairs = [];
    foreach ($this->assertArrayPathList($payload, 'compatibilityRules') as $rule) {
      $from = $rule['from'] ?? NULL;
      $to = $rule['to'] ?? NULL;
      $this->assertIsString($from);
      $this->assertIsString($to);
      $pairs[] = $from . '→' . $to;
    }
    return $pairs;
  }

  /**
   * The module ships the two shapes its own prose used to carry.
   *
   * `error`'s payload lived in a description string and `messages`' in three
   * separate docblocks. Both are declarations now, and this is the assertion
   * that keeps them from quietly becoming prose again.
   */
  public function testTheShippedShapesAreDeclaredInCode(): void {
    $shapes = $this->registry()->all();

    $this->assertArrayHasKey('error', $shapes);
    $this->assertArrayHasKey('messages', $shapes);

    $error = $this->registry()->schemaFor('error');
    $this->assertIsArray($error);
    $this->assertSame('object', $error['type'] ?? NULL);
    $this->assertSame(
      ['message', 'code', 'node_id', 'retryable'],
      array_keys($this->assertArrayPathArray($error, 'properties')),
      'The four fields the orchestrator produces must be the four the shape '
      . 'declares; a shape that has drifted from its producer is worse than no '
      . 'shape at all.',
    );

    $messages = $this->registry()->schemaFor('messages');
    $this->assertIsArray($messages);
    $this->assertSame('array', $messages['type'] ?? NULL);
    $row = $this->assertArrayPathArray($messages, 'items');
    $this->assertSame(['role'], $row['required'] ?? NULL,
      'A roleless entry is not a message — the normalizer drops one, so the '
      . 'shape says the same thing.');
  }

  /**
   * A new shape becomes a lane a port can actually declare.
   *
   * The whole point. Before the registry a site could add `order` to the
   * served payload through the config overlay, colour it and write rules for
   * it, and then discover that no port could declare it: the resolver checked
   * the declaration against the shipped enum and dropped anything else.
   */
  public function testNewShapeJoinsTheServedVocabulary(): void {
    PortShape::create([
      'id' => 'order',
      'label' => 'Customer Order',
      'description' => 'A placed order with its line items.',
      'color' => 'var(--fd-node-amber)',
      'category' => 'complex',
      'enabled' => TRUE,
      'schema' => [
        'type' => 'object',
        'required' => ['id', 'total'],
        'properties' => [
          'id' => ['type' => 'string'],
          'total' => ['type' => 'number'],
        ],
      ],
      'compatibility' => [],
    ])->save();

    $config = $this->portConfiguration();
    $payload = $config->build();
    $byId = array_column($this->assertArrayPathList($payload, 'dataTypes'), NULL, 'id');

    $this->assertTrue($config->hasLane('order'),
      'A declared shape must be a served lane, or the resolver drops every '
      . 'port that declares it.');
    $this->assertSame('Customer Order', $byId['order']['name'] ?? NULL);
    $this->assertSame('var(--fd-node-amber)', $byId['order']['color'] ?? NULL);
    $this->assertTrue($byId['order']['enabled'] ?? NULL);

    $pairs = $this->rulePairs($payload);

    // Derived, one way (SCH-43): a shaped value is acceptable where an
    // unshaped object or an unconstrained value is expected.
    $this->assertContains('order→json', $pairs);
    $this->assertContains('order→mixed', $pairs);
    $this->assertNotContains('json→order', $pairs,
      'A bare object carries no guarantee of the shape; accepting it into a '
      . 'shaped port is the silent mistyping shapes exist to catch.');

    // And the sink/control rules the payload generates over every lane reach
    // the new one too, because shapes compose BEFORE the rules are built.
    $this->assertContains('mixed→order', $pairs,
      'The sink is worn by outputs as well as inputs, so it needs the '
      . 'outgoing direction into every lane including a new one.');
    $this->assertContains('order→trigger', $pairs,
      'Every data lane may be wired into a control input.');
  }

  /**
   * A shape may refine a shipped lane without restating its presentation.
   *
   * `messages` is the shipped case: the payload still declares the lane's
   * name, colour and category, and the shape adds the schema. A shape that
   * DOES declare presentation wins on the keys it declares and inherits the
   * rest, which is what lets a site rename a lane without inheriting the
   * responsibility for colouring it.
   */
  public function testShapeRefinesShippedLaneRatherThanReplacingIt(): void {
    $payload = $this->portConfiguration()->build();
    $byId = array_column($this->assertArrayPathList($payload, 'dataTypes'), NULL, 'id');

    $this->assertSame('Messages', $byId['messages']['name'] ?? NULL);
    $this->assertSame('var(--fd-node-orange)', $byId['messages']['color'] ?? NULL,
      'The shipped entry still owns the lane presentation; the shape declared '
      . 'no colour and must not have blanked one.');
    $this->assertSame('complex', $byId['messages']['category'] ?? NULL);

    $shape = $this->registry()->get('messages');
    $this->assertNotNull($shape);
    $this->assertSame('', $shape->color,
      'The shipped shape declares no colour, so the payload entry keeps '
      . 'owning the lane presentation.');

    $this->assertCount(
      1,
      array_keys($this->rulePairs($payload), 'messages→array', TRUE),
      'The shape restates the two hand-written rules, and the union must not '
      . 'serve the same pair twice.',
    );
  }

  /**
   * A shape naming a reserved lane is ignored, not honoured.
   *
   * The form refuses to save one; config import and `drush cset` do not go
   * through the form. Every generated compatibility rule in the payload is
   * built from the sink and the control lanes, so a shape redefining one would
   * change which edges are legal across every canvas — silently, and in the
   * direction that unwires rather than the direction that adds.
   */
  public function testReservedLaneIdIsIgnored(): void {
    PortShape::create([
      'id' => 'mixed',
      'label' => 'Hijacked Sink',
      'description' => 'Should never be honoured.',
      'color' => 'rebeccapurple',
      'category' => 'complex',
      'enabled' => TRUE,
      'schema' => ['type' => 'object'],
      'compatibility' => [],
    ])->save();

    $this->assertFalse($this->registry()->has('mixed'));

    $payload = $this->portConfiguration()->build();
    $byId = array_column($this->assertArrayPathList($payload, 'dataTypes'), NULL, 'id');
    $this->assertSame('Mixed', $byId['mixed']['name'] ?? NULL,
      'The sink keeps its own entry.');
    $this->assertSame('var(--fd-node-slate)', $byId['mixed']['color'] ?? NULL);
  }

  /**
   * The declared schema travels on the served lane entry.
   *
   * This is the whole of what the editor needs to offer `error.message` in
   * template autocomplete: the field list has to arrive somewhere the client
   * reads, and until now it arrived nowhere — the registry held it and the
   * payload dropped it.
   *
   * It travels on the LANE and not on each port that declares the lane, which
   * is the part worth pinning. One copy rather than one per node type wearing
   * the lane; invalidation that is already correct, because this payload
   * carries the shape registry's cache tag and the node payload carries only
   * `config:flowdrop_node_type_list`; and a port's own `schema` left free for
   * the narrower thing it is the only slot for — a schema observed for one
   * node in one workflow, which could never live in a payload cached per node
   * TYPE.
   */
  public function testTheLaneEntryCarriesTheDeclaredSchema(): void {
    PortShape::create([
      'id' => 'order',
      'label' => 'Customer Order',
      'enabled' => TRUE,
      'schema' => [
        'type' => 'object',
        'properties' => [
          'id' => ['type' => 'string'],
          'total' => ['type' => 'number'],
        ],
      ],
    ])->save();

    $byId = array_column(
      $this->assertArrayPathList($this->portConfiguration()->build(), 'dataTypes'),
      NULL,
      'id',
    );

    $order = $this->assertArrayPathArray($byId['order'] ?? [], 'schema');
    $this->assertSame(['id', 'total'],
      array_keys($this->assertArrayPathArray($order, 'properties')),
      'A site shape that declares fields must serve them, or the editor can '
      . 'offer the port but never anything inside it.');

    // The shipped plugin shape reaches the payload by the same path — the
    // served entry cannot tell a plugin shape from a config one.
    $error = $this->assertArrayPathArray($byId['error'] ?? [], 'schema');
    $this->assertSame(['message', 'code', 'node_id', 'retryable'],
      array_keys($this->assertArrayPathArray($error, 'properties')),
      'The reserved error port is the one shape on every node there is, and '
      . 'its four fields are the first thing autocomplete can offer.');
  }

  /**
   * A shape that declares no schema is a lane and nothing more.
   *
   * Worth pinning because it is the honest degenerate case: naming a lane is
   * useful on its own (colour, gating, a badge an author can read), and a
   * shape should not have to invent a schema to get it.
   */
  public function testShapeMayDeclareNoSchema(): void {
    PortShape::create([
      'id' => 'ticket',
      'label' => 'Ticket',
      'enabled' => TRUE,
    ])->save();

    $this->assertSame([], $this->registry()->schemaFor('ticket'));
    $this->assertTrue($this->portConfiguration()->hasLane('ticket'));

    $byId = array_column(
      $this->assertArrayPathList($this->portConfiguration()->build(), 'dataTypes'),
      NULL,
      'id',
    );
    $this->assertArrayNotHasKey('schema', $byId['ticket'] ?? [],
      'An empty schema is served as an absent key, not as an empty array: the '
      . 'client distinguishes "this lane promises nothing" from "this lane '
      . 'promises an object with no properties".');
  }

  /**
   * An extra widening is served, and it carries its reason in config.
   *
   * Compatibility that widens states its reason at the declaration — the
   * payload cannot carry it (the editor's rule format is a from/to pair), so
   * the config entity is where it has to live, and a rule with no reason is
   * refused by the form rather than served anonymously.
   */
  public function testDeclaredWideningIsServedWithItsReasonKeptInConfig(): void {
    PortShape::create([
      'id' => 'invoice_draft',
      'label' => 'Draft Invoice',
      'enabled' => TRUE,
    ])->save();
    PortShape::create([
      'id' => 'order',
      'label' => 'Customer Order',
      'enabled' => TRUE,
      'compatibility' => [
        [
          'to' => 'invoice_draft',
          'reason' => 'An order is accepted where a draft invoice is expected; the consumer re-reads the overlapping fields.',
        ],
      ],
    ])->save();

    $pairs = $this->rulePairs($this->portConfiguration()->build());
    $this->assertContains('order→invoice_draft', $pairs);
    $this->assertNotContains('invoice_draft→order', $pairs,
      'A widening is one-way unless the other shape declares its own.');

    $shape = $this->registry()->get('order');
    $this->assertNotNull($shape);
    $this->assertNotSame('', $shape->compatibility[0]['reason']);
  }

  /**
   * Editing a shape invalidates everything built from the payload.
   *
   * Node metadata carries a port's lane, and that lane can now come from a
   * shape, so a cached node catalogue has to fall over when a shape changes.
   */
  public function testTheShapeListTagIsPartOfThePayloadCacheability(): void {
    $this->assertContains(
      'config:flowdrop_port_shape_list',
      $this->portConfiguration()->cacheTags(),
    );
  }

  /**
   * A shape declared in CODE joins the vocabulary with no config installed.
   *
   * This is the half a config entity cannot cover: the module that declares the
   * ports wearing a lane declares the lane in the same codebase, so the two
   * cannot arrive separately and no update hook stands between a site and a
   * working port.
   *
   * Covers spec-registry: SCH-42 (a shape may be declared in code).
   */
  public function testPluginDeclaredShapeJoinsTheVocabulary(): void {
    $config = $this->portConfiguration();
    $byId = array_column($this->assertArrayPathList($config->build(), 'dataTypes'), NULL, 'id');

    $this->assertTrue($config->hasLane('order_probe'));
    $this->assertSame('Order (probe)', $byId['order_probe']['name'] ?? NULL);
    $this->assertSame('var(--fd-node-amber)', $byId['order_probe']['color'] ?? NULL);

    $pairs = $this->rulePairs($config->build());
    $this->assertContains('order_probe→json', $pairs);
    $this->assertContains('order_probe→mixed', $pairs);
    $this->assertContains('order_probe→invoice_draft_probe', $pairs,
      "A code-declared widening is served like any other, and its reason "
      . 'stays at the declaration.');
    $this->assertNotContains('invoice_draft_probe→order_probe', $pairs);
  }

  /**
   * A DERIVER mints one shape per entity, with a computed schema.
   *
   * The case that justifies the plugin type existing beside the config entity:
   * the shape list follows a source nobody visits a form to change — one shape
   * per order type, per entity type, per remote contract. Nothing here could
   * have been typed in, because the entities decide how many there are.
   *
   * The derived lane id is `base:derivative`, which is how plugin derivatives
   * are named. It reads oddly for a vocabulary word and is the right answer for
   * a machine-minted one: it cannot collide, and the editor badges the label.
   *
   * Covers spec-registry: SCH-42 (a code-declared shape may compute what it
   * declares).
   */
  public function testDeriverMintsOneShapePerEntity(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'probe_type',
        'label' => 'Probe Type',
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_processor:nop',
      ])->save();

    $shape = $this->registry()->get('node_type_backed:probe_type');
    $this->assertNotNull($shape,
      'A shape derived from an entity must appear without anything being '
      . 'declared per entity by hand.');
    $this->assertSame('Probe Type payload', $shape->label);
    $this->assertSame('Probe Type', $shape->schema['title'] ?? NULL,
      'The schema is computed from the backing entity, which is the whole '
      . 'reason schema() is a method and not attribute data.');
    $this->assertTrue($this->portConfiguration()->hasLane('node_type_backed:probe_type'));
  }

  /**
   * A site's config shape wins over a code-declared shape of the same id.
   *
   * The precedence rule, and the reason config is composed in the registry
   * rather than routed through a deriver of its own: plugin discovery has no
   * merge step, so two declarations of one id would resolve by discovery order
   * and "who wins" would depend on module weight. Here it is a statement.
   *
   * Covers spec-registry: SCH-44 (a shape may refine another declaration of
   * the same lane; the site's wins).
   */
  public function testConfigShapeOverridesPluginShapeOfTheSameId(): void {
    PortShape::create([
      'id' => 'order_probe',
      'label' => 'Purchase Order',
      'description' => 'The site knows better what an order is.',
      'color' => 'rebeccapurple',
      'category' => 'complex',
      'enabled' => TRUE,
      'schema' => ['type' => 'object', 'properties' => ['po_number' => ['type' => 'string']]],
      'compatibility' => [],
    ])->save();

    $shape = $this->registry()->get('order_probe');
    $this->assertNotNull($shape);
    $this->assertSame('Purchase Order', $shape->label);
    $this->assertSame(['po_number'], array_keys($this->assertArrayPathArray($shape->schema, 'properties')));
    $this->assertSame([], $shape->compatibility,
      "The site's declaration replaces the code one whole rather than merging "
      . 'key-wise: a partial shape is a deliberate redefinition, the same '
      . 'choice the stored port-config overlay makes for a lane entry.');

    $byId = array_column($this->assertArrayPathList($this->portConfiguration()->build(), 'dataTypes'), NULL, 'id');
    $this->assertSame('rebeccapurple', $byId['order_probe']['color'] ?? NULL);
  }

}
