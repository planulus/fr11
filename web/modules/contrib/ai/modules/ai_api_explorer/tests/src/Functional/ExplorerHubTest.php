<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the list of explorers.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ExplorerHubTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_api_explorer',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * Tests that the list needs the explorer permission.
   */
  public function testAccess(): void {
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'administer ai']));
    $this->drupalGet('admin/config/ai/explorers');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that explorers without a provider are listed, not hidden.
   */
  public function testWithoutProviders(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->elementExists('css', '[data-aie-hub] [data-aie-hub-search]');
    $session->elementExists('css', '[data-aie-hub-filter="all"][aria-pressed="true"]');
    $card = $session->elementExists('css', '.aie-hub__card[href$="/admin/config/ai/explorers/chat_generator"]');
    $this->assertStringContainsString('aie-hub__card--off', $card->getAttribute('class'));
    $this->assertStringContainsString('No provider yet', $card->getText());
    $this->assertSame('0', $card->getAttribute('data-ready'));
    $session->elementExists('css', '.aie-hub__card[href$="/tools_explorer"]');
    $session->elementTextContains('css', '.aie-hub__summary', 'need a provider');
    // Only users who may manage providers get the link.
    $session->linkNotExists('Manage providers');
  }

  /**
   * Tests that explorers name the providers behind them.
   */
  public function testWithProviders(): void {
    $this->container->get('module_installer')->install(['ai_test']);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'administer ai providers']));
    $this->drupalGet('admin/config/ai/explorers');
    $session = $this->assertSession();
    $card = $session->elementExists('css', '.aie-hub__card[href$="/chat_generator"]');
    $this->assertSame('1', $card->getAttribute('data-ready'));
    $this->assertStringContainsString('EchoAI', $card->getText());
    $this->assertStringContainsString('Chat', $session->elementExists('css', '.aie-hub__group[data-aie-hub-group="text"]')->getText());
    $session->linkExists('Manage providers');
  }

  /**
   * Tests that a provider that throws does not take the list down.
   */
  public function testBrokenProvider(): void {
    $this->container->get('module_installer')->install(['ai_test', 'ai_api_explorer_test', 'dblog']);
    \Drupal::state()->set('ai_api_explorer_test.broken', TRUE);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->elementTextContains('css', '.aie-notice', 'Broken test provider failed to load.');
    $session->elementTextContains('css', '.aie-notice', 'The broken test provider cannot reach its API.');
    // The other providers still count.
    $this->assertSame('1', $session->elementExists('css', '.aie-hub__card[href$="/chat_generator"]')->getAttribute('data-ready'));
    // The explorer that the broken provider could serve carries a warning.
    $session->elementTextContains('css', '.aie-hub__card[href$="/moderation_generator"] .aie-hub__warning', 'Broken test provider failed to load');
    // The failure is logged for site builders.
    $this->assertLogged('The @provider provider failed', 'Broken test provider');
  }

  /**
   * Tests that an explorer that fails to load is listed and logged.
   */
  public function testBrokenExplorer(): void {
    $this->container->get('module_installer')->install(['ai_api_explorer_test', 'dblog']);
    // The integer 1 that a drush state command stores breaks it at creation.
    \Drupal::state()->set('ai_api_explorer_test.broken_explorer', 1);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $card = $session->elementExists('css', 'div.aie-hub__card--broken[data-aie-hub-card]');
    $this->assertSame('0', $card->getAttribute('data-ready'));
    $this->assertStringContainsString('Broken test', $card->getText());
    $this->assertStringContainsString('Could not load', $card->getText());
    $this->assertStringContainsString('The broken test explorer misses a service.', $card->getText());
    $this->assertLogged('The @explorer explorer could not be loaded', 'broken_test_explorer');
    // The other explorers are still listed.
    $session->elementExists('css', '.aie-hub__card[href$="/styleguide_explorer"]');

    // A cache clear rebuilds the routes while the explorer is broken. The
    // site stays up, the other explorers keep their pages, and the broken
    // explorer's page denies access instead of failing.
    $this->container->get('router.builder')->rebuild();
    $this->drupalGet('admin/config/ai/explorers');
    $session->statusCodeEquals(200);
    $this->drupalGet('admin/config/ai/explorers/styleguide_explorer');
    $session->statusCodeEquals(200);
    $this->drupalGet('admin/config/ai/explorers/broken_test_explorer');
    $session->statusCodeEquals(403);

    // An explorer that loads but throws in its access check or while its
    // card is built is listed the same way.
    $broken = [
      'access' => 'The broken test explorer cannot check access.',
      'label' => 'The broken test explorer has no label.',
    ];
    foreach ($broken as $broken_at => $message) {
      \Drupal::state()->set('ai_api_explorer_test.broken_explorer', $broken_at);
      $this->drupalGet('admin/config/ai/explorers');
      $session->statusCodeEquals(200);
      $card = $session->elementExists('css', 'div.aie-hub__card--broken[data-aie-hub-card]');
      $this->assertStringContainsString($message, $card->getText());
      $session->elementExists('css', '.aie-hub__card[href$="/styleguide_explorer"]');
    }
    // The explorer's own page denies access when its access check throws.
    \Drupal::state()->set('ai_api_explorer_test.broken_explorer', 'access');
    $this->drupalGet('admin/config/ai/explorers/broken_test_explorer');
    $session->statusCodeEquals(403);
  }

  /**
   * Asserts that the explorer logged a message.
   *
   * @param string $message
   *   The start of the message, with placeholders.
   * @param string $value
   *   A placeholder value the message has.
   */
  private function assertLogged(string $message, string $value): void {
    $rows = \Drupal::database()->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'ai_api_explorer')
      ->execute()
      ->fetchAll();
    $found = array_filter($rows, fn ($row) => str_starts_with($row->message, $message) && in_array($value, unserialize($row->variables, ['allowed_classes' => FALSE]), TRUE));
    $this->assertNotEmpty($found, sprintf('"%s" is logged for %s.', $message, $value));
  }

}
