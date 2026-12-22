<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the page of an explorer without a provider.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class SetupNeededTest extends BrowserTestBase {

  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_api_explorer',
    'ai_api_explorer_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * Tests that a missing provider is explained instead of access denied.
   */
  public function testExplainsWhatToSetUp(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/rerank_generator');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->elementTextContains('css', '.aie-setup h2', 'Set up a provider for Rerank');
    // The explorer test module brings several test providers; none reranks.
    $session->pageTextContains('installed providers offer Rerank');
    $session->pageTextContains('Broken test provider');
    $session->elementsCount('css', '.aie-setup .aie-step', 3);
    $session->linkExists('See the providers');
    // The user may not administer providers, so those links are hidden.
    $session->linkNotExists('Open the providers');
    $session->linkByHrefExists('/admin/config/ai/explorers/embeddings_generator');
    $session->elementNotExists('css', '.aie-setup input[type="submit"]');
  }

  /**
   * Tests a provider that supports the operation but is not set up.
   */
  public function testProviderNotSetUp(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'administer ai providers']));
    $this->drupalGet('admin/config/ai/explorers/moderation_generator');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->pageTextContains('Broken test provider can do Moderation but is not set up yet.');
    $session->linkExists('Open the providers');
  }

  /**
   * Tests that a provider that throws shows the error, not a fatal error.
   */
  public function testBrokenProvider(): void {
    \Drupal::state()->set('ai_api_explorer_test.broken', TRUE);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/moderation_generator');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->elementTextContains('css', '.aie-notice--error', 'The broken test provider cannot reach its API.');
    $session->elementExists('css', '.aie-setup .aie-steps');
  }

  /**
   * Tests that the permission still decides access.
   */
  public function testPermission(): void {
    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
    $this->drupalGet('admin/config/ai/explorers/rerank_generator');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that the Tools explorer opens without a provider.
   *
   * It runs tools without a model, so there is nothing to set up.
   */
  public function testToolsExplorerNeedsNoProvider(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/tools_explorer');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->elementNotExists('css', '.aie-setup');
    $session->pageTextNotContains('Set up a provider');
  }

  /**
   * Tests an explorer that needs something other than a provider.
   */
  public function testExplorerWithoutOperationType(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/no_provider_test');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->elementTextContains('css', '.aie-setup h2', 'No provider test is not available on this site');
    $session->pageTextContains('does not run on an AI provider');
    $session->pageTextNotContains('Set up a provider');
    $session->elementNotExists('css', '.aie-setup .aie-step');
  }

  /**
   * Tests that a provider's error message is shown as text.
   */
  public function testBrokenProviderMessageIsText(): void {
    \Drupal::state()->set('ai_api_explorer_test.broken', TRUE);
    \Drupal::state()->set('ai_api_explorer_test.broken_message', static::xssText('Broken'));
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/moderation_generator');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertXssShownAsText('.aie-notice--error');
    $this->assertNoXss();
  }

}
