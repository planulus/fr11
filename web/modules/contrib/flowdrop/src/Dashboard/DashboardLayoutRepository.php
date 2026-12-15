<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Discovery\YamlDiscovery;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Discovers dashboard pages and sections from `MODULE.flowdrop_dashboard.yml`.
 *
 * Pages and sections are pure structure — a heading, a weight, a presentation —
 * so they are plain declarations rather than plugins. Both live in one file per
 * module under `pages:` and `sections:` keys, which keeps a module's dashboard
 * contribution readable in a single place.
 *
 * Definitions are altered through `hook_flowdrop_dashboard_layout_alter()`, the
 * escape hatch for distributions that want to reorder or drop sections without
 * patching the module that declared them.
 */
class DashboardLayoutRepository implements DashboardLayoutRepositoryInterface {

  use StringTranslationTrait;

  private const CACHE_ID = 'flowdrop_dashboard_layout';

  /**
   * Statically cached layout, or NULL before the first build.
   *
   * @var array{pages: array<string, \Drupal\flowdrop\Dashboard\DashboardPage>, sections: array<string, \Drupal\flowdrop\Dashboard\DashboardSection>}|null
   */
  private ?array $layout = NULL;

  /**
   * Constructs a DashboardLayoutRepository.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cacheBackend
   *   The cache backend for discovered declarations.
   * @param \Drupal\Core\StringTranslation\TranslationInterface $stringTranslation
   *   The string translation service.
   */
  public function __construct(
    protected readonly ModuleHandlerInterface $moduleHandler,
    protected readonly CacheBackendInterface $cacheBackend,
    TranslationInterface $stringTranslation,
  ) {
    $this->stringTranslation = $stringTranslation;
  }

  /**
   * {@inheritdoc}
   */
  public function getPages(): array {
    return $this->layout()['pages'];
  }

