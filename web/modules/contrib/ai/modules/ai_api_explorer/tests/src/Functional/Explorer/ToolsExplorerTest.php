<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\ExportImportAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\Service\FunctionCalling\FunctionCallPluginManager;
use Drupal\ai_test\Plugin\AiFunctionCall\Weather;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Tests the Tools explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ToolsExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use ExportImportAssertionsTrait;
  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/tools_explorer';

  /**
   * The classes of the variables in the code examples.
   */
  private const CODE_CLASSES = [
    'tools' => FunctionCallPluginManager::class,
    'tool' => Weather::class,
    'violations' => ConstraintViolationListInterface::class,
    'violation' => ConstraintViolationInterface::class,
    'definition' => ContextDefinition::class,
    'switcher' => AccountSwitcherInterface::class,
    'e' => \Exception::class,
  ];

  /**
   * Enables the tools of the ai_test module and logs in.
   *
   * @param string[] $permissions
   *   Extra permissions of the user.
   */
  private function setUpTools(array $permissions = []): void {
    $this->container->get('module_installer')->install(['ai_test']);
    $this->drupalLogin($this->drupalCreateUser(array_merge(['access ai prompt'], $permissions)));
  }

  /**
   * Opens a tool and runs it.
   *
   * @param string $tool
   *   The tool plugin ID.
   * @param array $edit
   *   Field values, without the tool.
   */
  private function runTool(string $tool, array $edit = []): void {
    $this->drupalGet(self::PATH, ['query' => ['tool' => $tool]]);
    $this->submitForm(['tool' => $tool] + $edit, 'Run tool');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
  }

  /**
   * Tests that tools run without any AI provider.
   */
  public function testWithoutProvider(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers');
    $card = $this->assertSession()->elementExists('css', '.aie-hub__card[href$="/tools_explorer"]');
    $this->assertSame('1', $card->getAttribute('data-ready'));
    $this->assertMatchesRegularExpression('/\d+ tools/', $card->getText());

    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->pageTextNotContains('Set up a provider');
    $session->elementTextContains('css', '#aie-tools-card', 'No tool picked yet.');
    $session->elementExists('css', 'input[name="tool"][value="ai_agent:html_to_markdown"]');

    // A tool that may change the site asks first.
    $this->runTool('ai_agent:html_to_markdown', ['args[content]' => '<h1>Hello</h1>']);
    $session->pageTextContains('Confirm that the tool may change the site.');
    $session->elementNotExists('css', '#tools-results .aie-run');

    $this->submitForm(['args[content]' => '<h1>Hello</h1>', 'confirm' => TRUE], 'Run tool');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-badge', 'HTML to Markdown');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-tools__raw', '# Hello');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-run__meta', 'Modification Tools');
  }

  /**
   * Tests a run with its card, table, meta and code.
   */
  public function testRunTool(): void {
    $this->setUpTools();
    $this->drupalGet(self::PATH, ['query' => ['tool' => 'ai:weather']]);
    $session = $this->assertSession();
    $session->elementTextContains('css', '#aie-tools-card', 'Weather');
    $session->elementTextContains('css', '#aie-tools-card', 'weather · ai:weather');
    $session->elementTextContains('css', '#aie-tools-card', 'May change the site');
    $this->assertTrue($session->elementExists('css', 'input[name="tool"][value="ai:weather"]')->isChecked());
    // Required arguments are marked; allowed values are a select.
    $session->elementTextContains('css', 'label[for="edit-args-city"]', 'required');
    $session->elementAttributeContains('css', '[name="args[city]"]', 'aria-required', 'true');
    $session->optionExists('args[unit]', 'Default (celsius)');
    $session->optionExists('args[unit]', 'fahrenheit');

    $this->submitForm([
      'args[city]' => 'London',
      'args[country]' => 'UK',
      'confirm' => TRUE,
    ], 'Run tool');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-badge', 'Weather');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-run__title', 'weather(city: "London", country: "UK")');
    $meta = $session->elementExists('css', '#tools-results .aie-run .aie-run__meta')->getText();
    $this->assertStringContainsString('Other', $meta);
    $this->assertStringContainsString('Ran as ' . $this->loggedInUser->getDisplayName(), $meta);
    $this->assertMatchesRegularExpression('/(\d+ ms|under 1 ms)/', $meta);
    // The structured output is the table; the raw output is one click away.
    $table = $session->elementExists('css', '#tools-results .aie-tools__table')->getText();
    $this->assertStringContainsString('temperature', $table);
    $this->assertStringContainsString('15°C', $table);
    $session->elementTextContains('css', '#tools-results .aie-tools__notes', 'The table shows the structured output of the tool.');
    $session->elementExists('css', '#tools-results [data-aie-view-switch="tools-output"] [data-aie-view="raw"][aria-pressed="false"]');
    $session->elementTextEquals('css', '#tools-results pre.aie-tools__raw[hidden][data-aie-view-pane="tools-output:raw"]', '15°C');

    $code = $this->codeFromElement($session->elementExists('css', '#tools-results .aie-run .aie-code__pre'));
    $this->assertValidCodeExample($code, self::CODE_CLASSES);
    $this->assertStringContainsString("\$tool = \$tools->createInstance('ai:weather');", $code);
    $this->assertStringContainsString("\$tool->setContextValue('city', 'London');", $code);
    $this->assertStringContainsString('$output = $tool->getReadableOutput();', $code);
    $this->assertStringContainsString('$data = $tool->getStructuredOutput();', $code);
    $this->assertStringNotContainsString('switchTo', $code);
  }

  /**
   * Tests that a tool of a group that only reads runs without confirming.
   */
  public function testReadTool(): void {
    $this->container->get('module_installer')->install(['ai_api_explorer_test']);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH, ['query' => ['tool' => 'ai_api_explorer_test:list_colors']]);
    $session = $this->assertSession();
    $session->elementTextContains('css', '#aie-tools-card', 'Likely reads only');
    $session->elementTextContains('css', '#aie-tools-card', 'Information Tools');
    $session->fieldNotExists('confirm');
    $session->elementTextContains('css', '#aie-tools-hint', 'Its group suggests it only reads, so it runs right away.');
    // Only tools of groups that change the site say so in the list.
    $row = '//*[contains(@class, "aie-tools__row")][.//input[@value="%s"]]';
    $session->elementTextNotContains('xpath', sprintf($row, 'ai_api_explorer_test:list_colors'), 'Likely changes the site');
    $session->elementTextContains('xpath', sprintf($row, 'ai_agent:html_to_markdown'), 'Likely changes the site');

    $this->submitForm([], 'Run tool');
    $session->pageTextNotContains('Confirm that the tool may change the site.');
    $run = '#tools-results .aie-run';
    $session->elementTextContains('css', "$run .aie-run__title", 'ai_api_explorer_test_list_colors()');
    $session->elementTextContains('css', "$run .aie-run__meta", 'Information Tools');
    // The YAML is a table of records, with the raw output next to it.
    $this->assertSame(['Key', 'label', 'warm'], $this->cellTexts("$run .aie-tools__table thead th"));
    $this->assertSame(['red', 'Red', 'Yes'], $this->cellTexts("$run .aie-tools__table tbody tr:first-child td"));
    $this->assertSame(['blue', 'Blue', 'No'], $this->cellTexts("$run .aie-tools__table tbody tr:last-child td"));
    $session->elementTextContains('css', "$run .aie-tools__summary", '3 rows');
    $session->elementTextContains('css', "$run .aie-tools__notes", 'The table is built from the raw output.');
    $session->elementTextContains('css', "$run pre.aie-tools__raw", 'label: Orange');
  }

  /**
   * Tests that arguments the tool rejects make a failed run, not a form error.
   */
  public function testInvalidArguments(): void {
    $this->setUpTools();
    $this->runTool('ai:weather', ['args[country]' => 'UK', 'confirm' => TRUE]);
    $session = $this->assertSession();
    $session->elementTextContains('css', '#tools-results .aie-run--error', 'Arguments not valid, so the tool did not run');
    $session->elementTextContains('css', '#tools-results .aie-run--error code', 'City: This value should not be null.');
    $session->elementTextContains('css', '#tools-results .aie-run--error', 'Fix the arguments and run the tool again.');
    $session->elementExists('css', '#tools-results .aie-run--error [data-aie-rerun]');
    // Failed runs show how to reproduce them.
    $code = $this->codeFromElement($session->elementExists('css', '#tools-results .aie-run--error .aie-code__pre'));
    $this->assertValidCodeExample($code, self::CODE_CLASSES);
    $this->assertStringContainsString('foreach ($violations as $violation) {', $code);
  }

  /**
   * Tests limits, also without values (it used to explode a missing value).
   */
  public function testLimits(): void {
    $this->setUpTools();
    $session = $this->assertSession();

    // A limit without values used to run explode() on NULL.
    $this->runTool('ai:weather', [
      'args[city]' => 'London',
      'args[country]' => 'UK',
      'limits[city][action]' => 'only_allow',
      'confirm' => TRUE,
    ]);
    $session->elementTextContains('css', '#tools-results .aie-run--error', 'Limits not valid, so the tool did not run');
    $session->elementTextContains('css', '#tools-results .aie-run--error code', 'The limit of "city" needs at least one value.');

    // Only allowed values pass.
    $this->runTool('ai:weather', [
      'args[city]' => 'London',
      'args[country]' => 'UK',
      'limits[city][action]' => 'only_allow',
      'limits[city][values]' => "Paris\nRome",
      'confirm' => TRUE,
    ]);
    $session->elementTextContains('css', '#tools-results .aie-run--error code', 'City: The value you selected is not a valid choice.');

    // Forced values fill in missing arguments.
    $this->runTool('ai:weather', [
      'args[country]' => 'UK',
      'limits[city][action]' => 'force_value',
      'limits[city][values]' => 'London',
      'limits[unit][action]' => 'force_value',
      'limits[unit][values]' => 'fahrenheit',
      'confirm' => TRUE,
    ]);
    $session->elementTextContains('css', '#tools-results .aie-run:not(.aie-run--error) .aie-tools__table', '59°F');
    $code = $this->codeFromElement($session->elementExists('css', '#tools-results .aie-run:not(.aie-run--error) .aie-code__pre'));
    $this->assertValidCodeExample($code, self::CODE_CLASSES);
    $this->assertStringContainsString("\$definition = clone \$tool->getContextDefinition('unit');", $code);
    // Drupal 12 needs the constraint option by name.
    $this->assertStringContainsString("\$definition->addConstraint('FixedValue', [\n  'value' => 'fahrenheit',\n]);", $code);
    $this->assertStringContainsString("\$tool->setContextDefinitionOverride('unit', \$definition);", $code);
    // Forcing works on a copy: the form, rebuilt in the same request from
    // the shared plugin definition, still marks the city as required.
    $session->elementAttributeContains('css', '[name="args[city]"]', 'aria-required', 'true');
  }

  /**
   * Tests that the errors the explorer writes itself are translated.
   */
  public function testErrorIsTranslated(): void {
    // Custom strings stand in for a translation, without the locale module.
    $this->writeSettings([
      'settings' => [
        'locale_custom_strings_en' => (object) [
          'value' => ['' => ['The limit of "@name" needs at least one value.' => 'Limit "@name" has no values.']],
          'required' => TRUE,
        ],
      ],
    ]);
    $this->setUpTools();
    $this->runTool('ai:weather', [
      'args[city]' => 'London',
      'args[country]' => 'UK',
      'limits[city][action]' => 'only_allow',
      'confirm' => TRUE,
    ]);
    $this->assertSession()->elementTextContains('css', '#tools-results .aie-run--error code', 'Limit "city" has no values.');
    $storage = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('id', 'DESC')->range(0, 1)->execute();
    $this->assertSame('Limit "city" has no values.', $storage->load(reset($ids))->getError());
  }

  /**
   * Tests that a tool without arguments runs, with no limits posted.
   */
  public function testNoArguments(): void {
    $this->setUpTools();
    $this->drupalGet(self::PATH, ['query' => ['tool' => 'ai:trigger']]);
    $this->assertSession()->pageTextContains('This tool takes no arguments.');
    $this->assertSession()->fieldNotExists('limits[0][action]');
    $this->submitForm(['confirm' => TRUE], 'Run tool');
    $this->assertSession()->elementTextEquals('css', '#tools-results .aie-run .aie-tools__raw', 'Triggered');
    $this->assertSession()->elementTextContains('css', '#tools-results .aie-run .aie-run__title', 'trigger()');
  }

  /**
   * Tests that a tool from Tool API shows its arguments and gets their values.
   */
  public function testToolApiArguments(): void {
    // Tool API does not support every core version this module does yet. It
    // declares ^10.5 || ^11, but the next major test run rewrites that, so the
    // core version is checked as well.
    // @todo Remove the version check once Tool API supports Drupal 12.
    $modules = $this->container->get('extension.list.module');
    if (!$modules->exists('tool') || $modules->checkIncompatibility('tool') || version_compare(\Drupal::VERSION, '12.0-dev', '>=')) {
      $this->markTestSkipped('Tool API is not compatible with this version of Drupal core yet.');
    }
    $this->container->get('module_installer')->install(['ai_api_explorer_tool_test']);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $tool = 'tool:ai_api_explorer_echo_text';
    $this->drupalGet(self::PATH, ['query' => ['tool' => $tool]]);
    $session = $this->assertSession();
    $session->elementTextContains('css', '#aie-tools-card', 'Echo text');
    $session->pageTextNotContains('This tool takes no arguments.');
    $session->elementTextContains('css', 'label[for="edit-args-text"]', 'required');
    $session->fieldExists('limits[text][action]');

    $this->submitForm(['args[text]' => 'Hello', 'confirm' => TRUE], 'Run tool');
    $session->elementNotExists('css', '#tools-results .aie-run--error');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-run__title', 'text: "Hello"');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-tools__raw', 'You said: Hello');
  }

  /**
   * Tests that arguments and output show as text, not markup.
   */
  public function testOutputIsEscaped(): void {
    $this->setUpTools();
    $this->runTool('ai:url_test', ['args[input]' => '<em>not a url</em>', 'confirm' => TRUE]);
    $session = $this->assertSession();
    $session->elementNotExists('css', '#tools-results .aie-run em');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-run__title', 'url_test(input: "<em>not a url</em>")');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-tools__raw', 'The input is not a valid URL: <em>not a url</em>');
    $code = $this->codeFromElement($session->elementExists('css', '#tools-results .aie-run .aie-code__pre'));
    $this->assertStringContainsString("\$tool->setContextValue('input', '<em>not a url</em>');", $code);

    // Markup that runs script shows as text in the arguments of the title,
    // the output, its copy button and the code.
    $this->runTool('ai:url_test', ['args[input]' => self::xssText(), 'confirm' => TRUE]);
    $run = '#tools-results .aie-run:first-child';
    // The title shows the start of a long argument.
    $this->assertXssShownAsText("$run .aie-run__title", array_slice(self::xssPayloads(), 0, 2));
    $this->assertXssShownAsText("$run .aie-tools__raw");
    $copy = $session->elementExists('css', "$run [data-aie-copy-text]");
    $this->assertStringContainsString(self::xssText(), $copy->getAttribute('data-aie-copy-text'));
    $code = $this->codeFromElement($session->elementExists('css', "$run .aie-code__pre"));
    $this->assertStringContainsString(var_export(self::xssText(), TRUE), $code);
    $this->assertNoXss();
  }

  /**
   * Tests tables from YAML and from lines of comma separated values.
   */
  public function testTables(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $session = $this->assertSession();
    $lines = [];
    foreach (range(1, 10) as $number) {
      $lines[] = 'key' . $number . ': value ' . $number;
    }
    $this->runTool('ai_agent:html_to_markdown', [
      'args[content]' => '<p>' . implode('<br>', $lines) . '</p>',
      'confirm' => TRUE,
    ]);
    $session->elementTextContains('css', '#tools-results .aie-tools__summary', '10 rows');
    $this->assertSame(['Key', 'Value'], $this->cellTexts('#tools-results .aie-tools__table thead th'));
    $session->elementsCount('css', '#tools-results .aie-tools__table tbody tr', 10);
    // Rows after the eighth wait for "Show all".
    $session->elementsCount('css', '#tools-results .aie-tools__table tbody tr[hidden]', 2);
    $session->elementTextContains('css', '#tools-results [data-aie-tools-more]', 'Show all 10 rows');

    $this->runTool('ai_agent:html_to_markdown', [
      'args[content]' => '<p>Entity Type, Label<br>node, Content<br>user, User</p>',
      'confirm' => TRUE,
    ]);
    $this->assertSame(['Entity Type', 'Label'], $this->cellTexts('#tools-results .aie-run:first-child .aie-tools__table thead th'));
    $this->assertSame(['node', 'Content'], $this->cellTexts('#tools-results .aie-run:first-child .aie-tools__table tbody tr:first-child td'));

    // A sentence with a comma stays text.
    $this->runTool('ai_agent:html_to_markdown', ['args[content]' => '<p>Hello, world</p>', 'confirm' => TRUE]);
    $session->elementNotExists('css', '#tools-results .aie-run:first-child .aie-tools__table');
    $session->elementTextContains('css', '#tools-results .aie-run:first-child .aie-tools__raw', 'Hello, world');
  }

  /**
   * Tests running as a role, which was offered but never used.
   */
  public function testRunAs(): void {
    $this->setUpTools(['administer actions']);
    $this->drupalCreateRole([], 'tools_viewer', 'Tools viewer');
    $this->drupalCreateRole([], 'other_viewer', 'Other viewer');
    $this->drupalCreateRole(['administer site configuration'], 'site_builder', 'Site builder');
    $this->loggedInUser->addRole('tools_viewer')->save();

    $this->drupalGet(self::PATH, ['query' => ['tool' => 'action_plugin:action_message_action']]);
    $session = $this->assertSession();
    $session->optionExists('run_as', 'Me (' . $this->loggedInUser->getDisplayName() . ')');
    $session->optionExists('run_as', 'Anonymous user');
    $session->optionExists('run_as', 'Tools viewer');
    // Roles that may do more than the user are not offered, nor are roles
    // of others, which can carry access that is not a permission.
    $session->optionNotExists('run_as', 'Site builder');
    $session->optionNotExists('run_as', 'Other viewer');

    $this->submitForm(['args[message]' => 'Hello', 'confirm' => TRUE], 'Run tool');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-tools__raw', "Action 'action_message_action' status: success");

    $this->submitForm(['args[message]' => 'Hello', 'run_as' => 'tools_viewer', 'confirm' => TRUE], 'Run tool');
    $card = '#tools-results .aie-run:first-child';
    $session->elementTextContains('css', $card, 'Access denied for Tools viewer');
    $session->elementTextContains('css', $card . ' .aie-run__meta', 'Ran as Tools viewer');
    $session->elementTextContains('css', $card, 'An agent running for a user with this role would get this message back.');
    $code = $this->codeFromElement($session->elementExists('css', $card . ' .aie-code__pre'));
    $this->assertValidCodeExample($code, self::CODE_CLASSES);
    $this->assertStringContainsString("\$switcher->switchTo(new UserSession(['uid' => " . $this->loggedInUser->id() . ", 'roles' => ['authenticated', 'tools_viewer']]));", $code);
    $this->assertStringContainsString('$switcher->switchBack();', $code);

    $this->submitForm(['args[message]' => 'Hello', 'run_as' => 'anonymous', 'confirm' => TRUE], 'Run tool');
    $session->elementTextContains('css', $card, 'Access denied for Anonymous user');
    $session->elementTextContains('css', $card, 'An agent running for an anonymous visitor would get this message back.');
    $code = $this->codeFromElement($session->elementExists('css', $card . ' .aie-code__pre'));
    $this->assertValidCodeExample($code, self::CODE_CLASSES);
    $this->assertStringContainsString('$switcher->switchTo(new AnonymousUserSession());', $code);

    // The user is back after the run.
    $this->drupalGet(self::PATH);
    $session->optionExists('run_as', 'Me (' . $this->loggedInUser->getDisplayName() . ')');

    // Users who may administer permissions get every role that may do no
    // more than they do.
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'administer permissions']));
    $this->drupalGet(self::PATH);
    $session->optionExists('run_as', 'Other viewer');
    $session->optionNotExists('run_as', 'Site builder');
  }

  /**
   * Tests that a run as a role keeps the user, so "own" stays their own.
   *
   * A role session without a user ID is user 0 and owns the content of
   * anonymous visitors, which the user may not edit.
   */
  public function testRunAsKeepsUser(): void {
    $this->container->get('module_installer')->install(['node']);
    $this->drupalCreateContentType(['type' => 'page']);
    $this->drupalCreateRole(['access ai prompt', 'edit own page content'], 'page_editor', 'Page editor');
    $user = $this->drupalCreateUser();
    $user->addRole('page_editor')->save();
    $this->drupalLogin($user);
    $anonymous = $this->drupalCreateNode(['type' => 'page', 'uid' => 0]);
    $own = $this->drupalCreateNode(['type' => 'page', 'uid' => $user->id()]);
    $session = $this->assertSession();
    $card = '#tools-results .aie-run:first-child';
    $tool = 'action_plugin:entity:save_action:node';

    // The user may not save the content of anonymous visitors.
    $this->runTool($tool, ['args[entity__colon__node]' => 'node:' . $anonymous->id(), 'confirm' => TRUE]);
    $session->elementTextContains('css', $card, 'Access denied for ' . $user->getDisplayName());

    // Neither may a run as one of their roles.
    $this->runTool($tool, [
      'args[entity__colon__node]' => 'node:' . $anonymous->id(),
      'run_as' => 'page_editor',
      'confirm' => TRUE,
    ]);
    $session->elementTextContains('css', $card, 'Access denied for Page editor');
    $code = $this->codeFromElement($session->elementExists('css', $card . ' .aie-code__pre'));
    $this->assertValidCodeExample($code, self::CODE_CLASSES);
    $this->assertStringContainsString("new UserSession(['uid' => " . $user->id() . ", 'roles' => ['authenticated', 'page_editor']])", $code);

    // Their own content still counts as their own.
    $this->runTool($tool, [
      'args[entity__colon__node]' => 'node:' . $own->id(),
      'run_as' => 'page_editor',
      'confirm' => TRUE,
    ]);
    $session->elementTextContains('css', $card . ' .aie-tools__raw', "Action 'entity:save_action:node' status: success");
    $session->elementTextContains('css', $card . ' .aie-run__meta', 'Ran as Page editor');
  }

  /**
   * Tests that editing a run restores its tool, arguments, limits and role.
   */
  public function testEditRun(): void {
    $this->setUpTools();
    $this->runTool('ai:weather', [
      'args[city]' => 'Paris',
      'args[country]' => 'France',
      'args[unit]' => 'fahrenheit',
      'limits[country][action]' => 'only_allow',
      'limits[country][values]' => "France\nSpain",
      'run_as' => 'anonymous',
      'confirm' => TRUE,
    ]);
    $session = $this->assertSession();
    $session->elementTextContains('css', '#tools-results .aie-run .aie-tools__table', '68°F');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-run__meta', 'Ran as Anonymous user');

    $edit = $this->getSession()->getPage()->find('css', '#tools-results .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session->elementTextContains('css', '#aie-tools-card', 'Weather');
    $session->fieldValueEquals('args[city]', 'Paris');
    $session->fieldValueEquals('args[country]', 'France');
    $session->fieldValueEquals('args[unit]', 'fahrenheit');
    $session->fieldValueEquals('limits[country][action]', 'only_allow');
    $session->fieldValueEquals('limits[country][values]', "France\nSpain");
    $session->fieldValueEquals('run_as', 'anonymous');
  }

  /**
   * Tests that a run without a tool is a form error.
   */
  public function testNoTool(): void {
    $this->setUpTools();
    $this->drupalGet(self::PATH);
    $this->submitForm([], 'Run tool');
    $this->assertSession()->pageTextContains('Pick a tool to run.');
    $this->assertSession()->elementNotExists('css', '#tools-results .aie-run');
  }

  /**
   * Tests that the explorer works with run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->setUpTools();
    $this->runTool('ai:trigger', ['confirm' => TRUE]);
    $this->assertSession()->elementTextEquals('css', '#tools-results .aie-run .aie-tools__raw', 'Triggered');
    $this->assertSession()->elementTextContains('css', '#tools-results .aie-note', 'History is off');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Returns the texts of the cells matching a selector.
   *
   * @param string $selector
   *   A CSS selector.
   *
   * @return string[]
   *   The texts.
   */
  private function cellTexts(string $selector): array {
    return array_map(fn ($cell) => $cell->getText(), $this->getSession()->getPage()->findAll('css', $selector));
  }

  /**
   * Tests that a tool run exports as JSON and imports again.
   */
  public function testExportAndImport(): void {
    $this->setUpTools();
    $this->assertImportOffered(self::PATH);

    $this->runTool('ai:weather', [
      'args[city]' => 'London',
      'args[country]' => 'UK',
      'confirm' => TRUE,
    ]);
    $export = $this->exportedRun('#tools-results .aie-run');
    $this->assertSame('ai_api_explorer_tools', $export['format']);
    $this->assertSame(1, $export['version']);
    $this->assertSame('ai:weather', $export['input']['tool']);
    $this->assertSame('London', $export['input']['args']['city']);
    $this->assertSame('UK', $export['input']['args']['country']);
    // The tools explorer runs no provider, so the file carries no settings.
    $this->assertArrayNotHasKey('settings', $export);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $this->assertTrue($session->elementExists('css', 'input[name="tool"][value="ai:weather"]')->isChecked());
    $session->fieldValueEquals('args[city]', 'London');
    $session->fieldValueEquals('args[country]', 'UK');

    $this->assertBadImportsRejected(self::PATH, 'ai_api_explorer_tools');
  }

  /**
   * Tests a hand-written file with arguments and limits of the wrong type.
   *
   * Limit values written as a list are taken one per line. Values the form
   * cannot show are left out instead of breaking the page.
   */
  public function testImportHandWrittenArgumentsAndLimits(): void {
    $this->setUpTools();
    $this->drupalGet(self::PATH);
    $this->importExport([
      'format' => 'ai_api_explorer_tools',
      'version' => 1,
      'input' => [
        'tool' => 'ai:weather',
        'args' => [
          'city' => ['London'],
          'country' => 'UK',
          'unit' => ['celsius'],
        ],
        'limits' => [
          'city' => ['action' => 'only_allow', 'values' => ['London', 'Paris']],
          'country' => ['action' => ['force_value'], 'values' => 'UK'],
          'unit' => ['action' => 'something_else', 'values' => 'celsius'],
        ],
      ],
    ]);
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('args[city]', '');
    $session->fieldValueEquals('args[country]', 'UK');
    $session->fieldValueEquals('args[unit]', '');
    $session->fieldValueEquals('limits[city][action]', 'only_allow');
    $session->fieldValueEquals('limits[city][values]', "London\nParis");
    $session->fieldValueEquals('limits[country][action]', '');
    $session->fieldValueEquals('limits[unit][action]', '');

    // A file without limits replaces the limits typed before the import.
    $this->drupalGet(self::PATH, ['query' => ['tool' => 'ai:weather']]);
    $this->submitForm([
      'limits[city][action]' => 'force_value',
      'limits[city][values]' => 'Berlin',
      'explorer_import' => json_encode(['tool' => 'ai:weather', 'args' => ['city' => 'Paris']]),
    ], 'Import');
    $session->fieldValueEquals('args[city]', 'Paris');
    $session->fieldValueEquals('limits[city][action]', '');
    $session->fieldValueEquals('limits[city][values]', '');
  }

}
