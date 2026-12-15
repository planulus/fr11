<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_workflow\Controller\WorkflowController;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;

/**
 * Pins the render/response shape of WorkflowController::openWorkflowEntity().
 *
 * `WorkflowController` is named in the test-coverage plan's W2c wave as a
 * flat-0% HTML admin surface — a grep of
 * `docs/development/specification-registry.md` for
 * "WorkflowController"/"openWorkflowEntity"/"editor" turns up nothing; no
 * registry rule governs this surface. It is tested here for its own sake:
 * the bare-page response shape, the `#props` payload the SDC editor
 * component boots from (enriched nodes, endpoint config, navbar wiring), and
 * the attached library.
 *
 * Kernel, not Unit: `openWorkflowEntity()` type-hints the concrete
 * `FlowDropWorkflow` (not an interface), which is `final` — Prophecy cannot
 * double a final class — so a real saved workflow, built and routed through
 * the real container the way the router builds this controller, is the only
 * faithful fixture. Same pattern already used by the sibling "HTML, not
 * JSON" controllers in this program (`PlaygroundControllerTest`,
 * `SnapshotControllerRenderShapeTest`, `CheckpointControllerRenderShapeTest`).
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(WorkflowController::class)]
class WorkflowControllerTest extends WorkflowExecutionTestBase {

  /**
   * The controller under test, built the way the router builds it.
   */
  protected WorkflowController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['system', 'flowdrop_ui_components']);

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(WorkflowController::class);
    $this->assertInstanceOf(WorkflowController::class, $controller);
    $this->controller = $controller;
  }

  /**
   * Creates a StateGraph workflow, narrowed to the concrete entity class.
   *
   * `WorkflowController::openWorkflowEntity()` type-hints the concrete
   * `FlowDropWorkflow` (not `WorkflowDefinitionInterface`), matching the real
   * router's resolved parameter.
   *
   * @param string $id
   *   The workflow entity id.
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes (see node()).
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges (see edge()).
   */
  private function stateGraphWorkflow(string $id, array $nodes, array $edges): FlowDropWorkflow {
    $workflow = $this->createStateGraphWorkflow($id, $nodes, $edges);
    $this->assertInstanceOf(FlowDropWorkflow::class, $workflow);
    return $workflow;
  }

  /**
   * The response is a bare HTML page rendering the editor SDC.
   */
  public function testOpenWorkflowEntityRendersBarePage(): void {
    $workflow = $this->stateGraphWorkflow('wf_bare', [$this->loggerNode('sink', 'hello')], []);

    $response = $this->controller->openWorkflowEntity($workflow);

    $this->assertInstanceOf(HtmlResponse::class, $response);
    $this->assertSame(200, $response->getStatusCode());
    $content = (string) $response->getContent();
    // BarePageRenderer prefixes the page title with the workflow label.
    $this->assertStringContainsString((string) $workflow->label(), $content);
    $this->assertStringContainsString('flowdrop-editor-wf_bare', $content);
  }

  /**
   * The workflow data attached to the editor carries the enriched node shape.
   */
  public function testOpenWorkflowEntityEnrichesNodes(): void {
    $workflow = $this->stateGraphWorkflow('wf_enrich', [$this->loggerNode('sink', 'hello')], []);

    $response = $this->controller->openWorkflowEntity($workflow);
    $content = (string) $response->getContent();

    // enrichNodes() re-injects the constant React Flow type on every node,
    // matching the shape PlaygroundControllerTest pins for the sibling
    // enrichment call.
    $this->assertStringContainsString('universalNode', $content);
    $workflow_id = $workflow->id();
    $this->assertIsString($workflow_id);
    $this->assertStringContainsString($workflow_id, $content);
  }

  /**
   * A workflow with no nodes still renders — the empty-editor state.
   */
  public function testOpenWorkflowEntityEmptyWorkflowRenders(): void {
    $workflow = $this->stateGraphWorkflow('wf_empty', [], []);

    $response = $this->controller->openWorkflowEntity($workflow);

    $this->assertInstanceOf(HtmlResponse::class, $response);
    $this->assertSame(200, $response->getStatusCode());
  }

  /**
   * The editor library is attached so the SDC's JS/CSS load on the bare page.
   */
  public function testOpenWorkflowEntityAttachesEditorLibrary(): void {
    $workflow = $this->stateGraphWorkflow('wf_lib', [$this->loggerNode('sink', 'hello')], []);

    $response = $this->controller->openWorkflowEntity($workflow);

    $attachments = $response->getAttachments();
    $libraries = $attachments['library'] ?? [];
    $this->assertIsArray($libraries);
    $this->assertContains('flowdrop_workflow/editor', $libraries);
  }

  /**
   * Without Gin as the admin theme the page publishes no host colour scheme.
   *
   * The editor then treats the host as light. The page still varies with the
   * admin theme setting, so switching to Gin takes effect.
   */
  public function testOpenWorkflowEntityWithoutGinPublishesNoHostScheme(): void {
    $workflow = $this->stateGraphWorkflow('wf_scheme', [$this->loggerNode('sink', 'hello')], []);

    $response = $this->controller->openWorkflowEntity($workflow);

    $attachments = $response->getAttachments();
    $settings = $attachments['drupalSettings'] ?? [];
    $this->assertIsArray($settings);
    $this->assertArrayNotHasKey('gin', $settings);
    $this->assertContains('config:system.theme', $response->getCacheableMetadata()->getCacheTags());
  }

}
