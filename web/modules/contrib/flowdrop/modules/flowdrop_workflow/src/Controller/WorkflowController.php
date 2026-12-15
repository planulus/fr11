<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Controller;

use Drupal\flowdrop_workflow\Event\WorkflowPayloadEvent;
use Drupal\flowdrop_workflow\WorkflowAffordances;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Url;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Utility\WorkflowInterfaceProjection;
use Drupal\flowdrop_ui_components\Helper\EditorMode;
use Drupal\flowdrop_ui_components\Helper\UiConfigBuilder;
use Drupal\flowdrop_ui_components\Render\BarePageRenderer;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Returns responses for flowdrop routes.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class WorkflowController extends ControllerBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The FlowDrop endpoint config service.
   *
   * @var \Drupal\flowdrop_ui_components\Service\FlowDropEndpointConfigService
   */
  protected $endpointConfigService;

  /**
   * The navbar menu builder.
   *
   * @var \Drupal\flowdrop_workflow\Service\NavbarMenuBuilder
   */
  protected $navbarMenuBuilder;

  /**
   * The bare full-page renderer.
   *
   * @var \Drupal\flowdrop_ui_components\Render\BarePageRenderer
   */
  protected BarePageRenderer $barePageRenderer;

  /**
   * The node metadata resolver.
   *
   * @var \Drupal\flowdrop_node_type\Service\NodeMetadataResolver
   */
  protected NodeMetadataResolver $metadataResolver;

  /**
   * The event dispatcher.
   */
  protected EventDispatcherInterface $eventDispatcher;

  /**
   * The request stack.
   */
  protected RequestStack $requestStack;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = new static();
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->endpointConfigService = $container->get('flowdrop_ui_components.endpoint_config');
    $instance->navbarMenuBuilder = $container->get('flowdrop_workflow.navbar_menu_builder');
    $instance->barePageRenderer = $container->get('flowdrop_ui_components.bare_page_renderer');
    $instance->metadataResolver = $container->get('flowdrop_node_type.metadata_resolver');
    $instance->eventDispatcher = $container->get('event_dispatcher');
    $instance->requestStack = $container->get('request_stack');
    return $instance;
  }

  /**
   * Opens a specific workflow entity in the FlowDrop editor.
   *
   * Uses the flowdrop_ui_components:editor SDC component to render the
   * workflow editor interface.
   *
   * @param \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $flowdrop_workflow
   *   The flowdrop workflow entity to open.
   *
   * @return \Drupal\Core\Render\HtmlResponse
   *   A bare, theme-free HTML page hosting the editor.
   */
  public function openWorkflowEntity(FlowDropWorkflow $flowdrop_workflow): HtmlResponse {
    // Prepare workflow data for the frontend.
    $workflow_data = [
      'id' => $flowdrop_workflow->id(),
      'label' => $flowdrop_workflow->label(),
      'description' => $flowdrop_workflow->getDescription(),
      // Enrich on read: stored nodes carry only the slim node-type anchor, so
      // re-inject the derived metadata (ports, configSchema, visual type) the
      // editor needs to render. Mirrors the API/form/export read paths.
      'nodes' => $this->metadataResolver->enrichNodes($flowdrop_workflow->getNodes()),
      'edges' => $flowdrop_workflow->getEdges(),
      'metadata' => $flowdrop_workflow->getMetadata(),
      'created' => $flowdrop_workflow->getCreated(),
      'changed' => $flowdrop_workflow->getChanged(),
      // Same two keys the JSON API read publishes: the loaded revision stamp
      // the editor sends back on save (a stale write is refused with
      // CONFLICT), and what this user may do, so the browser-agent tools can
      // preempt a save or run the server would refuse.
      'revision' => (string) $flowdrop_workflow->getChanged(),
      'can' => WorkflowAffordances::forUser($this->currentUser()),
    ];

    // The declared public contract, projected the same way the API read
    // surfaces do (shared derivation — see WorkflowInterfaceProjection).
    // Absent key = the workflow declares no interface.
    $interface = WorkflowInterfaceProjection::fromWorkflow($flowdrop_workflow);
    if ($interface !== NULL) {
      $workflow_data['interface'] = $interface;
    }

    // Keys other modules publish (flowdrop_playground adds `playground`).
    $payload_event = new WorkflowPayloadEvent($flowdrop_workflow);
    $this->eventDispatcher->dispatch($payload_event);
    $workflow_data = $payload_event->applyTo($workflow_data);

    // Build the API base URL for endpoint configuration.
    $url_options = [
      'absolute' => TRUE,
      'language' => $this->languageManager()->getCurrentLanguage(),
    ];
    $site_url = Url::fromRoute('<front>', [], $url_options)->toString();

    // Generate endpoint configuration.
    $endpoint_config = $this->endpointConfigService->generateAbsoluteEndpointConfig($site_url);

    // Build navbar items from this page's local tasks (Playground and any
    // contrib-provided tabs) and local actions (Back and any contrib links).
    // The "Edit Settings" tab is excluded here: inside the editor the
    // canvas's own workflow-settings surface (settings + interface tabs) is
    // the authoring path, and the SDC adds a navbar action that opens it.
    // The Drupal form stays reachable as a tab on the Drupal-theme pages and
    // from the collection's operations.
    $navbar_tasks = $this->navbarMenuBuilder->localTasks(
      'flowdrop.workflow.editor',
      ['flowdrop.workflow.edit.tab'],
    );
    $navbar_actions = $this->navbarMenuBuilder->localActions('flowdrop.workflow.editor');

    // Global UI configuration shared with the playground SDC, assembled into
    // the data-ui-config wire shape by UiConfigBuilder (see its docblock).
    $ui_settings = $this->config('flowdrop_ui_components.settings');
    $ui_config = UiConfigBuilder::fromConfig($ui_settings);
    // `?mode=test` opens the editor in Test mode, when the site offers it.
    $editor_mode = EditorMode::resolve(
      $ui_settings,
      $this->requestStack->getCurrentRequest()?->query->get(EditorMode::QUERY_KEY),
    );
    $libraries = ['flowdrop_workflow/editor'];
    // The desktop WebMCP bridge widget is attached through the library system
    // (versioned URL, aggregatable) only when the site enabled it.
    if (UiConfigBuilder::webmcpBridgeEnabled($ui_settings)) {
      $libraries[] = 'flowdrop_ui_components/webmcp-bridge';
    }

    $props = [
      'workflow' => $workflow_data,
      'endpoint_config' => $endpoint_config,
      'editor_id' => 'flowdrop-editor-' . $flowdrop_workflow->id(),
      'height' => '100%',
      'width' => '100%',
      'show_navbar' => TRUE,
      'navbar_title' => $flowdrop_workflow->label(),
      'navbar_tasks' => $navbar_tasks,
      'navbar_actions' => $navbar_actions,
      'show_save_button' => TRUE,
      'enable_keyboard_shortcuts' => TRUE,
      'ui_config' => $ui_config,
    ];
    // Absent, not NULL, for the default mode: the prop is a string.
    if ($editor_mode !== NULL) {
      $props['editor_mode'] = $editor_mode;
    }

    // Render using the SDC editor component.
    $content = [
      '#type' => 'component',
      '#component' => 'flowdrop_ui_components:editor',
      '#props' => $props,
      '#attached' => [
        'library' => $libraries,
      ],
      // Navbar tasks vary by route and the user's access to each tab; the UI
      // config and the attached libraries follow the UI settings config; the
      // opening mode follows the `mode` query parameter.
      '#cache' => [
        'contexts' => ['route', 'user.permissions', 'url.query_args:' . EditorMode::QUERY_KEY],
        'tags' => $ui_settings->getCacheTags(),
      ],
    ];

    return $this->barePageRenderer->render($content, (string) $flowdrop_workflow->label());
  }

}
