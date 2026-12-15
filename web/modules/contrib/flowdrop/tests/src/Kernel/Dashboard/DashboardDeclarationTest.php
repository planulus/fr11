<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Dashboard;

use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\Yaml\Yaml;

/**
 * Guards the dashboard declarations against silent loss.
 *
 * The dashboard is assembled from YAML spread across every module that ships a
 * FlowDrop feature, so a typo in a section ID or an icon name costs a card and
 * raises no error anywhere. Nothing else in the suite would notice. This test
 * reads the declarations directly — no module installation, no database — and
 * asserts they refer only to things that exist.
 *
 * @group flowdrop
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardCardInterface
 */
class DashboardDeclarationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * The absolute path to the FlowDrop module.
   */
  private string $modulePath;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->modulePath = dirname(__DIR__, 4);
  }

  /**
   * Every card names a section that some module declares.
   */
  public function testCardsReferenceDeclaredSections(): void {
    $sections = array_keys($this->layout()['sections']);
    $this->assertNotEmpty($sections, 'The base module declares sections.');

    foreach ($this->cards() as $file => $cards) {
      foreach ($cards as $cardId => $card) {
        foreach ($this->sectionIdsOf($card) as $sectionId) {
          $this->assertContains(
            $sectionId,
            $sections,
            sprintf('Card "%s" in %s names undeclared section "%s".', $cardId, $file, $sectionId),
          );
        }
      }
    }
  }

  /**
   * Every card belongs to at least one section.
   *
   * A card with no section is unreachable — it is declared, discovered, and
   * never rendered.
   */
  public function testEveryCardBelongsToSection(): void {
    foreach ($this->cards() as $file => $cards) {
      foreach ($cards as $cardId => $card) {
        $this->assertNotEmpty(
          $this->sectionIdsOf($card),
          sprintf('Card "%s" in %s belongs to no section.', $cardId, $file),
        );
      }
    }
  }

  /**
   * Every section is placed on a declared page.
   */
  public function testSectionsReferenceDeclaredPages(): void {
    $layout = $this->layout();
    $pages = array_keys($layout['pages']);

    foreach ($layout['sections'] as $sectionId => $section) {
      $page = is_string($section['page'] ?? NULL) ? $section['page'] : '';
      $this->assertContains(
        $page,
        $pages,
        sprintf('Section "%s" is placed on undeclared page "%s".', $sectionId, $page),
      );
    }
  }

  /**
   * Every icon a card names resolves to a file that exists.
   */
  public function testCardIconsResolveToFiles(): void {
    $parsed = Yaml::parseFile($this->modulePath . '/flowdrop.flowdrop_dashboard_icons.yml');
    $this->assertIsArray($parsed);

    $icons = [];
    foreach ($parsed as $name => $relativePath) {
      $this->assertIsString($relativePath, sprintf('Icon "%s" declares a path.', $name));
      $icons[(string) $name] = $relativePath;
      $this->assertFileExists(
        $this->modulePath . '/' . $relativePath,
        sprintf('Icon "%s" points at a missing file.', $name),
      );
    }

    foreach ($this->cards() as $file => $cards) {
      foreach ($cards as $cardId => $card) {
        if (!isset($card['icon'])) {
          continue;
        }
        $icon = $card['icon'];
        $this->assertIsString($icon);
        $this->assertArrayHasKey(
          $icon,
          $icons,
          sprintf('Card "%s" in %s names undeclared icon "%s".', $cardId, $file, $icon),
        );
      }
    }
  }

  /**
   * Every card class a declaration names exists and is a dashboard card.
   */
  public function testCardClassesExist(): void {
    foreach ($this->cards() as $file => $cards) {
      foreach ($cards as $cardId => $card) {
        if (!isset($card['class'])) {
          continue;
        }
        $class = $card['class'];
        $this->assertIsString($class);
        $this->assertTrue(
          class_exists($class),
          sprintf('Card "%s" in %s names missing class %s.', $cardId, $file, $class),
        );
        $this->assertTrue(
          is_subclass_of($class, 'Drupal\flowdrop\Dashboard\DashboardCardInterface'),
          sprintf('Card "%s" in %s names a class that is not a dashboard card.', $cardId, $file),
        );
      }
    }
  }

  /**
   * The cards that carried the dashboard before the refactor are still present.
   *
   * Phase 2 of the refactor moved twenty declarations out of the controller and
   * into the modules that own them. This pins the result so a later move cannot
   * quietly drop one.
   */
  public function testKnownCardsArePresent(): void {
    $declared = [];
    foreach ($this->cards() as $cards) {
      $declared = array_merge($declared, array_keys($cards));
    }

    $expected = [
      'flowdrop.configuration',
      'flowdrop.settings',
      'flowdrop.structure',
      'flowdrop.trusted_publishers',
      'flowdrop_interrupt.pending',
      'flowdrop_job.job_types',
      'flowdrop_job.jobs',
      'flowdrop_node_category.categories',
      'flowdrop_node_type.node_types',
      'flowdrop_pipeline.pipeline_types',
      'flowdrop_pipeline.pipelines',
      'flowdrop_playground.settings',
      'flowdrop_runtime.execute',
      'flowdrop_runtime.execute_pipeline',
      'flowdrop_runtime.secrets',
      'flowdrop_runtime.snapshots',
      'flowdrop_session.sessions',
      'flowdrop_trigger.settings',
      'flowdrop_trigger.triggers',
      'flowdrop_workflow.add',
      'flowdrop_workflow.workflows',
    ];

    sort($declared);
    $this->assertSame($expected, $declared);
  }

  /**
   * Returns the declared pages and sections.
   *
   * @return array{pages: array<string, array<string, mixed>>, sections: array<string, array<string, mixed>>}
   *   The layout.
   */
  private function layout(): array {
    $layout = Yaml::parseFile($this->modulePath . '/flowdrop.flowdrop_dashboard.yml');
    $this->assertIsArray($layout);

    return [
      'pages' => $this->declarationsIn($layout['pages'] ?? []),
      'sections' => $this->declarationsIn($layout['sections'] ?? []),
    ];
  }

  /**
   * Narrows a parsed YAML branch to declarations keyed by ID.
   *
   * @param mixed $value
   *   The parsed value.
   *
   * @return array<string, array<string, mixed>>
   *   The declarations.
   */
  private function declarationsIn(mixed $value): array {
    $this->assertIsArray($value);

    $declarations = [];
    foreach ($value as $id => $declaration) {
      $this->assertIsString($id);
      $this->assertIsArray($declaration);
      $members = [];
      foreach ($declaration as $key => $member) {
        $this->assertIsString($key);
        $members[$key] = $member;
      }
      $declarations[$id] = $members;
    }

    return $declarations;
  }

  /**
   * Returns every card declaration, keyed by the file that declares it.
   *
   * @return array<string, array<string, array<string, mixed>>>
   *   Card declarations.
   */
  private function cards(): array {
    $files = array_merge(
      glob($this->modulePath . '/*.flowdrop_dashboard_cards.yml') ?: [],
      glob($this->modulePath . '/modules/*/*.flowdrop_dashboard_cards.yml') ?: [],
    );
    $this->assertNotEmpty($files, 'Card declarations were found.');

    $cards = [];
    foreach ($files as $file) {
      $cards[basename($file)] = $this->declarationsIn(Yaml::parseFile($file) ?? []);
    }

    return $cards;
  }

  /**
   * Extracts the section IDs from a card declaration.
   *
   * Handles both the list and the mapping shape.
   *
   * @param array<string, mixed> $card
   *   The card declaration.
   *
   * @return list<string>
   *   The section IDs.
   */
  private function sectionIdsOf(array $card): array {
    $sections = $card['sections'] ?? [];
    if (!is_array($sections)) {
      return [];
    }

    $ids = [];
    foreach ($sections as $key => $value) {
      $id = is_int($key) ? $value : $key;
      if (is_string($id) && $id !== '') {
        $ids[] = $id;
      }
    }

    return $ids;
  }

}
