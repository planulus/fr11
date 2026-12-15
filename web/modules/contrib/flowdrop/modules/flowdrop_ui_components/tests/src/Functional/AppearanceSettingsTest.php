<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Functional;

use Drupal\Core\Url;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Appearance group of the UI settings form and the editor page.
 *
 * The Theme select and the Branding fields save to their own config keys; the
 * editor page carries the theme in `defaults.ui.theme` (the select wins over
 * the JSON) and `branding` in data-ui-config, and attaches the Inter font
 * library.
 *
 * @group flowdrop_ui_components
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class AppearanceSettingsTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_workflow', 'flowdrop_ui_components'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The id of the workflow whose editor page is inspected.
   */
  private const WORKFLOW_ID = 'appearance_settings_test';

  /**
   * The settings config name.
   */
  private const CONFIG = 'flowdrop_ui_components.settings';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $workflow = \Drupal::entityTypeManager()->getStorage('flowdrop_workflow')->create([
      'id' => self::WORKFLOW_ID,
      'label' => 'Appearance settings test',
    ]);
    \assert($workflow instanceof FlowDropWorkflow);
    $workflow->save();
    $this->drupalLogin($this->drupalCreateUser([
      'administer flowdrop',
      'edit flowdrop_workflow',
    ]));
  }

  /**
   * The form saves the theme and the branding, and refuses unsafe URLs.
   */
  public function testFormSavesThemeAndBranding(): void {
    $this->drupalGet(Url::fromRoute('flowdrop_ui_components.settings'));
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->fieldValueEquals('theme', '');
    $assert->optionExists('theme', 'graphite');
    $assert->fieldValueEquals('branding[name]', '');

    $this->submitForm([
      'theme' => 'graphite',
      'branding[logo]' => 'javascript:alert(1)',
      'branding[name]' => 'Acme Studio',
      'branding[link]' => '',
    ], 'Save configuration');
    $assert->pageTextContains('Enter a path starting with a single');
    $this->assertSame('', $this->config(self::CONFIG)->get('theme'), 'Nothing saved on a validation error.');

    $this->submitForm([
      'theme' => 'graphite',
      'branding[logo]' => '/core/misc/druplicon.png',
      'branding[name]' => 'Acme Studio',
      'branding[link]' => 'https://acme.example/',
    ], 'Save configuration');
    $this->assertSame('graphite', $this->config(self::CONFIG)->get('theme'));
    $this->assertSame([
      'logo' => '/core/misc/druplicon.png',
      'name' => 'Acme Studio',
      'link' => 'https://acme.example/',
    ], $this->config(self::CONFIG)->get('branding'));
  }

  /**
   * The editor page carries the theme and branding, and attaches the font.
   */
  public function testEditorPageCarriesThemeAndBranding(): void {
    $url = Url::fromRoute('flowdrop.workflow.editor', ['flowdrop_workflow' => self::WORKFLOW_ID]);

    $this->drupalGet($url);
    $config = $this->uiConfig();
    $this->assertArrayNotHasKey('branding', $config, 'No branding when nothing is configured.');
    $this->assertArrayNotHasKey('theme', $this->uiDefaults(), 'The editor decides its theme by default.');
    $this->assertSession()->responseContains('fonts/inter.css');

    // The select wins over a ui.theme in the JSON.
    $this->config(self::CONFIG)
      ->set('default_settings', (string) json_encode(['ui' => ['theme' => 'minimal', 'compactMode' => TRUE]]))
      ->set('theme', 'graphite')
      ->set('branding', ['logo' => '/core/misc/druplicon.png', 'name' => 'Acme Studio', 'link' => ''])
      ->save();
    $this->drupalGet($url);
    $config = $this->uiConfig();
    $this->assertSame(['theme' => 'graphite', 'compactMode' => TRUE], $this->uiDefaults());
    $this->assertSame(['logo' => '/core/misc/druplicon.png', 'name' => 'Acme Studio'], $config['branding']);
  }

  /**
   * The `ui` category of the defaults carried by the editor page.
   *
   * @return array<mixed>
   *   The `ui` defaults, empty when the page carries none.
   */
  private function uiDefaults(): array {
    $defaults = $this->uiConfig()['defaults'] ?? [];
    $this->assertIsArray($defaults);
    $ui = $defaults['ui'] ?? [];
    $this->assertIsArray($ui);
    return $ui;
  }

  /**
   * The decoded data-ui-config attribute of the editor container.
   *
   * @return array<string, mixed>
   *   The decoded attribute.
   */
  private function uiConfig(): array {
    $element = $this->getSession()->getPage()->find('css', '[data-ui-config]');
    $this->assertNotNull($element, 'The editor container carries data-ui-config');
    $decoded = json_decode((string) $element->getAttribute('data-ui-config'), TRUE);
    $this->assertIsArray($decoded);
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

}
