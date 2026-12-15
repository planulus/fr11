<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The data-inspector component's server render, which is its no-JS fallback.
 *
 * Rendering goes through the SDC machinery, so the props schema is validated
 * under assertions as well.
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class DataInspectorRenderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_ui_components',
  ];

  /**
   * The pretty JSON is in a <pre>, once, and only the default tab is shown.
   */
  public function testPanelsHoldPrettyJson(): void {
    $json = "{\n    \"a\": 1,\n    \"b\": [\n        2\n    ]\n}";
    $html = $this->renderInspector([
      'tabs' => [
        ['id' => 'one', 'label' => 'One', 'json' => $json],
        ['id' => 'two', 'label' => 'Two', 'json' => '{"x": true}', 'note' => 'A note'],
      ],
      'default_tab' => 'two',
      'timezone' => 'Europe/Berlin',
    ]);

    $this->assertStringContainsString('<code data-fd-json>' . htmlspecialchars($json, ENT_QUOTES) . '</code>', $html);
    $this->assertSame(1, substr_count($html, '&quot;a&quot;: 1'), 'The data is embedded once.');
    $this->assertStringContainsString('data-timezone="Europe/Berlin"', $html);
    // The server marks the default tab and nothing else: every panel shows,
    // and the tab roles come with the script.
    $this->assertSame(1, substr_count($html, 'data-fd-default'));
    $this->assertMatchesRegularExpression('/data-fd-panel="two"[^>]*data-fd-default/s', $html);
    $this->assertDoesNotMatchRegularExpression('/data-fd-panel="one"[^>]*data-fd-default/s', $html);
    $this->assertDoesNotMatchRegularExpression('/\shidden[\s>]/', $html);
    foreach (['role="tab"', 'role="tabpanel"', 'aria-selected', 'tabindex'] as $attribute) {
      $this->assertStringNotContainsString($attribute, $html, $attribute);
    }
    $this->assertStringContainsString('<h3 class="fd-inspector__panel-title">One</h3>', $html);
    $this->assertStringContainsString('aria-label="Data"', $html);
    $this->assertStringContainsString('A note', $html);
    $this->assertStringNotContainsString('data-hints', $html);
  }

  /**
   * Data, labels and hints are escaped, never printed raw.
   */
  public function testMarkupInDataIsEscaped(): void {
    $html = $this->renderInspector([
      'tabs' => [
        ['id' => 'x', 'label' => '<b>Tab</b>', 'json' => '{"k": "<script>alert(1)</script>"}', 'note' => '<i>n</i>'],
      ],
      'hints' => ['k' => ['label' => '<img src=x onerror=alert(1)>', 'url' => '/admin/flowdrop/jobs/1']],
    ]);

    $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    $this->assertStringNotContainsString('<b>Tab</b>', $html);
    $this->assertStringNotContainsString('<i>n</i>', $html);
    $this->assertStringNotContainsString('<img src=x', $html);
    $this->assertStringContainsString('data-hints="', $html);
  }

  /**
   * An empty list or object shows the tab's empty text.
   */
  public function testEmptyDataShowsEmptyText(): void {
    $html = $this->renderInspector([
      'tabs' => [
        ['id' => 'a', 'label' => 'A', 'json' => '[]', 'empty_text' => 'This job received no input.'],
        ['id' => 'b', 'label' => 'B', 'json' => '{}'],
        ['id' => 'c', 'label' => 'C', 'json' => '{"full": 1}', 'empty_text' => 'Never shown'],
      ],
    ]);

    $this->assertStringContainsString('This job received no input.', $html);
    $this->assertStringContainsString('Nothing stored.', $html, 'A tab with no empty_text gets the default.');
    // A tab with data keeps its empty text only as the attribute the script
    // reads, not as a visible paragraph.
    $this->assertSame(1, substr_count($html, 'Never shown'));
    $this->assertSame(2, substr_count($html, 'data-fd-empty>'));
  }

  /**
   * A null value is as empty as an empty list or object.
   */
  public function testNullIsEmpty(): void {
    $html = $this->renderInspector([
      'tabs' => [['id' => 'a', 'label' => 'A', 'json' => 'null', 'empty_text' => 'Nothing here.']],
    ]);
    $this->assertSame(1, substr_count($html, 'data-fd-empty>'));
  }

  /**
   * A crumb's label is its title, for when the trail truncates it.
   */
  public function testCrumbsCarryTheirLabelAsTitle(): void {
    $build = [
      '#type' => 'component',
      '#component' => 'flowdrop_ui_components:lineage-trail',
      '#props' => [
        'crumbs' => [
          ['label' => 'A long workflow name', 'url' => '/x'],
          ['label' => 'Plain crumb'],
        ],
      ],
    ];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('title="A long workflow name"', $html);
    $this->assertStringContainsString('title="Plain crumb"', $html);
  }

  /**
   * Renders the component and returns its markup.
   *
   * @param array<string, mixed> $props
   *   The component props.
   *
   * @return string
   *   The markup.
   */
  private function renderInspector(array $props): string {
    $build = [
      '#type' => 'component',
      '#component' => 'flowdrop_ui_components:data-inspector',
      '#props' => $props,
    ];
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

}
