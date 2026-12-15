<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Controller;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityListBuilderInterface;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Url;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\FlowDropSessionListBuilder;
use Drupal\flowdrop_playground\Link\TestModeLink;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_session\Turn\TurnBindingResolverInterface;
use Drupal\flowdrop_workflow\Utility\WorkflowInterfaceProjection;
use Drupal\flowdrop_ui_components\Helper\UiConfigBuilder;
use Drupal\flowdrop_ui_components\Render\BarePageRenderer;
use Drupal\flowdrop_ui_components\Service\FlowDropEndpointConfigService;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\flowdrop_workflow\Service\NavbarMenuBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Controller for FlowDrop Playground UI pages.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class PlaygroundController extends ControllerBase {

  public function __construct(
    protected readonly FlowDropEndpointConfigService $endpointConfigService,
    protected readonly NavbarMenuBuilder $navbarMenuBuilder,
    protected readonly BarePageRenderer $barePageRenderer,
    protected readonly NodeMetadataResolver $metadataResolver,
    protected readonly TurnBindingResolverInterface $bindingResolver,
    protected readonly PlaygroundChatSettings $chatSettings,
    protected readonly TestModeLink $testModeLink,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flowdrop_ui_components.endpoint_config'),
      $container->get('flowdrop_workflow.navbar_menu_builder'),
      $container->get('flowdrop_ui_components.bare_page_renderer'),
      $container->get('flowdrop_node_type.metadata_resolver'),
      $container->get(TurnBindingResolverInterface::class),
      $container->get(PlaygroundChatSettings::class),
      $container->get(TestModeLink::class),
    );
  }

  /**
   * Lists sessions belonging to a workflow.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function sessionsList(FlowDropWorkflow $flowdrop_workflow): array {
    // A fresh instance: the shared one from getListBuilder() is cached for
    // the request and must not be scoped to this workflow.
    $definition = $this->entityTypeManager()->getDefinition('flowdrop_session');
    $list_builder = $this->entityTypeManager()->createHandlerInstance($definition->getListBuilderClass(), $definition);
    assert($list_builder instanceof EntityListBuilderInterface);
    if ($list_builder instanceof FlowDropSessionListBuilder) {
      // The workflow is upcast from the route, so it is saved and has an id.
      $list_builder->setContextWorkflowId((string) $flowdrop_workflow->id());
      $list_builder->setEmptyText($this->t('No sessions yet for this workflow.'));
    }
    /** @var array<string, mixed> $build */
    $build = $list_builder->render();

    $cacheability = CacheableMetadata::createFromRenderArray($build);
    $cacheability->addCacheTags(['flowdrop_session_list'])
      ->addCacheContexts(['user']);
    $cacheability->applyTo($build);
    /** @var array<string, mixed> $build */
    return $build;
  }

  /**
   * Title for the sessions list page.
   */
  public function sessionsListTitle(FlowDropWorkflow $flowdrop_workflow): string {
    return $this->t('Playground Sessions - @name', ['@name' => $flowdrop_workflow->label() ?? ''])->__toString();
  }

  /**
   * Renders the playground for a single session.
   *
   * Delivered as a bare, theme-free full-page document (see BarePageRenderer)
   * so the app runs in the same clean CSS environment as the standalone
   * library demo, without Drupal's admin chrome bleeding in.
   */
  public function sessionPage(
    FlowDropWorkflow $flowdrop_workflow,
    FlowDropSessionInterface $flowdrop_session,
  ): HtmlResponse {
    if ($flowdrop_session->getWorkflowId() !== $flowdrop_workflow->id()) {
      throw new NotFoundHttpException();
    }

    return $this->renderSessionPlayground($flowdrop_workflow, $flowdrop_session);
  }

  /**
   * Title for the single-session playground page.
   */
  public function sessionPageTitle(
    FlowDropWorkflow $flowdrop_workflow,
    FlowDropSessionInterface $flowdrop_session,
  ): string {
    return $this->t('@workflow - @session', [
      '@workflow' => $flowdrop_workflow->label() ?? '',
      '@session' => $flowdrop_session->getDisplayLabel(),
    ])->__toString();
  }

  /**
   * Renders the SDC playground component pinned to a single session.
   */
  protected function renderSessionPlayground(
    FlowDropWorkflow $flowdrop_workflow,
    FlowDropSessionInterface $flowdrop_session,
  ): HtmlResponse {
    $workflow_data = [
      'id' => $flowdrop_workflow->id(),
      'label' => $flowdrop_workflow->label(),
      'description' => $flowdrop_workflow->getDescription(),
      // Enrich on read: stored nodes carry only the slim node-type anchor, so
      // re-inject the derived metadata the playground graph needs to render.
      'nodes' => $this->metadataResolver->enrichNodes($flowdrop_workflow->getNodes()),
      'edges' => $flowdrop_workflow->getEdges(),
      'metadata' => $flowdrop_workflow->getMetadata(),
      'created' => $flowdrop_workflow->getCreated(),
      'changed' => $flowdrop_workflow->getChanged(),
    ];
    // The interface decides the input mode (a `message` turn port → chat
    // box, other inputs → form, none → Run), so the page carries it, as the
    // workflow API does; absent when the workflow declares no ports.
    $interface = WorkflowInterfaceProjection::fromWorkflow($flowdrop_workflow);
    if ($interface !== NULL) {
      $workflow_data['interface'] = $interface;
    }
    // The workflow's Playground settings and the binding in effect, as the
    // editor and the API carry them (see PlaygroundWorkflowSubscriber).
    $workflow_data['playground'] = $this->chatSettings->payload($flowdrop_workflow);

    $url_options = [
      'absolute' => TRUE,
      'language' => $this->languageManager()->getCurrentLanguage(),
    ];
    $site_url = Url::fromRoute('<front>', [], $url_options)->toString();
    $endpoint_config = $this->endpointConfigService->generateAbsoluteEndpointConfig($site_url);

    // Pin the playground's "list sessions" call to exactly this session.
    //
    // The Svelte app calls `listSessions(workflowId)` on mount to populate the
    // in-app session switcher in ControlPanel. On a per-session URL that
    // switcher must not let the user jump to a sibling session, so we narrow
    // the listSessions endpoint with an `?ids=` filter that returns only the
    // current session.
    //
    // Override the single key, never the whole group: the JS library merges
    // endpoint groups one level deep, so restating the group here would drop
    // every key it did not list. FlowDropEndpointConfigService owns the
    // complete group, and keys added there must keep flowing through.
    $endpoint_config['endpoints']['playground']['listSessions'] =
      '/workflows/{id}/playground/sessions?ids=' . $flowdrop_session->id();

    // Back URL lands on the workflow's sessions list — its natural parent now
    // that each session has its own URL.
    $back_url = Url::fromRoute('flowdrop_playground.workflow.sessions', [
      'flowdrop_workflow' => $flowdrop_workflow->id(),
    ])->toString();

    // Pull tabs from the sessions list route so the navbar inside the bare
    // page shows the same Editor / Playground / Pipelines tab tree the user
    // sees on the surrounding admin pages. Actions are scoped to the single
    // session route — that's how "Back to sessions" surfaces here without
    // appearing on the list itself.
    $navbar_tasks = $this->navbarMenuBuilder->localTasks('flowdrop_playground.workflow.sessions');
    $navbar_actions = $this->navbarMenuBuilder->localActions('flowdrop_playground.workflow.session.page');

    // The chat binding decides whether a turn takes a message, the same rule
    // the session applies to its turns. A workflow nobody set a chat up for
    // shows no chat box (its form inputs still work). Auto-run never starts
    // a chat: such a workflow waits for the person.
    $takes_message = $this->bindingResolver->resolve($flowdrop_session, $flowdrop_workflow)->hasMessage();
    $config = $this->config("flowdrop_playground.settings");
    // Match the shipped default: rendering a page must not start a run.
    $auto_run_enabled = $config->get("auto_run") ?? FALSE;
    $auto_run = $auto_run_enabled && !$takes_message;

    $ui_settings = $this->config('flowdrop_ui_components.settings');
    $ui_config = UiConfigBuilder::fromConfig($ui_settings);

    $props = [
      'workflow' => $workflow_data,
      'endpoint_config' => $endpoint_config,
      'container_id' => 'flowdrop-playground-' . $flowdrop_workflow->id(),
      'mode' => 'standalone',
      'height' => '100vh',
      'width' => '100vw',
      'back_url' => $back_url,
      'navbar_tasks' => $navbar_tasks,
      'navbar_actions' => $navbar_actions,
      'workflow_name' => $flowdrop_workflow->label(),
      'show_navbar' => TRUE,
      'navbar_title' => $flowdrop_session->getDisplayLabel(),
      'show_chat_input' => $takes_message,
      'show_run_button' => TRUE,
      'auto_run' => $auto_run,
      'ui_config' => $ui_config,
      'initial_session_id' => $flowdrop_session->uuid(),
      // Per-session URL: keep the session label visible (the chip), but lock
      // the user to this session — no create button, no list of siblings in
      // the popover. Pairs with the `?ids=` endpoint override above so even
      // the underlying data never reaches the browser.
      'show_session_header' => TRUE,
      'show_new_session_button' => FALSE,
      'show_session_list' => FALSE,
      'deprecation' => $this->deprecationNotice($flowdrop_workflow),
    ];

    $content = [
      '#type' => 'component',
      '#component' => 'flowdrop_ui_components:playground',
      '#props' => $props,
      '#attached' => [
        'library' => [
          'flowdrop_playground/playground',
        ],
      ],
      '#cache' => [
        'contexts' => ['route', 'user.permissions'],
        'tags' => Cache::mergeTags($flowdrop_session->getCacheTags(), $ui_settings->getCacheTags()),
      ],
    ];

    return $this->barePageRenderer->render($content, (string) $flowdrop_workflow->label());
  }

  /**
   * The deprecation notice of the standalone Playground page.
   *
   * The page stays until 3.0 (shared links, sessions that did not start in the
   * editor), but Test mode in the editor replaces it. The button opens the
   * workflow there; without access to the editor the notice has no button.
   * The session is not passed on yet: Test mode runs the workflow's own test
   * session.
   *
   * @return array{message: string, action_label?: string, action_url?: string}
   *   The `deprecation` prop of the playground component.
   */
  protected function deprecationNotice(FlowDropWorkflow $flowdrop_workflow): array {
    $offered = $this->testModeLink->isOffered();
    $notice = [
      'message' => (string) ($offered
        ? $this->t("The standalone Playground is deprecated; test workflows in the editor's Test mode.")
        : $this->t('The standalone Playground is deprecated and will be removed in FlowDrop 3.0.')),
    ];
    $url = $this->testModeLink->openInEditor((string) $flowdrop_workflow->id());
    if ($url !== NULL) {
      $notice['action_label'] = (string) $this->t('Open in the editor');
      $notice['action_url'] = $url->toString();
    }
    return $notice;
  }

}
