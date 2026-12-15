<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the route-level access contract of the two editor metadata doors.
 *
 * RT-META's other eight rules are bound by tests that call the controllers
 * directly, which is the right way to pin a payload shape and the wrong way to
 * pin access: **every one of them would pass unchanged if a route lost its
 * `_permission` entirely.** Neither door has a controller-side access check to
 * fall back on — unlike SNAP-2's load-then-ask ladder — so the route
 * definition is the whole access contract, and nothing was reading it.
 *
 * These assertions are deliberately about the route's own requirements rather
 * than an end-to-end denial. A kernel request cannot demonstrate the permission
 * being enforced without also exercising the access manager, the router and the
 * current user, none of which is what this rule is about; and a widened
 * permission string is invisible to an end-to-end test that only ever drives
 * the granted case.
 *
 * Covers spec-registry: META-9 (both doors are GET-only and gate on a named
 * permission, enforced purely at the route)
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class EditorMetadataDoorRouteContractTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_workflow',
  ];

  /**
   * The routes RT-META governs, with the contract each one carries.
   *
   * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
   *   Test cases keyed by a readable name: route name, path, permission
   *   requirement and allowed methods.
   */
  public static function doorProvider(): array {
    return [
      'categories' => [
        'flowdrop_node_category.api.categories',
        '/api/flowdrop/categories',
        'view flowdrop_node_category+administer flowdrop',
        ['GET'],
      ],
      'workflow schema' => [
        'flowdrop_workflow.api.workflows.schema',
        '/api/flowdrop/workflows/{id}/schema',
        'access workflow schemas',
        ['GET'],
      ],
    ];
  }

  /**
   * Each door keeps its path, its permission and its method list.
   *
   * The permission string is asserted verbatim, `+` separators included,
   * because `+` is OR: adding one more alternative widens who may read the
   * door, and that is exactly the change no other test would notice. The
   * method list is asserted because an empty one means *every* method, so
   * dropping `methods:` from the route silently opens POST, PUT and DELETE on
   * a controller written for GET.
   *
   * Covers spec-registry: META-9 (both doors are GET-only and gate on a named
   * permission, enforced purely at the route)
   *
   * @param string $routeName
   *   The route to assert.
   * @param string $path
   *   The path the route must serve.
   * @param string $permission
   *   The `_permission` requirement, verbatim.
   * @param list<string> $methods
   *   The methods the route must allow.
   */
  #[DataProvider('doorProvider')]
  public function testDoorRouteContract(
    string $routeName,
    string $path,
    string $permission,
    array $methods,
  ): void {
    $route = $this->container->get('router.route_provider')->getRouteByName($routeName);

    $this->assertSame($path, $route->getPath());
    $this->assertSame($permission, $route->getRequirement('_permission'), sprintf(
      '%s must gate on exactly "%s" — `+` is OR, so an extra alternative widens who may read this door.',
      $routeName,
      $permission,
    ));
    $this->assertSame($methods, $route->getMethods(), sprintf(
      '%s must allow only %s — an empty method list means every method.',
      $routeName,
      implode(', ', $methods),
    ));
  }

  /**
   * The permission each door names is actually declared by its module.
   *
   * A route requiring a permission no module defines is not a locked door: it
   * names a permission nobody can hold, so the route answers 403 to everyone
   * including the administrator, and the failure looks like a config problem
   * rather than a typo. Asserted against the permission handler rather than
   * the YAML so a rename on either side has to be a deliberate pair.
   *
   * Covers spec-registry: META-9 (both doors are GET-only and gate on a named
   * permission, enforced purely at the route)
   */
  public function testEveryNamedPermissionExists(): void {
    $declared = array_keys($this->container->get('user.permissions')->getPermissions());

    foreach (self::doorProvider() as $case) {
      foreach (explode('+', $case[2]) as $permission) {
        $this->assertContains($permission, $declared, sprintf(
          'Route %s requires "%s", which no module declares.',
          $case[0],
          $permission,
        ));
      }
    }
  }

}
