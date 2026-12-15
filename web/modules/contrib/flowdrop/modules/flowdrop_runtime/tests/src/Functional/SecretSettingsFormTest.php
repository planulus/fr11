<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Functional;

use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\key\Entity\Key;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the FlowDrop secrets admin screen.
 *
 * Covers the two jobs it does — allowlisting existing keys, and registering an
 * environment-backed one — plus the property that matters most: the screen
 * never offers a way to type a secret value into Drupal, and flags keys whose
 * provider stores the value where an export would carry it.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class SecretSettingsFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_runtime', 'key'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser(['administer flowdrop']));
  }

  /**
   * The secrets settings URL.
   */
  private function url(): string {
    return Url::fromRoute('flowdrop.config.secrets')->toString();
  }

  /**
   * Creates a key using the given provider.
   *
   * @param string $id
   *   The key id.
   * @param string $provider
   *   The key provider plugin id.
   * @param array<string, mixed> $settings
   *   Provider settings.
   */
  private function createKey(string $id, string $provider, array $settings): void {
    Key::create([
      'id' => $id,
      'label' => ucfirst($id) . ' key',
      'key_type' => 'authentication',
      'key_provider' => $provider,
      'key_provider_settings' => $settings,
      'key_input' => 'none',
    ])->save();
  }

  /**
   * The screen is reachable from the FlowDrop configuration listing.
   *
   * That listing is a hand-built grid, so a new page is invisible until it is
   * registered there — being routed under /admin/flowdrop/config is not enough.
   */
  public function testLinkedFromConfigurationOverview(): void {
    $this->drupalGet('/admin/flowdrop/config');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkByHrefExists('/admin/flowdrop/config/secrets');
  }

  /**
   * The allowlist starts empty, so nothing resolves until an admin opts in.
   */
  public function testAllowlistStartsEmpty(): void {
    $this->assertSame(
      [],
      $this->config('flowdrop_runtime.settings')->get('secrets.allowed_keys') ?? [],
    );
  }

  /**
   * An existing key is listed with the reference an author would copy.
   */
  public function testListsKeyWithItsReference(): void {
    // Config-backed so the value resolves deterministically inside the request
    // under test — putenv() from the test process is not reliably visible to
    // the code serving the page, which is the same asymmetry the add form
    // warns about rather than blocking.
    $this->createKey('stripe', 'config', ['key_value' => 'abc123']);

    $this->drupalGet($this->url());
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('${{ secrets.stripe }}');
    $assert->pageTextContains('Resolves');
    // The value itself must never appear on an admin screen.
    $assert->pageTextNotContains('abc123');
  }

  /**
   * Checking a key writes it to the allowlist.
   */
  public function testAllowlistIsWrittenOnSave(): void {
    $this->createKey('stripe', 'config', ['key_value' => 'abc123']);

    $this->drupalGet($this->url());
    $this->submitForm(['keys[stripe]' => TRUE], 'Save configuration');

    $this->assertSame(
      ['stripe'],
      $this->config('flowdrop_runtime.settings')->get('secrets.allowed_keys'),
    );
  }

  /**
   * A key whose provider keeps the value inside Drupal is flagged.
   *
   * The config provider writes the secret into a config entity, so it leaves
   * through `drush config:export` into git — the exposure the whole feature
   * exists to remove. Allowing it is possible, but must not be silent.
   */
  public function testInDrupalStorageIsFlagged(): void {
    $this->createKey('risky', 'config', ['key_value' => 'in-config']);

    $this->drupalGet($this->url());
    $this->assertSession()->pageTextContains('appears in configuration or database exports');
  }

  /**
   * An env-backed provider is not flagged.
   */
  public function testEnvStorageIsNotFlagged(): void {
    $this->createKey('stripe', 'env', ['env_variable' => 'FD_TEST_SECRET']);

    $this->drupalGet($this->url());
    $this->assertSession()->pageTextNotContains('appears in configuration or database exports');
  }

  /**
   * The screen offers no field for typing a secret value.
   *
   * Storage is delegated to Key on purpose; a value field here would rebuild
   * the plaintext-in-Drupal problem the feature removes.
   */
  public function testOffersNoValueField(): void {
    $this->drupalGet($this->url());
    $this->assertSession()->fieldNotExists('add[key_value]');
    $this->assertSession()->fieldNotExists('add[value]');
    $this->assertSession()->fieldExists('add[env_variable]');
  }

  /**
   * Adding an environment secret creates the key and allows it in one step.
   */
  public function testAddingAnEnvironmentSecret(): void {
    $this->drupalGet($this->url());
    $this->submitForm([
      'add[id]' => 'new_secret',
      'add[label]' => 'New secret',
      'add[env_variable]' => 'FD_NEW_SECRET',
    ], 'Save configuration');

    $key = Key::load('new_secret');
    $this->assertNotNull($key);
    $this->assertSame('env', $key->get('key_provider'));
    // Only the variable name is persisted — never the value.
    $this->assertSame(['env_variable' => 'FD_NEW_SECRET'], $key->get('key_provider_settings'));

    $allowedKeys = $this->config('flowdrop_runtime.settings')->get('secrets.allowed_keys');
    $this->assertIsArray($allowedKeys);
    $this->assertContains('new_secret', $allowedKeys);
  }

  /**
   * A variable this process cannot see is warned about, not refused.
   *
   * Cron and queue workers run under a different environment than the web
   * request, so "absent here" does not mean absent at execution time. Blocking
   * would refuse a legitimate CLI-only setup.
   */
  public function testUnsetEnvironmentVariableWarnsButSaves(): void {
    putenv('FD_ABSENT_SECRET');

    $this->drupalGet($this->url());
    $this->submitForm([
      'add[id]' => 'absent',
      'add[env_variable]' => 'FD_ABSENT_SECRET',
    ], 'Save configuration');

    $this->assertSession()->pageTextContains('is not set for the web process');
    $this->assertNotNull(Key::load('absent'));
    $allowedKeys = $this->config('flowdrop_runtime.settings')->get('secrets.allowed_keys');
    $this->assertIsArray($allowedKeys);
    $this->assertContains('absent', $allowedKeys);
  }

  /**
   * Half-filling the add sub-form is an error, leaving it empty is not.
   */
  public function testAddSubFormIsOptionalButNotPartial(): void {
    $this->drupalGet($this->url());
    $this->submitForm([], 'Save configuration');
    $this->assertSession()->pageTextNotContains('Enter the environment variable');

    $this->drupalGet($this->url());
    $this->submitForm(['add[id]' => 'lonely'], 'Save configuration');
    $this->assertSession()->pageTextContains('Enter the environment variable');
  }

}