  /**
   * {@inheritdoc}
   */
  public function getPage(string $pageId): ?DashboardPage {
    return $this->layout()['pages'][$pageId] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getSectionsForPage(string $pageId): array {
    $sections = array_filter(
      $this->layout()['sections'],
      static fn (DashboardSection $section): bool => $section->page === $pageId,
    );

    uasort(
      $sections,
      static fn (DashboardSection $a, DashboardSection $b): int => $a->weight <=> $b->weight,
    );

    return $sections;
  }

  /**
   * Returns the discovered, altered layout.
   *
   * @return array{pages: array<string, \Drupal\flowdrop\Dashboard\DashboardPage>, sections: array<string, \Drupal\flowdrop\Dashboard\DashboardSection>}
   *   The layout.
   */
  private function layout(): array {
    if ($this->layout !== NULL) {
      return $this->layout;
    }

    $cached = $this->cacheBackend->get(self::CACHE_ID);
    if ($cached !== FALSE && is_array($cached->data)) {
      /** @var array{pages: array<string, \Drupal\flowdrop\Dashboard\DashboardPage>, sections: array<string, \Drupal\flowdrop\Dashboard\DashboardSection>} $data */
      $data = $cached->data;
      $this->layout = $data;

      return $this->layout;
    }

    $this->layout = $this->discover();
    $this->cacheBackend->set(
      self::CACHE_ID,
      $this->layout,
      CacheBackendInterface::CACHE_PERMANENT,
      ['flowdrop_dashboard_cards'],
    );

    return $this->layout;
  }

  /**
   * Discovers and alters declarations from every enabled module.
   *
   * @return array{pages: array<string, \Drupal\flowdrop\Dashboard\DashboardPage>, sections: array<string, \Drupal\flowdrop\Dashboard\DashboardSection>}
   *   The layout.
   */
  private function discover(): array {
    $discovery = new YamlDiscovery('flowdrop_dashboard', $this->moduleHandler->getModuleDirectories());

    $pageDeclarations = [];
    $sectionDeclarations = [];
    foreach ($discovery->findAll() as $provider => $data) {
      $parsed = $this->asDeclarationSet($data);
      foreach ($this->declarationsOf($parsed, 'pages') as $id => $declaration) {
        $pageDeclarations[$id] = $declaration + ['provider' => (string) $provider];
      }
      foreach ($this->declarationsOf($parsed, 'sections') as $id => $declaration) {
        $sectionDeclarations[$id] = $declaration + ['provider' => (string) $provider];
      }
    }

    $layout = ['pages' => $pageDeclarations, 'sections' => $sectionDeclarations];
    $this->moduleHandler->alter('flowdrop_dashboard_layout', $layout);
    $layout = $this->asDeclarationSet($layout);

    $pages = [];
    foreach ($this->declarationsOf($layout, 'pages') as $id => $declaration) {
      $pages[$id] = DashboardPage::fromDeclaration(
        $id,
        $this->translated($declaration),
        $this->providerOf($declaration),
      );
    }

    $sections = [];
    foreach ($this->declarationsOf($layout, 'sections') as $id => $declaration) {
      $sections[$id] = DashboardSection::fromDeclaration(
        $id,
        $this->translated($declaration),
        $this->providerOf($declaration),
      );
    }

    return ['pages' => $pages, 'sections' => $sections];
  }

  /**
   * Narrows a parsed YAML document to a keyed array.
   *
   * @param mixed $data
   *   The parsed value.
   *
   * @return array<string, mixed>
   *   The keyed array, empty when the value is not one.
   */
  private function asDeclarationSet(mixed $data): array {
    if (!is_array($data)) {
      return [];
    }

    $result = [];
    foreach ($data as $key => $value) {
      if (is_string($key)) {
        $result[$key] = $value;
      }
    }

    return $result;
  }

  /**
   * Reads the provider out of a declaration.
   *
   * @param array<string, mixed> $declaration
   *   The declaration.
   *
   * @return string
   *   The declaring module, or an empty string.
   */
  private function providerOf(array $declaration): string {
    $provider = $declaration['provider'] ?? '';

    return is_string($provider) ? $provider : '';
  }

  /**
   * Extracts the well-formed declarations under a top-level key.
   *
   * @param array<string, mixed> $data
   *   The parsed data.
   * @param string $key
   *   The top-level key, `pages` or `sections`.
   *
   * @return array<string, array<string, mixed>>
   *   Declarations keyed by ID.
   */
  private function declarationsOf(array $data, string $key): array {
    $declarations = $data[$key] ?? [];
    if (!is_array($declarations)) {
      return [];
    }

    $result = [];
    foreach ($declarations as $id => $declaration) {
      if (is_string($id) && is_array($declaration)) {
        /** @var array<string, mixed> $declaration */
        $result[$id] = $declaration;
      }
    }

    return $result;
  }

  /**
   * Wraps the translatable members of a declaration.
   *
   * Titles and descriptions come from YAML written by module authors, not
   * from user input, so marking them translatable here is safe.
   *
   * @param array<string, mixed> $declaration
   *   The declaration.
   *
   * @return array<string, mixed>
   *   The declaration with translatable members wrapped.
   */
  private function translated(array $declaration): array {
    foreach (['title', 'description'] as $property) {
      $value = $declaration[$property] ?? NULL;
      if (is_string($value) && $value !== '') {
        // Constructed rather than passed through t(): the string is a variable
        // here, so the literal-string sniff cannot see that it came from a
        // module's own YAML. This mirrors how core's plugin YamlDiscovery marks
        // declared titles translatable.
        $context = $declaration[$property . '_context'] ?? NULL;
        $options = is_string($context) && $context !== '' ? ['context' => $context] : [];
        // phpcs:disable Drupal.Semantics.FunctionT.NotLiteralString
        $declaration[$property] = new TranslatableMarkup(
          $value,
          [],
          $options,
          $this->getStringTranslation(),
        );
        // phpcs:enable Drupal.Semantics.FunctionT.NotLiteralString
      }
    }

    return $declaration;
  }

}
