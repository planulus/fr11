<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins every refusal the node-type door returns (API-8).
 *
 * The door answers through `cacheableErrorResponse()`, so each refusal is the
 * `{success, error, error_code}` envelope on a `CacheableJsonResponse`, and
 * the cacheability the controller assembled before refusing still travels
 * with it — a cached 404 has to be invalidated the moment the node type it
 * named is created.
 *
 * Covers spec-registry: API-8 (the 404 is `NOT_FOUND` at the wire; the four
 * 500 backstops are `INTERNAL_ERROR`; bodies pinned exactly)
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(NodesController::class)]
class NodesControllerRefusalTest extends KernelTestBase {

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
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * An unknown node type is the coded 404 at the wire, cacheability intact.
   *
   * Covers spec-registry: API-8
   */
  public function testUnknownNodeTypeReachesTheWireAsNotFound(): void {
    // Burn uid 1, which bypasses access.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view flowdrop_node_type']));
    $this->container->get('router.builder')->rebuild();

    $response = $this->container->get('http_kernel')->handle(
      Request::create('/api/flowdrop/nodes/no_such_type/metadata?_format=json', 'GET'),
    );

    $this->assertRefusal($response, Response::HTTP_NOT_FOUND, 'Node type not found', ApiErrorCode::NOT_FOUND);
    $this->assertInstanceOf(CacheableJsonResponse::class, $response);
    $metadata = $response->getCacheableMetadata();
    $this->assertContains('user.permissions', $metadata->getCacheContexts());
    $this->assertContains('languages:language_interface', $metadata->getCacheContexts());
    $this->assertContains('config:flowdrop_node_type_list', $metadata->getCacheTags());
  }

  /**
   * Metadata that cannot be built for an existing type is the coded 500.
   *
   * The resolver answers NULL only when building throws inside it; a stand-in
   * resolver returning NULL is the direct way to reach this arm.
   *
   * Covers spec-registry: API-8
   */
  public function testMetadataThatCannotBeBuiltIsTheCodedInternalError(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'broken',
        'label' => 'Broken',
        'category' => 'processing',
        'executor_plugin' => 'flowdrop_node_processor:nop',
      ])->save();

    $resolver = $this->createMock(NodeMetadataResolver::class);
    $resolver->method('buildForNodeType')->willReturn(NULL);
    $controller = new NodesController(
      $resolver,
      $this->container->get('flowdrop_node_type.port_configuration'),
    );

    $this->assertRefusal(
      $controller->getNodeMetadata('broken'),
      Response::HTTP_INTERNAL_SERVER_ERROR,
      'Failed to build node metadata',
      ApiErrorCode::INTERNAL_ERROR,
    );
  }

  /**
   * Each storage-failure backstop is the opaque, coded 500.
   *
   * The caught message is logged, never published.
   *
   * Covers spec-registry: API-8
   */
  public function testStorageFailureBackstopsAreTheCodedInternalError(): void {
    $controller = NodesController::create($this->container);
    $this->container->set('entity_type.manager', new class() {

      /**
       * Always throws, simulating a storage-layer failure.
       */
      public function getStorage(string $entity_type): EntityStorageInterface {
        throw new \RuntimeException('Storage backend unavailable');
      }

    });

    $cases = [
      'Failed to fetch node types' => fn (): CacheableJsonResponse => $controller->getNodes(),
      'Failed to fetch node metadata' => fn (): CacheableJsonResponse => $controller->getNodeMetadata('any'),
      'Failed to fetch nodes by category' => fn (): CacheableJsonResponse => $controller->getNodesByCategory('processing'),
    ];
    foreach ($cases as $error => $call) {
      $response = $call();
      $this->assertRefusal($response, Response::HTTP_INTERNAL_SERVER_ERROR, $error, ApiErrorCode::INTERNAL_ERROR);
      $this->assertStringNotContainsString('Storage backend unavailable', (string) $response->getContent());
    }
  }

  /**
   * Asserts the exact `{success, error, error_code}` refusal body.
   */
  private function assertRefusal(Response $response, int $status, string $error, string $errorCode): void {
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(
      ['success' => FALSE, 'error' => $error, 'error_code' => $errorCode],
      $this->getJsonArray($response),
    );
  }

}
