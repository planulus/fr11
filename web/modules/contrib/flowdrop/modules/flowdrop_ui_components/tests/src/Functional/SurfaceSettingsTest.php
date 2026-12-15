<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Functional;

use Drupal\Core\Url;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the editor surface switches: settings form and editor page.
 *
 * The editor page must carry the site's console / AI Assistant policy in
 * `data-ui-config`, and its `data-endpoint-config` must omit the chat
 * endpoint group without flowdrop_chat — the editor hides the AI Assistant on
 * the absence of that group whatever the switch says. The group's content
 * with the module present is pinned by FlowDropEndpointConfigServiceTest:
 * flowdrop_chat depends on the separate flowdrop_ai_provider project, which
 * a Functional test cannot install on drupal.org CI.
 *
 * @group flowdrop_ui_components
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class SurfaceSettingsTest extends BrowserTestBase {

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
  private const WORKFLOW_ID = 'surface_settings_test';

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
      'label' => 'Surface settings test',
    ]);
    \assert($workflow instanceof FlowDropWorkflow);
    $workflow->save();
    $this->drupalLogin($this->drupalCreateUser([
      'administer flowdrop',
      'edit flowdrop_workflow',
    ]));
  }

  /**
   * The shipped defaults are console off, assistant on; the form saves both.
   */
  public function testFormSavesSwitches(): void {
    $this->assertFalse($this->config(self::CONFIG)->get('console_enabled'));
    $this->assertTrue($this->config(self::CONFIG)->get('assistant_enabled'));
    $this->assertTrue($this->config(self::CONFIG)->get('test_mode_enabled'));

    $this->drupalGet(Url::fromRoute('flowdrop_ui_components.settings'));
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->checkboxNotChecked('console_enabled');
    $assert->checkboxChecked('assistant_enabled');
    $assert->checkboxChecked('test_mode_enabled');
    // Without flowdrop_chat the form says so next to the assistant switch.
    $assert->pageTextContains('which is not installed');

    $this->submitForm(['console_enabled' => TRUE, 'assistant_enabled' => FALSE, 'test_mode_enabled' => FALSE], 'Save configuration');
    $this->assertTrue($this->config(self::CONFIG)->get('console_enabled'));
    $this->assertFalse($this->config(self::CONFIG)->get('assistant_enabled'));
    $this->assertFalse($this->config(self::CONFIG)->get('test_mode_enabled'));
  }

  /**
   * The editor opens in Test mode from the query, where the site offers it.
   *
   * The editor container carries `data-editor-mode` for editor.js, which
   * passes it to the library as the `editorMode` mount option.
   */
  public function testEditorOpensInTestModeFromTheQuery(): void {
    // A fresh Url per request: drupalGet() writes its options into the object.
    $url = static fn (array $query = []): Url => Url::fromRoute('flowdrop.workflow.editor', ['flowdrop_workflow' => self::WORKFLOW_ID], ['query' => $query]);
    $session = $this->getSession();

    $this->drupalGet($url());
    $container = $session->getPage()->find('css', '[data-flowdrop-editor]');
    $this->assertNotNull($container);
    $this->assertFalse($container->hasAttribute('data-editor-mode'), 'Edit mode by default.');

    $this->drupalGet($url(['mode' => 'test']));
    $container = $session->getPage()->find('css', '[data-flowdrop-editor]');
    $this->assertNotNull($container);
    $this->assertSame('test', $container->getAttribute('data-editor-mode'));

    $this->drupalGet($url(['mode' => 'nonsense']));
    $container = $session->getPage()->find('css', '[data-flowdrop-editor]');
    $this->assertNotNull($container);
    $this->assertFalse($container->hasAttribute('data-editor-mode'), 'Only `test` is a mode to open in.');

    // Switched off: the editor stays in Edit mode, and says so in its config.
    $this->config(self::CONFIG)->set('test_mode_enabled', FALSE)->save();
    $this->drupalGet($url(['mode' => 'test']));
    $container = $session->getPage()->find('css', '[data-flowdrop-editor]');
    $this->assertNotNull($container);
    $this->assertFalse($container->hasAttribute('data-editor-mode'));
    $surfaces = $this->uiConfig()['surfaces'];
    $this->assertIsArray($surfaces);
    $this->assertFalse($surfaces['testMode']);
  }

  /**
   * The editor page follows the settings and omits chat without the module.
   */
  public function testEditorPageFollowsSettings(): void {
    $url = Url::fromRoute('flowdrop.workflow.editor', ['flowdrop_workflow' => self::WORKFLOW_ID]);

    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame(['console' => FALSE, 'assistant' => TRUE, 'testMode' => TRUE], $this->uiConfig()['surfaces']);
    $this->assertArrayNotHasKey('chat', $this->endpointGroups(), 'No chat endpoint group without flowdrop_chat');

    $this->config(self::CONFIG)->set('console_enabled', TRUE)->set('assistant_enabled', FALSE)->save();
    $this->drupalGet($url);
    $this->assertSame(['console' => TRUE, 'assistant' => FALSE, 'testMode' => TRUE], $this->uiConfig()['surfaces']);
  }

  /**
   * The decoded data-ui-config attribute of the editor container.
   *
   * @return array<string, mixed>
   *   The decoded attribute.
   */
  private function uiConfig(): array {
    return $this->decodedAttribute('data-ui-config');
  }

  /**
   * The `endpoints` groups of the editor's data-endpoint-config attribute.
   *
   * @return array<string, mixed>
   *   The endpoint groups keyed by name.
   */
  private function endpointGroups(): array {
    $groups = $this->decodedAttribute('data-endpoint-config')['endpoints'] ?? NULL;
    $this->assertIsArray($groups);
    /** @var array<string, mixed> $groups */
    return $groups;
  }

  /**
   * Decodes a JSON data attribute of the editor container.
   *
   * @return array<string, mixed>
   *   The decoded attribute.
   */
  private function decodedAttribute(string $name): array {
    $element = $this->getSession()->getPage()->find('css', "[$name]");
    $this->assertNotNull($element, "The editor container carries $name");
    $decoded = json_decode((string) $element->getAttribute($name), TRUE);
    $this->assertIsArray($decoded);
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

}
