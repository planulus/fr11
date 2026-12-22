<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that explorers keep runs per user, and the history settings.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class RunHistoryTest extends BrowserTestBase {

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
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/run_history_test';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
  }

  /**
   * Tests that runs survive a reload, for their owner only.
   */
  public function testRunsAreKeptPerUser(): void {
    $owner = $this->drupalCreateUser(['access ai prompt']);
    $this->drupalLogin($owner);
    $this->drupalGet(self::PATH);
    $this->assertSession()->elementExists('css', '#run-history-results [data-aie-runs-empty]');
    $this->submitForm(['text' => 'hello'], 'Reverse');
    $this->assertSession()->elementTextContains('css', '#run-history-results .aie-run .aie-output', 'olleh');

    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->elementsCount('css', '#run-history-results .aie-run', 1);
    $session->elementTextContains('css', '#run-history-results .aie-run .aie-run__title', 'hello');
    $session->elementTextContains('css', '#run-history-results .aie-run .aie-run__meta', 'reverse');
    $session->elementTextContains('css', '#run-history-results .aie-chip', '1 run');
    $session->elementTextContains('css', '#run-history-results .aie-note', 'History is on: runs are saved until you clear them or they pass the limits in the history settings.');

    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $this->assertCount(1, $runs);
    $run = reset($runs);
    $this->assertInstanceOf(ExplorerRunInterface::class, $run);
    $this->assertSame((int) $owner->id(), (int) $run->getOwnerId());
    $this->assertSame('run_history_test', $run->getExplorer());
    $this->assertSame(ExplorerRunStatus::Success, $run->getStatus());
    $this->assertSame(['text' => 'hello', 'with_file' => FALSE], $run->getInput());
    $this->assertSame(['text' => 'olleh'], $run->getOutput());
    $this->assertNotNull($run->getDuration());

    // Another user does not see the run.
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->assertSession()->elementNotExists('css', '#run-history-results .aie-run');
  }

  /**
   * Tests that each run carries its own PHP, built from what was sent.
   */
  public function testRunCode(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['text' => "it's \\ \$x"], 'Reverse');
    $code = $this->assertSession()->elementExists('css', '#run-history-results .aie-run .aie-code__pre')->getText();
    $this->assertSame("\$reversed = strrev('it\\'s \\\\ \$x');", trim($code));
    $this->assertSession()->elementExists('css', '.aie-intro__actions button[data-aie-copy-latest]');
  }

  /**
   * Tests that a failed run shows its error and a retry button.
   */
  public function testFailedRun(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['text' => 'fail'], 'Reverse');
    $session = $this->assertSession();
    $session->elementExists('css', '#run-history-results .aie-run--error');
    $session->elementTextContains('css', '#run-history-results .aie-run-error code', 'Asked to fail.');
    $session->elementExists('css', '#run-history-results .aie-run-error button[data-aie-rerun]');
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $this->assertSame(ExplorerRunStatus::Error, reset($runs)->getStatus());
  }

  /**
   * Tests editing a run, deleting one run and clearing all of them.
   */
  public function testEditDeleteAndClear(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['text' => 'first'], 'Reverse');
    $this->submitForm(['text' => 'second'], 'Reverse');
    $this->drupalGet(self::PATH);
    $this->assertSession()->elementsCount('css', '#run-history-results .aie-run', 2);

    // Edit and run again fills the form with the run's input.
    $edit = $this->getSession()->getPage()->find('css', '#run-history-results .aie-run:last-child a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $this->assertSession()->fieldValueEquals('text', 'first');

    // Delete removes one run; without the token it is refused.
    $delete = $this->getSession()->getPage()->find('css', '#run-history-results .aie-run:first-child a[aria-label="Delete this run"]');
    $href = $delete->getAttribute('href');
    $this->drupalGet(preg_replace('/\?.*$/', '', $href));
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet($this->getAbsoluteUrl($href));
    $this->assertSession()->pageTextContains('The run was deleted.');
    $this->assertSession()->elementsCount('css', '#run-history-results .aie-run', 1);

    // Clear removes the rest.
    $this->submitForm([], 'Clear');
    $this->assertSession()->elementNotExists('css', '#run-history-results .aie-run');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests that another user cannot delete a run.
   */
  public function testDeleteAccess(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['text' => 'mine'], 'Reverse');
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $run = reset($runs);

    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/runs/' . $run->id() . '/delete', ['query' => ['token' => 'not-theirs']]);
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that nothing is stored while history is off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['text' => 'hello', 'with_file' => TRUE], 'Reverse');
    $session = $this->assertSession();
    $session->elementTextContains('css', '#run-history-results .aie-run .aie-output', 'olleh');
    $session->elementTextContains('css', '#run-history-results .aie-note', 'History is off');
    $session->elementNotExists('css', '#run-history-results a[aria-label="Delete this run"]');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());

    // The file of the run stays temporary, so cron removes it.
    $files = \Drupal::entityTypeManager()->getStorage('file')->loadMultiple();
    $this->assertCount(1, $files);
    $this->assertTrue(reset($files)->isTemporary());

    $this->drupalGet(self::PATH);
    $session->elementNotExists('css', '#run-history-results .aie-run');
  }

  /**
   * Tests that run files are private to the run's owner.
   */
  public function testRunFilesArePrivate(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['text' => 'secret', 'with_file' => TRUE], 'Reverse');
    $link = $this->assertSession()->elementExists('css', '#run-history-results a.run-file');
    $url = $link->getAttribute('href');
    $this->assertStringContainsString('/system/files/ai_api_explorer/', $url);
    $files = \Drupal::entityTypeManager()->getStorage('file')->loadMultiple();
    $this->assertTrue(reset($files)->isPermanent());

    $this->drupalGet($this->getAbsoluteUrl($url));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame('terces', $this->getSession()->getPage()->getContent());

    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet($this->getAbsoluteUrl($url));
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests the settings form and deleting all stored runs.
   */
  public function testSettings(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/settings');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet(self::PATH);
    $this->submitForm(['text' => 'one'], 'Reverse');

    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'administer ai api explorer']));
    $this->drupalGet('admin/config/ai/explorers/settings');
    $this->assertSession()->checkboxChecked('history[enabled]');
    $this->assertSession()->pageTextContains('There is 1 stored run.');
    $this->submitForm([
      'history[enabled]' => FALSE,
      'history[max_runs]' => 10,
      'history[max_age]' => 7,
    ], 'Save configuration');
    $config = $this->config('ai_api_explorer.settings');
    $this->assertFalse($config->get('history.enabled'));
    $this->assertSame(10, $config->get('history.max_runs'));
    $this->assertSame(7, $config->get('history.max_age'));

    $this->clickLink('Delete all stored runs');
    $this->assertSession()->pageTextContains('This deletes 1 run and its files, for every user.');
    $this->submitForm([], 'Delete all runs');
    $this->assertSession()->pageTextContains('Deleted 1 run.');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

}
