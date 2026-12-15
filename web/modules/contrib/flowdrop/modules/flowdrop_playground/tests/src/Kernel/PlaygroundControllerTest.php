<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use Drupal\Tests\flowdrop_playground\Traits\BindsPlaygroundChatTrait;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Url;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_playground\Controller\PlaygroundController;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pins the render/response shape of the playground's HTML admin surfaces.
 *
 * `PlaygroundController` is named in the test-coverage plan's W2b wave as
 * one of the "HTML/admin, lower risk" controllers (126 statements, no
 * fdnpm JSON contract) — a grep of `docs/development/specification-registry.md`
 * for "PlaygroundController"/"sessionsList"/"sessionPage" turns up nothing;
 * no registry rule governs this surface. It is tested here for its own sake:
 * the sessions-list table shape, the single-session bare-page render (the
 * `data-*` attributes the Svelte app boots from), the `listSessions`
 * endpoint-override contract documented in
 * `FlowDropEndpointConfigService::generateEndpointConfig()`, and the
 * auto-run/chat-input interaction.
 *
 * Kernel, not Unit: `FlowDropWorkflow` (the concrete class the controller's
 * methods type-hint, not an interface) is `final`, so Prophecy cannot double
 * it, and its `label()` resolves through `EntityBase::getEntityType()` ->
 * the real entity type manager. A real saved workflow (and a real session,
 * whose route access and owner-display logic are likewise entity-system
 * behaviour) is the only faithful fixture, so this follows the same
 * Kernel/`WorkflowExecutionTestBase` pattern already used for the sibling
 * "HTML, not JSON" controllers in this wave
 * (`SnapshotControllerRenderShapeTest`, `CheckpointControllerRenderShapeTest`).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[CoversClass(PlaygroundController::class)]
class PlaygroundControllerTest extends WorkflowExecutionTestBase {

  use BindsPlaygroundChatTrait;

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * The controller under test, built the way the router builds it.
   */
  protected PlaygroundController $controller;

