<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_trigger\Controller\TriggerConfigViewController;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests TriggerConfigViewController's redirect targets and required params.
 *
 * No specification-registry rule names this controller (a grep for
 * "trigger" in specification-registry.md only turns up EDGE-3, unrelated),
 * so this file pins behaviour rather than binding a registry id.
 *
 * `Url::fromRoute(...)->toString()` resolves its generator via
 * `\Drupal::urlGenerator()` when the returned `Url` object has no
 * instance-level generator set — and the controller never has a handle on
 * that instance to inject one into. `configure()`'s add-form branch is
 * therefore routed through a real (if stubbed) global container rather
 * than an entity mock, mirroring the container-wiring approach
 * `TriggerConfigApiControllerTest` already uses for
 * `ControllerBase::entityTypeManager()`.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(TriggerConfigViewController::class)]
class TriggerConfigViewControllerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The trigger config storage mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private $storage;

  /**
   * The URL generator mock backing `Url::fromRoute()->toString()`.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Routing\UrlGeneratorInterface>
   */
  private $urlGenerator;

  /**
   * The controller under test.
   */
  private TriggerConfigViewController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->storage = $this->prophesize(EntityStorageInterface::class);
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_trigger_config')->willReturn($this->storage->reveal());

    $this->urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
    // Reflects the route parameters/query back into a fake path so the
    // controller's own query-building logic (not core's URL generator) is
    // what gets asserted against.
    $this->urlGenerator->generateFromRoute(Argument::cetera())
      ->will(static function (array $args): string {
        [$route, , $options] = $args;
        self::assertIsString($route);
        self::assertIsArray($options);
        $query = is_array($options['query'] ?? NULL) ? $options['query'] : [];
        return '/' . $route . '?' . http_build_query($query);
      });

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entityTypeManager->reveal());
    $container->set('url_generator', $this->urlGenerator->reveal());
    \Drupal::setContainer($container);

    $this->controller = new TriggerConfigViewController();
  }

  // -------------------------------------------------------------------
  // view().
  // -------------------------------------------------------------------

  /**
   * Tests that view() always redirects to the entity's edit-form URL.
   *
   * Config entities have no view mode, so the canonical route is a
   * redirect rather than a rendered page — this is the entire behaviour
   * of the method.
   */
  public function testViewRedirectsToEditForm(): void {
    $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $editUrl = $this->prophesize(Url::class);
    $editUrl->toString()->willReturn('/admin/flowdrop/triggers/wf__n/edit');
    $entity->toUrl('edit-form')->willReturn($editUrl->reveal());

    $response = $this->controller->view($entity->reveal());

    $this->assertSame('/admin/flowdrop/triggers/wf__n/edit', $response->getTargetUrl());
  }

  // -------------------------------------------------------------------
  // configure().
  // -------------------------------------------------------------------

  /**
   * Tests that a missing `workflow` query parameter is a 400.
   *
   * The rejection happens before anything else runs.
   */
  public function testConfigureMissingWorkflowIsRejected(): void {
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('workflow parameter is required');

    $this->controller->configure(Request::create('/flowdrop/trigger/configure', 'GET', ['node' => 'n1']));
  }

  /**
   * A missing `node` query parameter is a 400.
   */
  public function testConfigureMissingNodeIsRejected(): void {
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('node parameter is required');

    $this->controller->configure(Request::create('/flowdrop/trigger/configure', 'GET', ['workflow' => 'wf1']));
  }

  /**
   * An existing trigger config redirects straight to its edit form.
   */
  public function testConfigureExistingEntityRedirectsToEditForm(): void {
    $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $editUrl = $this->prophesize(Url::class);
    $editUrl->toString()->willReturn('/admin/flowdrop/triggers/wf1__n1/edit');
    $entity->toUrl('edit-form')->willReturn($editUrl->reveal());
    $this->storage->load('wf1__n1')->willReturn($entity->reveal());

    $response = $this->controller->configure(
      Request::create('/flowdrop/trigger/configure', 'GET', ['workflow' => 'wf1', 'node' => 'n1']),
    );

    $this->assertSame('/admin/flowdrop/triggers/wf1__n1/edit', $response->getTargetUrl());
  }

  /**
   * Tests that a not-yet-created trigger config redirects to the add form.
   *
   * Workflow and node are carried through as query parameters.
   */
  public function testConfigureMissingEntityRedirectsToAddFormWithWorkflowAndNode(): void {
    $this->storage->load('wf1__n1')->willReturn(NULL);

    $response = $this->controller->configure(
      Request::create('/flowdrop/trigger/configure', 'GET', ['workflow' => 'wf1', 'node' => 'n1']),
    );

    $this->assertStringContainsString('entity.flowdrop_trigger_config.add_form', (string) $response->getTargetUrl());
    $this->assertStringContainsString('workflow=wf1', (string) $response->getTargetUrl());
    $this->assertStringContainsString('node=n1', (string) $response->getTargetUrl());
    $this->assertStringNotContainsString('label=', (string) $response->getTargetUrl());
    $this->assertStringNotContainsString('category=', (string) $response->getTargetUrl());
  }

  /**
   * Tests that `label` and `category` reach the add form when present.
   */
  public function testConfigureMissingEntityPassesThroughLabelAndCategory(): void {
    $this->storage->load('wf1__n1')->willReturn(NULL);

    $response = $this->controller->configure(
      Request::create('/flowdrop/trigger/configure', 'GET', [
        'workflow' => 'wf1',
        'node' => 'n1',
        'label' => 'My Trigger',
        'category' => 'entity',
      ]),
    );

    $target = (string) $response->getTargetUrl();
    $this->assertStringContainsString('label=My+Trigger', $target);
    $this->assertStringContainsString('category=entity', $target);
  }

  /**
   * Tests that an empty `label`/`category` value is treated as absent.
   *
   * This matches the controller's `empty()` guard.
   */
  public function testConfigureMissingEntityEmptyLabelAndCategoryOmitted(): void {
    $this->storage->load('wf1__n1')->willReturn(NULL);

    $response = $this->controller->configure(
      Request::create('/flowdrop/trigger/configure', 'GET', [
        'workflow' => 'wf1',
        'node' => 'n1',
        'label' => '',
        'category' => '',
      ]),
    );

    $target = (string) $response->getTargetUrl();
    $this->assertStringNotContainsString('label=', $target);
    $this->assertStringNotContainsString('category=', $target);
  }

}
