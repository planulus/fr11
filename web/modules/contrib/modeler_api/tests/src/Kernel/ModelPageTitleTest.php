<?php

declare(strict_types=1);

namespace Drupal\Tests\modeler_api\Kernel;

use Drupal\Core\Routing\RouteMatch;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\modeler_api_test\Entity\TestModel;
use Drupal\modeler_api_test\Plugin\ModelerApiModelOwner\TestModelOwner;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests that a model's view and edit pages are titled after the model.
 */
#[Group('modeler_api')]
#[RunTestsInSeparateProcesses]
final class ModelPageTitleTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'modeler_api',
    'modeler_api_test',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The path based breadcrumb reads the front page from system.site.
    $this->installConfig(['system']);
  }

  /**
   * Each page of a model resolves a title naming the model.
   *
   * Core's breadcrumb names a parent page after its title and leaves out a
   * page without one, so a page below a model showed no crumb for the model.
   * Fails when one of these routes resolves no title, or an edit page the
   * bare label.
   */
  public function testModelPagesAreTitledAfterTheModel(): void {
    TestModelOwner::$basePath = 'admin/modeler-api-test';
    $this->container->get('router.builder')->rebuild();
    $model = TestModel::create(['id' => 'leave', 'label' => 'Leave request']);
    $model->save();

    $route_provider = $this->container->get('router.route_provider');
    $title_resolver = $this->container->get('title_resolver');
    // A view page is titled with the label and an edit page "Edit <label>",
    // as core titles an entity's own routes. An edit page titled with the
    // bare label would repeat its parent's crumb in a breadcrumb that ends
    // with the current page, such as Easy Breadcrumb's.
    foreach ([
      'entity.modeler_api_test_model.canonical' => 'Leave request',
      // Named edit_form, since the test model has no edit form of its own.
      'entity.modeler_api_test_model.edit_form' => 'Edit Leave request',
      'entity.modeler_api_test_model.view_with.modeler_api_test' => 'Leave request',
      'entity.modeler_api_test_model.edit_with.modeler_api_test' => 'Edit Leave request',
    ] as $route_name => $expected) {
      $route = $route_provider->getRouteByName($route_name);
      $request = Request::create('/');
      // As the router and the parameter converters leave them for the route.
      $request->attributes->add([
        '_route' => $route_name,
        '_route_object' => $route,
        'modeler_api_test_model' => $model,
        'model' => $model,
        '_raw_variables' => new InputBag(['modeler_api_test_model' => 'leave']),
      ]);
      $this->assertSame($expected, strip_tags((string) $title_resolver->getTitle($request, $route)), $route_name);
    }

    // And so the breadcrumb of a page below the model names the model, as
    // core's path-based breadcrumb builds it: each parent path matched
    // through the router, its access checked, its title resolved.
    $this->setUpCurrentUser([], [], TRUE);
    $request = Request::create('/admin/modeler-api-test/leave/edit');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $this->container->get('router.request_context')->fromRequest($request);
    $parameters = $this->container->get('router')->matchRequest($request);
    $route_match = new RouteMatch($parameters['_route'], $parameters['_route_object'], [], []);
    $crumbs = [];
    foreach ($this->container->get('breadcrumb')->build($route_match)->getLinks() as $link) {
      $crumbs[] = (string) $link->getText();
    }
    $this->assertContains('Leave request', $crumbs, 'The model has its crumb: ' . implode(' > ', $crumbs));
  }

}
