<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_chatbot\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the toolbar chatbot gate honours placement, access and cache tags.
 *
 * The toolbar button, toolbar libraries and the early state-restoration
 * script must only be delivered when an accessible chatbot block is
 * configured with the toolbar placement, and the decision must be cached
 * with metadata that invalidates when the block configuration changes.
 *
 * @group ai_chatbot
 */
#[RunTestsInSeparateProcesses]
#[Group('ai_chatbot')]
class ToolbarChatbotGateTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'block',
    'toolbar',
    'dynamic_page_cache',
    'ai',
    'ai_test',
    'ai_assistant_api',
    'ai_chatbot',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A user allowed to use the chat API and see the toolbar.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $chatUser;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Drupal 12 removed the Toolbar module from core. It is a contrib project
    // now, so skip when it is not in the codebase.
    if (!class_exists('Drupal\\toolbar\\Element\\Toolbar')) {
      $this->markTestSkipped('This test needs the Toolbar module.');
    }
    parent::setUp();

    // A working assistant: an explicit provider/model pair means
    // AiAssistantApiRunner::isSetup() passes without any live provider call,
    // and the authenticated role satisfies its role-based access check.
    $this->container->get('entity_type.manager')
      ->getStorage('ai_assistant')
      ->create([
        'id' => 'test_assistant',
        'label' => 'Test assistant',
        'description' => 'Assistant for the toolbar gate test.',
        'allow_history' => 'session',
        'system_role' => 'You are a test assistant.',
        'preprompt_instructions' => '',
        'assistant_message' => '',
        'error_message' => 'Something went wrong.',
        'llm_provider' => 'echoai',
        'llm_model' => 'default',
        'llm_configuration' => [],
        'specific_error_messages' => [],
        'roles' => ['authenticated' => 'authenticated'],
      ])
      ->save();

    $this->chatUser = $this->drupalCreateUser([
      'access deepchat api',
      'access toolbar',
    ]);
  }

  /**
   * Tests delivery follows the block placement, including on config change.
   */
  public function testToolbarDeliveryFollowsBlockPlacement(): void {
    $block = $this->drupalPlaceBlock('ai_deepchat_block', [
      'region' => 'content',
      'label' => 'Toolbar gate test chatbot',
      'ai_assistant' => 'test_assistant',
      'placement' => 'toolbar',
    ]);

    // With a toolbar-placed accessible block, the early script, the toolbar
    // library and the toolbar button are all delivered.
    $this->drupalLogin($this->chatUser);
    $this->drupalGet('<front>');
    $this->assertToolbarDelivered();

    // Check delivery stays consistent on a repeated request before changing
    // the block configuration. The chatbot block makes this page uncacheable.
    $this->drupalGet('<front>');
    $this->assertToolbarDelivered();

    // Move the block away from the toolbar placement.
    $block->set('settings', ['placement' => 'bottom_right'] + $block->get('settings'))->save();

    // Toolbar-specific delivery must stop after the configuration changes.
    $this->drupalGet('<front>');
    $this->assertToolbarNotDelivered();

    // Moving it back restores delivery.
    $block->set('settings', ['placement' => 'toolbar'] + $block->get('settings'))->save();
    $this->drupalGet('<front>');
    $this->assertToolbarDelivered();
  }

  /**
   * Tests a disabled block stops toolbar delivery.
   */
  public function testDisabledBlockStopsDelivery(): void {
    $block = $this->drupalPlaceBlock('ai_deepchat_block', [
      'region' => 'content',
      'ai_assistant' => 'test_assistant',
      'placement' => 'toolbar',
    ]);

    $this->drupalLogin($this->chatUser);
    $this->drupalGet('<front>');
    $this->assertToolbarDelivered();

    // Check a repeated request before disabling the block.
    $this->drupalGet('<front>');
    $this->assertToolbarDelivered();

    $block->disable()->save();
    $this->drupalGet('<front>');
    $this->assertToolbarNotDelivered();
  }

  /**
   * Tests users without the chat permission get no toolbar assets.
   */
  public function testNoPermissionNoDelivery(): void {
    $this->drupalPlaceBlock('ai_deepchat_block', [
      'region' => 'content',
      'ai_assistant' => 'test_assistant',
      'placement' => 'toolbar',
    ]);

    $viewer = $this->drupalCreateUser(['access toolbar']);
    $this->drupalLogin($viewer);
    $this->drupalGet('<front>');
    $this->assertToolbarNotDelivered();
  }

  /**
   * Tests a block whose assistant is missing does not deliver toolbar assets.
   */
  public function testInaccessibleBlockStopsDelivery(): void {
    $this->drupalPlaceBlock('ai_deepchat_block', [
      'region' => 'content',
      'ai_assistant' => '',
      'placement' => 'toolbar',
    ]);

    $this->drupalLogin($this->chatUser);
    $this->drupalGet('<front>');
    $this->assertToolbarNotDelivered();
  }

  /**
   * Asserts both toolbar scripts and the button are delivered.
   */
  private function assertToolbarDelivered(): void {
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $early_script = 'head script[src*="js/toolbar-chatbot-early.js"]';
    $assert->elementsCount('css', $early_script, 1);
    $assert->elementExists('css', 'script[src*="js/toolbar-chatbot.js"]');
    $assert->elementExists('css', 'button.button--ai-chatbot');
    $this->assertSame($this->defaultTheme, $this->getDrupalSettings()['theme']);
  }

  /**
   * Asserts the early toolbar script and button are not delivered.
   */
  private function assertToolbarNotDelivered(): void {
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->elementNotExists('css', 'script[src*="js/toolbar-chatbot-early.js"]');
    $assert->elementNotExists('css', 'button.button--ai-chatbot');
    $this->assertSame($this->defaultTheme, $this->getDrupalSettings()['theme']);
  }

}
