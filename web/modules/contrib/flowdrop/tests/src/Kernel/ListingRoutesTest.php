<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the admin listing routes: one route per listing path, old names alias.
 *
 * Six listing routes (flowdrop.jobs, flowdrop.pipelines,
 * flowdrop.config.node_types, flowdrop.triggers and the job and pipeline type
 * lists under flowdrop.structure) were hand-written beside the
 * entity type's own collection route on the same path. For triggers the
 * duplicate pointed at a controller that answered 400 without query
 * parameters. They are now deprecated aliases of the collection routes, and no
 * listing path may be served by more than one route.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class ListingRoutesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'flowdrop',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_node_type',
    'flowdrop_node_category',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_trigger',
    'flowdrop_session',
    'flowdrop_runtime',
    'flowdrop_interrupt',
    'flowdrop_stategraph',
  ];

  /**
   * The old route names resolve to the collection route's URL.
   *
   * @dataProvider aliasProvider
   */
  #[DataProvider('aliasProvider')]
  public function testDeprecatedAliasGeneratesCollectionUrl(string $old, string $collection): void {
    $expected = Url::fromRoute($collection)->toString();
    $this->assertNotSame('', $expected);
    $this->assertSame($expected, Url::fromRoute($old)->toString());
  }

  /**
   * Loading an old route by name hands back the collection route, deprecated.
   *
   * @dataProvider aliasProvider
   */
  #[DataProvider('aliasProvider')]
  public function testDeprecatedAliasLoadsCollectionRoute(string $old, string $collection): void {
    $this->expectUserDeprecationMessage(sprintf(
      'The "%s" route is deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use "%s". See https://www.drupal.org/node/TBD',
      $old,
      $collection,
    ));
    $provider = $this->container->get('router.route_provider');
    $this->assertSame(
      $provider->getRouteByName($collection)->getPath(),
      $provider->getRouteByName($old)->getPath(),
    );
  }

  /**
   * Provides each old route name with its collection route.
   *
   * @return array<string, array{string, string}>
   *   Old route name, collection route name.
   */
  public static function aliasProvider(): array {
    return [
      'jobs' => ['flowdrop.jobs', 'entity.flowdrop_job.collection'],
      'pipelines' => ['flowdrop.pipelines', 'entity.flowdrop_pipeline.collection'],
      'node types' => ['flowdrop.config.node_types', 'entity.flowdrop_node_type.collection'],
      'triggers' => ['flowdrop.triggers', 'entity.flowdrop_trigger_config.collection'],
      'job types' => ['flowdrop.structure.job_types', 'entity.flowdrop_job_type.collection'],
      'pipeline types' => ['flowdrop.structure.pipeline_types', 'entity.flowdrop_pipeline_type.collection'],
    ];
  }

  /**
   * The collection routes let in everyone the removed routes let in.
   *
   * The hand-written routes allowed "view own"/"view any" holders; the entity
   * collection route only carries the admin permission unless the entity type
   * names a collection permission.
   *
   * @param string $collection
   *   The collection route name.
   * @param string[] $permissions
   *   The permissions the removed route accepted.
   */
  #[DataProvider('collectionPermissionProvider')]
  public function testCollectionKeepsPermissions(string $collection, array $permissions): void {
    $route = $this->container->get('router.route_provider')->getRouteByName($collection);
    $actual = explode('+', (string) $route->getRequirement('_permission'));
    sort($actual);
    sort($permissions);
    $this->assertSame($permissions, $actual);
  }

  /**
   * Provides each collection route with the removed route's permissions.
   *
   * @return array<string, array{string, string[]}>
   *   The cases.
   */
  public static function collectionPermissionProvider(): array {
    return [
      'jobs' => [
        'entity.flowdrop_job.collection',
        ['view own flowdrop_job', 'view any flowdrop_job', 'administer flowdrop_job types', 'administer flowdrop'],
      ],
      'pipelines' => [
        'entity.flowdrop_pipeline.collection',
        [
          'view own flowdrop_pipeline',
          'view any flowdrop_pipeline',
          'administer flowdrop_pipeline types',
          'administer flowdrop',
        ],
      ],
      'node types' => [
        'entity.flowdrop_node_type.collection',
        ['view flowdrop_node_type', 'administer flowdrop_node_type', 'administer flowdrop'],
      ],
      'triggers' => ['entity.flowdrop_trigger_config.collection', ['administer flowdrop triggers']],
      'job types' => ['entity.flowdrop_job_type.collection', ['administer flowdrop_job types']],
      'pipeline types' => ['entity.flowdrop_pipeline_type.collection', ['administer flowdrop_pipeline types']],
    ];
  }

  /**
   * Every listing path is served by exactly one route.
   *
   * @dataProvider listingPathProvider
   */
  #[DataProvider('listingPathProvider')]
  public function testListingPathHasExactlyOneRoute(string $path): void {
    $names = [];
    foreach ($this->container->get('router.route_provider')->getAllRoutes() as $name => $route) {
      if ($route->getPath() === $path) {
        $names[] = $name;
      }
    }
    $this->assertCount(1, $names, sprintf('Routes serving %s: %s', $path, implode(', ', $names)));
  }

  /**
   * Provides the admin listing paths.
   *
   * @return array<string, array{string}>
   *   Keyed by listing title.
   */
  public static function listingPathProvider(): array {
    $paths = [
      'Workflows' => '/admin/flowdrop/workflows',
      'Pipelines' => '/admin/flowdrop/pipelines',
      'Jobs' => '/admin/flowdrop/jobs',
      'Sessions' => '/admin/flowdrop/sessions',
      'Snapshots' => '/admin/flowdrop/snapshots',
      'Interrupts' => '/admin/flowdrop/interrupts',
      'Triggers' => '/admin/flowdrop/triggers',
      'Node types' => '/admin/flowdrop/config/node-types',
      'Node categories' => '/admin/flowdrop/config/categories',
      'Port shapes' => '/admin/flowdrop/config/port-shapes',
      'Trusted publishers' => '/admin/flowdrop/config/trusted-publishers',
      'Job types' => '/admin/flowdrop/structure/job-types',
      'Pipeline types' => '/admin/flowdrop/structure/pipeline-types',
      'Checkpoints' => '/admin/flowdrop/stategraph/checkpoints',
    ];
    return array_map(static fn(string $p): array => [$p], $paths);
  }

}
