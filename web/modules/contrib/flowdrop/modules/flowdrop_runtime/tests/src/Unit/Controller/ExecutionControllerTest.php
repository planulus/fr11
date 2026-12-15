<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\flowdrop_runtime\Controller\ExecutionController;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests ExecutionController's landing-page render array shape.
 *
 * No specification-registry rule names this controller — a grep for
 * "ExecutionController" and "execution overview" in
 * specification-registry.md returns nothing; the coverage plan
 * (`.claude/plans/test-coverage-program.md`, Wave 2b) explicitly files this
 * controller under "HTML/admin, lower risk" rather than under any RT- or
 * API- contract. These tests pin the render-array shape only: the module path
 * prefix, the attached libraries, and the three action links (title,
 * description, url, non-empty icon) so a future refactor cannot silently
 * drop a link or break the `flowdrop_ui_components` asset wiring.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ExecutionController::class)]
class ExecutionControllerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The module extension list mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Extension\ModuleExtensionList>
   */
  private $moduleExtensionList;

  /**
   * The controller under test.
   */
  private ExecutionController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->moduleExtensionList = $this->prophesize(ModuleExtensionList::class);
    $this->moduleExtensionList->getPath('flowdrop_ui_components')
      ->willReturn('modules/contrib/flowdrop_ui_components');

    // Url::fromRoute()->toString() reaches through \Drupal::urlGenerator(),
    // which pulls the 'url_generator' service from the global container —
    // it is not constructor-injected into this controller, so it has to be
    // wired through \Drupal::setContainer(), mirroring
    // TriggerConfigApiControllerTest's entity_type.manager wiring.
    $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
    $urlGenerator->generateFromRoute('flowdrop.execute.workflow', [], [], FALSE)
      ->willReturn('/flowdrop/execute/workflow');
    $urlGenerator->generateFromRoute('flowdrop.execute.pipeline', [], [], FALSE)
      ->willReturn('/flowdrop/execute/pipeline');
    $urlGenerator->generateFromRoute('flowdrop.execute.interact', [], [], FALSE)
      ->willReturn('/flowdrop/execute/interact');
    $urlGenerator->generateFromRoute(Argument::any(), Argument::any(), Argument::any(), Argument::any())
      ->willReturn('/fallback');

    $container = new ContainerBuilder();
    $container->set('url_generator', $urlGenerator->reveal());
    \Drupal::setContainer($container);

    $this->controller = new ExecutionController($this->moduleExtensionList->reveal());
    $this->controller->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Returns the controller's overview() render array, narrowed to array.
   *
   * @return array<mixed>
   *   The render array.
   */
  private function overviewBuild(): array {
    $build = $this->controller->overview();
    $this->assertIsArray($build);

    return $build;
  }

  /**
   * Returns a named action link from the overview's links region.
   *
   * @return array<mixed>
   *   The action-link render array.
   */
  private function overviewActionLink(string $name): array {
    $build = $this->overviewBuild();

    $this->assertIsArray($build['main']);
    $main = $build['main'];

    $this->assertIsArray($main['links']);
    $links = $main['links'];

    $this->assertArrayHasKey($name, $links);
    $link = $links[$name];
    $this->assertIsArray($link);

    return $link;
  }

  /**
   * The outer container carries the fullscreen-layout class and libraries.
   */
  public function testOverviewOuterContainerShape(): void {
    $build = $this->overviewBuild();

    $this->assertSame('container', $build['#type']);

    $this->assertIsArray($build['#attributes']);
    $this->assertSame(['fd-fullscreen-layout'], $build['#attributes']['class']);

    $this->assertIsArray($build['#attached']);
    $this->assertSame(
      ['flowdrop_ui_components/fullscreen-layout', 'flowdrop_ui_components/base'],
      $build['#attached']['library'],
    );
  }

  /**
   * The main region is constrained and carries the intro description.
   */
  public function testOverviewMainDescription(): void {
    $build = $this->overviewBuild();

    $this->assertIsArray($build['main']);
    $main = $build['main'];

    $this->assertIsArray($main['#attributes']);
    $this->assertSame(
      ['fd-fullscreen-main', 'fd-fullscreen-main--constrained'],
      $main['#attributes']['class'],
    );

    $this->assertIsArray($main['description']);
    $description = $main['description'];
    $this->assertSame('html_tag', $description['#type']);
    $this->assertSame('p', $description['#tag']);
    $this->assertInstanceOf(\Stringable::class, $description['#value']);
    $this->assertSame(
      'Execute workflows and pipelines, or interact with running executions.',
      (string) $description['#value'],
    );
    $this->assertIsArray($description['#attributes']);
    $this->assertSame(['fd-text-secondary', 'fd-mb-6'], $description['#attributes']['class']);
  }

  /**
   * The links container wraps all three action-link components.
   */
  public function testOverviewLinksContainerHasThreeActions(): void {
    $build = $this->overviewBuild();

    $this->assertIsArray($build['main']);
    $main = $build['main'];

    $this->assertIsArray($main['links']);
    $links = $main['links'];

    $this->assertIsArray($links['#attributes']);
    $this->assertSame(['fd-actions-grid', 'fd-stagger-in'], $links['#attributes']['class']);
    $this->assertArrayHasKey('execute_workflow', $links);
    $this->assertArrayHasKey('execute_pipeline', $links);
    $this->assertArrayHasKey('interact', $links);
  }

  /**
   * The "Run Workflow" action link carries the workflow-execution route.
   */
  public function testExecuteWorkflowLink(): void {
    $link = $this->overviewActionLink('execute_workflow');

    $this->assertSame('component', $link['#type']);
    $this->assertSame('flowdrop_ui_components:action-link', $link['#component']);

    $this->assertIsArray($link['#props']);
    $props = $link['#props'];

    $this->assertInstanceOf(\Stringable::class, $props['title']);
    $this->assertSame('Run Workflow', (string) $props['title']);
    $this->assertInstanceOf(\Stringable::class, $props['description']);
    $this->assertSame(
      'Start a workflow execution with pipeline options',
      (string) $props['description'],
    );
    $this->assertSame('/flowdrop/execute/workflow', $props['url']);
    $this->assertIsString($props['icon']);
    $this->assertStringContainsString('<svg', $props['icon']);
  }

  /**
   * The "Run Pipeline" action link carries the pipeline-execution route.
   */
  public function testExecutePipelineLink(): void {
    $link = $this->overviewActionLink('execute_pipeline');

    $this->assertIsArray($link['#props']);
    $props = $link['#props'];

    $this->assertInstanceOf(\Stringable::class, $props['title']);
    $this->assertSame('Run Pipeline', (string) $props['title']);
    $this->assertInstanceOf(\Stringable::class, $props['description']);
    $this->assertSame('Run an existing pipeline directly', (string) $props['description']);
    $this->assertSame('/flowdrop/execute/pipeline', $props['url']);
    $this->assertIsString($props['icon']);
    $this->assertStringContainsString('<svg', $props['icon']);
  }

  /**
   * The "Pipeline Interaction" action link carries the interact route.
   */
  public function testInteractLink(): void {
    $link = $this->overviewActionLink('interact');

    $this->assertIsArray($link['#props']);
    $props = $link['#props'];

    $this->assertInstanceOf(\Stringable::class, $props['title']);
    $this->assertSame('Pipeline Interaction', (string) $props['title']);
    $this->assertInstanceOf(\Stringable::class, $props['description']);
    $this->assertSame('Manage and control running pipelines', (string) $props['description']);
    $this->assertSame('/flowdrop/execute/interact', $props['url']);
    $this->assertIsString($props['icon']);
    $this->assertStringContainsString('<svg', $props['icon']);
  }

}
