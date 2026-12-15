<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Functional;

use Drupal\Core\Url;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the WebMCP switches: settings form, editor page and cacheability.
 *
 * The editor page must carry the site's WebMCP policy in `data-ui-config`,
 * attach the bridge widget library only when the bridge is on, and declare the
 * settings config as a cache dependency so flipping a switch takes effect
 * without a cache rebuild.
 *
 * @group flowdrop_ui_components
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class WebmcpSettingsTest extends BrowserTestBase {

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
  private const WORKFLOW_ID = 'webmcp_settings_test';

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
      'label' => 'WebMCP settings test',
    ]);
    \assert($workflow instanceof FlowDropWorkflow);
    $workflow->save();
    $this->drupalLogin($this->drupalCreateUser([
      'administer flowdrop',
      'edit flowdrop_workflow',
    ]));
  }

  /**
   * The shipped defaults are tools on, bridge off; the form saves both.
   */
  public function testFormSavesSwitches(): void {
    $this->assertTrue($this->config(self::CONFIG)->get('webmcp_tools'));
    $this->assertFalse($this->config(self::CONFIG)->get('webmcp_bridge'));

    $this->drupalGet(Url::fromRoute('flowdrop_ui_components.settings'));
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->checkboxChecked('webmcp_tools');
    $assert->checkboxNotChecked('webmcp_bridge');

    $this->submitForm(['webmcp_tools' => TRUE, 'webmcp_bridge' => TRUE], 'Save configuration');
    $this->assertTrue($this->config(self::CONFIG)->get('webmcp_bridge'));

    // Unchecking the tools switches the bridge off as well: without tools
    // there is nothing to relay.
    $this->submitForm(['webmcp_tools' => FALSE, 'webmcp_bridge' => TRUE], 'Save configuration');
    $this->assertFalse($this->config(self::CONFIG)->get('webmcp_tools'));
    $this->assertFalse($this->config(self::CONFIG)->get('webmcp_bridge'));
  }

  /**
   * The editor page follows the settings and is invalidated by them.
   */
  public function testEditorPageFollowsSettings(): void {
    $url = Url::fromRoute('flowdrop.workflow.editor', ['flowdrop_workflow' => self::WORKFLOW_ID]);
    $bridge_script = 'lib/webmcp-bridge/webmcp.js';

    // Defaults: tools on, bridge off, no widget script.
    $this->drupalGet($url);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $this->assertUiConfigWebmcp(TRUE, FALSE);
    $assert->responseNotContains($bridge_script);
    $this->assertCacheTag('config:' . self::CONFIG);

    // Bridge on: the widget arrives through the library system, versioned.
    // The path and `?v=` assertions rely on JS aggregation being off, which
    // the testing profile guarantees; they would not hold under aggregation.
    $this->config(self::CONFIG)->set('webmcp_bridge', TRUE)->save();
    $this->drupalGet($url);
    $this->assertUiConfigWebmcp(TRUE, TRUE);
    $assert->responseContains($bridge_script);
    $assert->responseMatches('@lib/webmcp-bridge/webmcp\.js\?v=@');

    // Tools off silences everything, including a bridge left switched on.
    $this->config(self::CONFIG)->set('webmcp_tools', FALSE)->save();
    $this->drupalGet($url);
    $this->assertUiConfigWebmcp(FALSE, FALSE);
    $assert->responseNotContains($bridge_script);
  }

  /**
   * Asserts the `webmcp` block of the editor's data-ui-config attribute.
   */
  private function assertUiConfigWebmcp(bool $tools, bool $bridge): void {
    $element = $this->getSession()->getPage()->find('css', '[data-ui-config]');
    $this->assertNotNull($element, 'The editor container carries data-ui-config');
    $decoded = json_decode((string) $element->getAttribute('data-ui-config'), TRUE);
    $this->assertIsArray($decoded);
    $this->assertSame(['tools' => $tools, 'bridge' => $bridge], $decoded['webmcp']);
  }

  /**
   * Asserts the current response bubbled the given cache tag.
   */
  private function assertCacheTag(string $tag): void {
    $header = $this->getSession()->getResponseHeader('X-Drupal-Cache-Tags');
    $this->assertNotNull($header, 'The response exposes its cache tags (debug cacheability headers are on in tests)');
    $this->assertContains($tag, explode(' ', $header));
  }

}
