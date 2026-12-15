<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises the node metadata endpoint through the router, not the class.
 *
 * Every other test of getNodeMetadata() instantiates NodesController and
 * calls the method directly, which skips the one step that broke in
 * production: Drupal resolves controller arguments by *name* from the route
 * placeholders, and the route declared `{plugin_id}` while the controller
 * takes `$node_type_id`. The endpoint 500'd on every request from the
 * initial commit onward without a single test noticing. This test pins the
 * placeholder/argument agreement by making a real routed request.
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(NodesController::class)]
class NodeMetadataRoutedPathTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;
  use UserCreationTrait;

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
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    // Burn uid 1: the superuser bypasses the route's permission requirement.
    $this->createUser();
  }

  /**
   * A routed GET on an existing node type returns its metadata, not a 500.
   */
  public function testRoutedMetadataRequestResolvesTheControllerArgument(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'routed_probe',
        'label' => 'Routed probe',
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_type_test:exposure_probe',
      ])->save();

    $this->setCurrentUser($this->createUser(['view flowdrop_node_type']));

    $response = $this->container->get('http_kernel')
      ->handle(Request::create('/api/flowdrop/nodes/routed_probe/metadata'));

    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $payload = $this->getJsonArray((string) $response->getContent());
    $this->assertSame('routed_probe', $this->assertArrayPath($payload, 'data.node_type_id'));
    $this->assertArrayPathArray($payload, 'data.metadata');
  }

  /**
   * A routed GET on an unknown node type is the documented 404, not a 500.
   */
  public function testRoutedMetadataRequestReportsMissingNodeTypeAsNotFound(): void {
    $this->setCurrentUser($this->createUser(['view flowdrop_node_type']));

    $response = $this->container->get('http_kernel')
      ->handle(Request::create('/api/flowdrop/nodes/no_such_type/metadata'));

    $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
  }

}