  /**
   * A session owner with a real, distinguishable display name.
   */
  protected UserInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses all access checks, which would
    // make the session-list link's access() check pass vacuously.
    $this->createUser();
    // date.formatter's 'short' format needs the format config entity;
    // installConfig(['flowdrop_playground']) seeds the auto_run default.
    $this->installConfig(['system', 'flowdrop_playground']);

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PlaygroundController::class);
    $this->assertInstanceOf(PlaygroundController::class, $controller);
    $this->controller = $controller;

    $this->owner = $this->createUser([
      'view own flowdrop_session',
      'view any flowdrop_session',
    ], 'session_owner');
  }

  /**
   * Creates and saves a session for a workflow, owned by the given account.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow the session belongs to.
   * @param array<string, mixed> $values
   *   Field value overrides.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface
   *   The saved session.
   */
  private function createSession(WorkflowDefinitionInterface $workflow, array $values = []): FlowDropSessionInterface {
    /** @var \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session */
    $session = FlowDropSession::create($values + [
      'workflow_id' => $workflow->id(),
      'name' => 'Test session',
      'status' => SessionStatus::Idle->value,
      'uid' => $this->owner->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Extracts a `data-*` attribute's raw (HTML-decoded) value from markup.
   */
  private function dataAttribute(string $html, string $name): ?string {
    if (!preg_match('/' . preg_quote($name, '/') . '="([^"]*)"/', $html, $matches)) {
      return NULL;
    }
    return html_entity_decode($matches[1], ENT_QUOTES);
  }

  /**
   * Creates a StateGraph workflow, narrowed to the concrete entity class.
   *
   * `PlaygroundController`'s methods type-hint the concrete `FlowDropWorkflow`
   * (not the `WorkflowDefinitionInterface` the test base's factory declares),
   * matching the real router's resolved parameter. The base factory always
   * saves and returns a real `FlowDropWorkflow` under the hood; this just
   * pins that down for the type checker.
   *
   * @param string $id
   *   The workflow entity id.
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes (see node()).
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges (see edge()).
   * @param array<string, mixed> $orchestratorSettings
   *   Settings merged over the StateGraph defaults.
   */
  private function stateGraphWorkflow(string $id, array $nodes, array $edges, array $orchestratorSettings = []): FlowDropWorkflow {
    $workflow = $this->createStateGraphWorkflow($id, $nodes, $edges, $orchestratorSettings);
    $this->assertInstanceOf(FlowDropWorkflow::class, $workflow);
    return $workflow;
  }

  // -------------------------------------------------------------------
  // sessionPage().
  // -------------------------------------------------------------------

  /**
   * A session whose workflow_id does not match the route's workflow is 404.
   */
  public function testSessionPageMismatchedWorkflowIs404(): void {
    $workflowA = $this->stateGraphWorkflow('wf_a', [$this->loggerNode('sink', 'a')], []);
    $workflowB = $this->stateGraphWorkflow('wf_b', [$this->loggerNode('sink', 'b')], []);
    $session = $this->createSession($workflowA);

    $this->expectException(NotFoundHttpException::class);
    $this->controller->sessionPage($workflowB, $session);
  }

  /**
   * The matching case renders a bare HTML page with the expected container.
   */
  public function testSessionPageRendersBarePageForMatchingWorkflow(): void {
    $workflow = $this->stateGraphWorkflow('wf_match', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
    ], []);
    $session = $this->createSession($workflow);

    $response = $this->controller->sessionPage($workflow, $session);

    $this->assertInstanceOf(HtmlResponse::class, $response);
    $this->assertSame(200, $response->getStatusCode());
    $content = (string) $response->getContent();
    $this->assertStringContainsString('id="flowdrop-playground-wf_match"', $content);
    $this->assertStringContainsString('data-flowdrop-playground', $content);
  }

  /**
   * The `workflow` data attribute carries the enriched workflow shape.
   */
  public function testSessionPageWorkflowDataAttributeShape(): void {
    $workflow = $this->stateGraphWorkflow('wf_data', [
      $this->loggerNode('sink', 'hello'),
    ], []);
    $session = $this->createSession($workflow);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();
    $workflowJson = $this->dataAttribute($content, 'data-workflow');
    $this->assertIsString($workflowJson);
    $decoded = json_decode($workflowJson, TRUE);
    $this->assertIsArray($decoded);
    $this->assertSame(['id', 'label', 'description', 'nodes', 'edges', 'metadata', 'created', 'changed', 'playground'], array_keys($decoded));
    // The Playground settings and the binding in effect ride along (F9); a
    // workflow nobody set a chat up for has none.
    $this->assertIsArray($decoded['playground']);
    $this->assertNull($decoded['playground']['chat']);
    $this->assertSame('none', $decoded['playground']['source']);
    $this->assertSame('wf_data', $decoded['id']);
    $this->assertSame($workflow->label(), $decoded['label']);
    $nodes = $decoded['nodes'];
    $this->assertIsArray($nodes);
    $this->assertCount(1, $nodes);
    $firstNode = $nodes[0];
    $this->assertIsArray($firstNode);
    // enrichNodes() re-injects the constant React Flow type on every node.
    $this->assertSame('universalNode', $firstNode['type']);
  }

  /**
   * The playground `listSessions` endpoint is narrowed to just this session.
   *
   * Pins the override documented on `FlowDropEndpointConfigService`: the
   * single key is replaced, every other key in the `playground` group (e.g.
   * `sendMessage`, `stopExecution`) must still be present.
   */
  public function testSessionPageListSessionsEndpointPinnedToSession(): void {
    $workflow = $this->stateGraphWorkflow('wf_endpoint', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();
    $endpointJson = $this->dataAttribute($content, 'data-endpoint-config');
    $this->assertIsString($endpointJson);
    $decoded = json_decode($endpointJson, TRUE);
    $this->assertIsArray($decoded);
    $endpoints = $decoded['endpoints'];
    $this->assertIsArray($endpoints);
    $playground = $endpoints['playground'];
    $this->assertIsArray($playground);
    $this->assertSame(
      '/workflows/{id}/playground/sessions?ids=' . $session->id(),
      $playground['listSessions'],
    );
    // The other keys of the same group must survive the single-key override.
    $this->assertArrayHasKey('sendMessage', $playground);
    $this->assertArrayHasKey('stopExecution', $playground);
  }

  /**
   * The back URL lands on this workflow's sessions list route.
   */
  public function testSessionPageBackUrlPointsToSessionsList(): void {
    $workflow = $this->stateGraphWorkflow('wf_back', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();
    $backUrl = $this->dataAttribute($content, 'data-back-url');
    $this->assertIsString($backUrl);
    $this->assertStringContainsString('/admin/flowdrop/workflows/wf_back/session', $backUrl);
  }

  /**
   * The session UUID is pinned as the initial session, with siblings hidden.
   *
   * These four attributes together lock the per-session URL to exactly one
   * session: no create button, no sibling list, and the switcher opens
   * already pointed at this session.
   */
  public function testSessionPageLocksToSingleSession(): void {
    $workflow = $this->stateGraphWorkflow('wf_lock', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();

    $this->assertSame((string) $session->uuid(), $this->dataAttribute($content, 'data-initial-session-id'));
    $this->assertSame('true', $this->dataAttribute($content, 'data-show-session-header'));
    $this->assertSame('false', $this->dataAttribute($content, 'data-show-new-session-button'));
    $this->assertSame('false', $this->dataAttribute($content, 'data-show-session-list'));
  }

  /**
   * A workflow with a chat input node shows the chat box and never auto-runs.
   */
  public function testSessionPageChatInputWorkflowShowsChatAndNeverAutoRuns(): void {
    $this->config('flowdrop_playground.settings')->set('auto_run', TRUE)->save();
    $workflow = $this->stateGraphWorkflow('wf_chat', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
    ], []);
    $this->bindPlaygroundChat($workflow, 'chat_input.1', '');
    $session = $this->createSession($workflow);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();

    $this->assertSame('true', $this->dataAttribute($content, 'data-show-chat-input'));
    // Rendering a chat-input page must never auto-start a run, even with
    // auto_run enabled site-wide.
    $this->assertStringNotContainsString('data-auto-run="true"', $content);
  }

  /**
   * A workflow nobody set a chat up for shows no chat box (Q12).
   *
   * Having a `chat_input` node is not enough: nothing is guessed from node
   * types, so without Playground settings (or an interface `turn`) there is
   * no chat, even though the page is the one a chat workflow gets.
   */
  public function testSessionPageWithoutChatSettingsShowsNoChatBox(): void {
    $workflow = $this->stateGraphWorkflow('wf_unbound_chat', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
    ], []);
    $session = $this->createSession($workflow);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();

    $this->assertSame('false', $this->dataAttribute($content, 'data-show-chat-input'));
  }

  /**
   * A non-chat workflow auto-runs only when the site setting is enabled.
   */
  public function testSessionPageNonChatWorkflowAutoRunFollowsConfig(): void {
    $workflow = $this->stateGraphWorkflow('wf_no_chat', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow);

    $disabled = (string) $this->controller->sessionPage($workflow, $session)->getContent();
    $this->assertSame('false', $this->dataAttribute($disabled, 'data-show-chat-input'));
    $this->assertStringNotContainsString('data-auto-run="true"', $disabled);

    $this->config('flowdrop_playground.settings')->set('auto_run', TRUE)->save();
    $enabled = (string) $this->controller->sessionPage($workflow, $session)->getContent();
    $this->assertStringContainsString('data-auto-run="true"', $enabled);
  }

  // -------------------------------------------------------------------
  // sessionPageTitle().
  // -------------------------------------------------------------------

  /**
   * The standalone page announces its deprecation and offers the editor.
   *
   * With Test mode on, the button opens the workflow's editor in Test mode.
   * The session is not passed on yet (Test mode runs the workflow's own test
   * session), so the link carries the mode and nothing else.
   */
  public function testSessionPageCarriesDeprecationNoticeWithOpenInEditorButton(): void {
    $this->setCurrentUser($this->createUser(['edit flowdrop_workflow', 'view any flowdrop_session']));
    $workflow = $this->stateGraphWorkflow('wf_deprecated', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow);
    $this->requestSessionPage($workflow, $session);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();

    $this->assertStringContainsString('data-flowdrop-playground-deprecation', $content);
    $this->assertStringContainsString("The standalone Playground is deprecated; test workflows in the editor&#039;s Test mode.", $content);
    $this->assertMatchesRegularExpression(
      '#<a class="fd-playground-deprecation__action" href="[^"]*/admin/flowdrop/workflows/wf_deprecated/editor\?mode=test">Open in the editor</a>#',
      $content,
    );
  }

  /**
   * Without Test mode the notice stays and the button opens the plain editor.
   */
  public function testDeprecationNoticeWithTestModeSwitchedOff(): void {
    $this->config('flowdrop_ui_components.settings')->set('test_mode_enabled', FALSE)->save();
    $this->setCurrentUser($this->createUser(['edit flowdrop_workflow', 'view any flowdrop_session']));
    $workflow = $this->stateGraphWorkflow('wf_deprecated_off', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow);
    $this->requestSessionPage($workflow, $session);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();

    $this->assertStringContainsString('The standalone Playground is deprecated and will be removed in FlowDrop 3.0.', $content);
    $this->assertStringNotContainsString('Test mode', $content);
    $this->assertMatchesRegularExpression('#href="[^"]*/admin/flowdrop/workflows/wf_deprecated_off/editor">Open in the editor</a>#', $content);
  }

  /**
   * A user who may not open the editor gets the notice without a button.
   */
  public function testDeprecationNoticeWithoutEditorAccessHasNoButton(): void {
    $this->setCurrentUser($this->owner);
    $workflow = $this->stateGraphWorkflow('wf_deprecated_ro', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow);
    $this->requestSessionPage($workflow, $session);

    $content = (string) $this->controller->sessionPage($workflow, $session)->getContent();

    $this->assertStringContainsString('data-flowdrop-playground-deprecation', $content);
    $this->assertStringNotContainsString('Open in the editor', $content);
  }

  /**
   * The title combines the workflow label and the session's display label.
   */
  public function testSessionPageTitleCombinesWorkflowAndSession(): void {
    $workflow = $this->stateGraphWorkflow('wf_title', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow, ['name' => 'My chat']);

    $title = $this->controller->sessionPageTitle($workflow, $session);

    $this->assertSame($workflow->label() . ' - ' . $session->getDisplayLabel(), $title);
  }

  // -------------------------------------------------------------------
  // sessionsListTitle().
  // -------------------------------------------------------------------

  /**
   * The list title names the workflow.
   */
  public function testSessionsListTitleNamesTheWorkflow(): void {
    $workflow = $this->stateGraphWorkflow('wf_list_title', [$this->loggerNode('sink', 'x')], []);

    $title = $this->controller->sessionsListTitle($workflow);

    $this->assertSame('Playground Sessions - ' . $workflow->label(), $title);
  }

  // -------------------------------------------------------------------
  // sessionsList().
  // -------------------------------------------------------------------

  /**
   * Pushes a request for the workflow's sessions page onto the stack.
   *
   * The list's filter form submits back to the current route, so the request
   * needs one.
   */
  private function requestSessionsPage(WorkflowDefinitionInterface $workflow): void {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName('flowdrop_playground.workflow.sessions');
    $request = Request::create('/admin/flowdrop/workflows/' . $workflow->id() . '/session');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'flowdrop_playground.workflow.sessions');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request->attributes->set('_raw_variables', new InputBag(['flowdrop_workflow' => $workflow->id()]));
    // The form builder reads the session for the CSRF token.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Pushes the request of a session page, so its navbar links can be built.
   *
   * A user who may follow the navbar's task links makes the local task
   * manager build them, which takes the current route's parameters.
   */
  private function requestSessionPage(WorkflowDefinitionInterface $workflow, FlowDropSessionInterface $session): void {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName('flowdrop_playground.workflow.session.page');
    $request = Request::create('/admin/flowdrop/workflows/' . $workflow->id() . '/session/' . $session->id());
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'flowdrop_playground.workflow.session.page');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request->attributes->set('_raw_variables', new InputBag([
      'flowdrop_workflow' => $workflow->id(),
      'flowdrop_session' => $session->id(),
    ]));
    // Kernel tear-down reads the session of the request on top of the stack.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Builds the sessions page for a workflow and returns its table.
   *
   * @return array<string, mixed>
   *   The page's render array.
   */
  private function sessionsPage(FlowDropWorkflow $workflow): array {
    $this->requestSessionsPage($workflow);
    return $this->controller->sessionsList($workflow);
  }

  /**
   * Casts a render-array title to a string.
   */
  private function stringValue(mixed $value): string {
    $this->assertTrue(is_string($value) || $value instanceof \Stringable);
    return (string) $value;
  }

  /**
   * Returns the table of a sessions page.
   *
   * @param array<string, mixed> $build
   *   The page's render array.
   *
   * @return array<string, mixed>
   *   The table render array.
   */
  private function tableOf(array $build): array {
    $table = $build['table'];
    $this->assertIsArray($table);
    /** @var array<string, mixed> $table */
    return $table;
  }

  /**
   * With no sessions, the table renders the documented empty state.
   */
  public function testSessionsListEmptyState(): void {
    $workflow = $this->stateGraphWorkflow('wf_empty', [$this->loggerNode('sink', 'x')], []);

    $build = $this->sessionsPage($workflow);

    $table = $this->tableOf($build);
    $this->assertSame([], $table['#rows']);
    $empty = $table['#empty'];
    $this->assertInstanceOf(\Stringable::class, $empty);
    $this->assertSame('No sessions yet for this workflow.', (string) $empty);
    $cache = $build['#cache'];
    $this->assertIsArray($cache);
    $this->assertIsArray($cache['tags']);
    $this->assertContains('flowdrop_session_list', $cache['tags']);
    $this->assertIsArray($cache['contexts']);
    $this->assertContains('user', $cache['contexts']);
  }

  /**
   * The scoped header drops the Workflow column the route already fixes.
   */
  public function testSessionsListHeaderHasNoWorkflowColumn(): void {
    $workflow = $this->stateGraphWorkflow('wf_header', [$this->loggerNode('sink', 'x')], []);

    $table = $this->tableOf($this->sessionsPage($workflow));

    $header = $table['#header'];
    $this->assertIsArray($header);
    $this->assertSame(['name', 'status', 'owner', 'created', 'changed', 'operations'], array_keys($header));
  }

  /**
   * The workflow filter is hidden, the other filters stay.
   */
  public function testSessionsListHidesWorkflowFilter(): void {
    $workflow = $this->stateGraphWorkflow('wf_filter', [$this->loggerNode('sink', 'x')], []);

    $build = $this->sessionsPage($workflow);

    $filterForm = $build['filter_form'];
    $this->assertIsArray($filterForm);
    $json = json_encode($filterForm, JSON_PARTIAL_OUTPUT_ON_ERROR);
    $this->assertIsString($json);
    $this->assertStringContainsString('"status"', $json);
    $this->assertStringNotContainsString('"workflow"', $json);
  }

  /**
   * Each session becomes a row linking to its session page, with owner name.
   */
  public function testSessionsListRowsCarryNameLinkAndOwner(): void {
    // The link needs access() to resolve TRUE against the acting user.
    $this->setCurrentUser($this->owner);
    $workflow = $this->stateGraphWorkflow('wf_rows', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow, ['name' => 'Row session', 'status' => SessionStatus::Completed->value]);

    $table = $this->tableOf($this->sessionsPage($workflow));

    $rows = $table['#rows'];
    $this->assertIsArray($rows);
    $this->assertCount(1, $rows);
    // Rows are keyed by entity id.
    $row = $rows[$session->id()];
    $this->assertIsArray($row);
    $this->assertArrayNotHasKey('workflow', $row);
    $this->assertSame($this->owner->getDisplayName(), $row['owner']);

    // Access is allowed for the owner, so the name is a link to the
    // canonical session page, not a plain label and not the Playground.
    $nameCell = $row['name'];
    $this->assertIsArray($nameCell);
    $link = $nameCell['data'];
    $this->assertIsArray($link);
    $this->assertSame($session->getDisplayLabel(), $this->stringValue($link['#title']));
    $url = $link['#url'];
    $this->assertInstanceOf(Url::class, $url);
    $this->assertSame('entity.flowdrop_session.canonical', $url->getRouteName());
    $this->assertEquals(['flowdrop_session' => $session->id()], $url->getRouteParameters());
  }

  /**
   * The name still links to the session page when the workflow is gone.
   *
   * The session page does not depend on the workflow, so a deleted workflow
   * leaves the link in place.
   */
  public function testSessionsListRowNameStillLinksWhenWorkflowIsGone(): void {
    $workflow = $this->stateGraphWorkflow('wf_no_access', [$this->loggerNode('sink', 'x')], []);
    $session = $this->createSession($workflow);
    $this->setCurrentUser($this->createUser(['view any flowdrop_session']));
    $workflow->delete();

    $table = $this->tableOf($this->sessionsPage($workflow));

    $rows = $table['#rows'];
    $this->assertIsArray($rows);
    $firstRow = $rows[$session->id()];
    $this->assertIsArray($firstRow);
    $nameCell = $firstRow['name'];
    $this->assertIsArray($nameCell);
    $link = $nameCell['data'];
    $this->assertIsArray($link);
    $url = $link['#url'];
    $this->assertInstanceOf(Url::class, $url);
    $this->assertSame('entity.flowdrop_session.canonical', $url->getRouteName());
  }

  /**
   * Only the workflow's own sessions are listed, however many there are.
   */
  public function testSessionsListScopedToWorkflowAndNotCapped(): void {
    $workflow = $this->stateGraphWorkflow('wf_multi', [$this->loggerNode('sink', 'x')], []);
    $other = $this->stateGraphWorkflow('wf_other', [$this->loggerNode('sink', 'x')], []);
    $this->createSession($workflow, ['name' => 'First']);
    $this->createSession($workflow, ['name' => 'Second']);
    $this->createSession($other, ['name' => 'Elsewhere']);
    $this->setCurrentUser($this->createUser(['view any flowdrop_session']));

    $table = $this->tableOf($this->sessionsPage($workflow));

    $rows = $table['#rows'];
    $this->assertIsArray($rows);
    $this->assertCount(2, $rows);
  }

}
