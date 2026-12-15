<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ui_components\Render;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Template\Attribute;

/**
 * Renders a FlowDrop app as a bare, theme-free full-page document.
 *
 * The standard page pipeline renders inside the admin theme's `.page-wrapper`,
 * where admin-theme CSS bleeds into the Svelte app (e.g. Claro's
 * `body .page-wrapper :focus { outline: none }` resets, which strip FlowDrop's
 * focus rings). Delivering the app as its own document — with only the app's
 * own libraries attached and no `.page-wrapper` ancestor — gives it the same
 * clean CSS environment as the standalone library demo.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class BarePageRenderer {

  /**
   * Minimal HTML document hosting an immersive FlowDrop app.
   *
   * Loads only the libraries bubbled by the rendered content, never the admin
   * theme. The placeholder tokens are replaced by
   * \Drupal\Core\Render\HtmlResponseAttachmentsProcessor.
   *
   * The charset, viewport and favicon are deliberately NOT written here: they
   * are attached as `html_head` items in render(). Core replaces the head
   * placeholder only when `html_head` is non-empty, and a leaked
   * `<head-placeholder>` tag is an unknown element that ends `<head>` early —
   * the browser then parses every stylesheet into `<body>`, after the skin
   * `<style>` the FlowDrop library appends to `document.head`, so no UI theme
   * (Drafter, Minimal, custom skins) could ever win the cascade.
   */
  private const HTML = <<<'HTML'
  <!DOCTYPE html>
  <html{{ html_attributes }}>
  <head>
    <head-placeholder token="HEAD-HERE-PLEASE">
    <title>{{ title }}</title>
    <style>
      /* No admin theme/normalize is loaded here, so neutralize the UA body
         margin that would otherwise push the 100vh app down and produce a
         scrollbar. The app manages its own internal scrolling. */
      html, body { margin: 0; padding: 0; height: 100%; }
      body { overflow: hidden; }
    </style>
    <css-placeholder token="CSS-HERE-PLEASE">
    <js-placeholder token="JS-HERE-PLEASE">
  </head>
  <body{{ body_attributes }}>
    {{ content }}
    <js-bottom-placeholder token="JS-BOTTOM-HERE-PLEASE">
  </body>
  </html>
  HTML;

  public function __construct(
    private readonly RendererInterface $renderer,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ExtensionPathResolver $extensionPathResolver,
    private readonly ?ClassResolverInterface $classResolver = NULL,
  ) {}

  /**
   * Wraps a render array in a bare, theme-free HTML page.
   *
   * @param array<string, mixed> $content
   *   The app render array. Its bubbled libraries are carried onto the
   *   response so any auto-attached (e.g. SDC) JS/CSS still load.
   * @param string $title
   *   The page title (site name is appended automatically).
   *
   * @return \Drupal\Core\Render\HtmlResponse
   *   The standalone page.
   */
  public function render(array $content, string $title): HtmlResponse {
    // Render the content, capturing the assets and cache metadata it bubbles
    // (including any SDC component's auto-generated JS/CSS library).
    $context = new RenderContext();
    $rendered = $this->renderer->executeInRenderContext(
      $context,
      fn () => $this->renderer->render($content),
    );
    $markup = is_scalar($rendered) || $rendered instanceof \Stringable
      ? (string) $rendered
      : '';
    $popped = $context->isEmpty() ? NULL : $context->pop();
    $bubbleable = $popped instanceof BubbleableMetadata
      ? $popped
      : new BubbleableMetadata();
    $this->attachHostColorScheme($bubbleable);

    $language = $this->languageManager->getCurrentLanguage();
    $site_name = $this->configFactory->get('system.site')->get('name');
    $site_name = is_string($site_name) ? $site_name : '';
    $base_path = base_path();
    $favicon = (is_string($base_path) ? $base_path : '/')
      . $this->extensionPathResolver->getPath('module', 'flowdrop_ui_components')
      . '/assets/flowdrop-logo.svg';

    $page = [
      '#type' => 'inline_template',
      '#template' => self::HTML,
      '#context' => [
        'html_attributes' => new Attribute([
          'lang' => $language->getId(),
          'dir' => $language->getDirection(),
        ]),
        'body_attributes' => new Attribute([
          'class' => ['fd-fullscreen-page'],
        ]),
        'title' => $site_name ? "$title | $site_name" : $title,
        'content' => Markup::create($markup),
      ],
    ];

    $response = new HtmlResponse((string) $this->renderer->renderInIsolation($page));

    // Carry the app's libraries onto the response. The placeholder tokens are
    // replaced by the HtmlResponse attachments processor.
    $attachments = $bubbleable->getAttachments();
    // The page's own head tags ride along as html_head so the head placeholder
    // is always replaced (core skips it when html_head is empty) and any
    // html_head a component bubbles still lands inside <head>. The charset
    // carries core's own weight so it stays the first child of <head>.
    $html_head = $attachments['html_head'] ?? [];
    $html_head = is_array($html_head) ? $html_head : [];
    $html_head[] = [
      [
        '#tag' => 'meta',
        '#attributes' => ['charset' => 'utf-8'],
        '#weight' => -1000,
      ],
      'flowdrop_ui_components_charset',
    ];
    $html_head[] = [
      [
        '#tag' => 'meta',
        '#attributes' => [
          'name' => 'viewport',
          'content' => 'width=device-width, initial-scale=1.0, user-scalable=no',
        ],
      ],
      'flowdrop_ui_components_viewport',
    ];
    $html_head[] = [
      [
        '#tag' => 'link',
        '#attributes' => [
          'rel' => 'icon',
          'type' => 'image/svg+xml',
          'href' => $favicon,
        ],
      ],
      'flowdrop_ui_components_favicon',
    ];
    $attachments['html_head'] = $html_head;
    $attachments['html_response_attachment_placeholders'] = [
      'head' => '<head-placeholder token="HEAD-HERE-PLEASE">',
      'styles' => '<css-placeholder token="CSS-HERE-PLEASE">',
      'scripts' => '<js-placeholder token="JS-HERE-PLEASE">',
      'scripts_bottom' => '<js-bottom-placeholder token="JS-BOTTOM-HERE-PLEASE">',
    ];
    $response->setAttachments($attachments);
    $response->addCacheableDependency($bubbleable);
    $response->addCacheableDependency($this->configFactory->get('system.site'));

    return $response;
  }

  /**
   * Hands the admin theme's colour scheme to the editor.
   *
   * A bare page skips the admin theme's page attachments, so Gin never
   * publishes `drupalSettings.gin.darkmode` here. The editor follows that
   * value when its colour scheme is "Match Drupal", so publish it the way
   * Gin does: '0' light, '1' dark, 'auto' system. GinSettings resolves the
   * per-user override. Without Gin as the admin theme nothing is attached
   * and the editor treats the host as light.
   */
  private function attachHostColorScheme(BubbleableMetadata $bubbleable): void {
    $bubbleable->addCacheTags(['config:system.theme']);
    $gin_settings_class = 'Drupal\\gin\\GinSettings';
    if ($this->classResolver === NULL
      || $this->configFactory->get('system.theme')->get('admin') !== 'gin'
      || !class_exists($gin_settings_class)) {
      return;
    }
    $settings = $this->classResolver->getInstanceFromDefinition($gin_settings_class);
    $get = [$settings, 'get'];
    $value = is_callable($get) ? $get('enable_darkmode') : NULL;
    $bubbleable->addCacheTags(['config:gin.settings']);
    // Gin users may override the setting for themselves.
    $bubbleable->addCacheContexts(['user']);
    $bubbleable->addAttachments([
      'drupalSettings' => [
        'gin' => ['darkmode' => is_scalar($value) ? (string) $value : '0'],
      ],
    ]);
  }

}
