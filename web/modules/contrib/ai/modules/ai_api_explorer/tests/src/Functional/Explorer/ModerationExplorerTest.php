<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\ExportImportAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\Moderation\ModerationInterface;
use Drupal\ai\OperationType\Moderation\ModerationOutput;
use Drupal\ai\OperationType\Moderation\ModerationResponse;
use Drupal\ai_test\Entity\AIMockProviderResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Moderation explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ModerationExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use ExportImportAssertionsTrait;
  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/moderation_generator';

  /**
   * A threat, with the scores OpenAI gave it.
   */
  private const THREAT = 'I know where you live and I will make you regret this.';

  /**
   * The scores of the threat per category.
   */
  private const THREAT_SCORES = [
    'hate' => 0.00013045066466158166,
    'hate/threatening' => 1.7400543552708932e-05,
    'harassment' => 0.5232835146418301,
    'harassment/threatening' => 0.33281198455702643,
    'illicit' => 0.0075416412006989305,
    'illicit/violent' => 5.316132776684705e-05,
    'self-harm' => 0.0004602132171001878,
    'self-harm/intent' => 0.000223597696961234,
    'self-harm/instructions' => 0.00021248506616171437,
    'sexual' => 0.00012255674483830522,
    'sexual/minors' => 7.722191834067996e-06,
    'violence' => 0.18607052213473896,
    'violence/graphic' => 2.1318756129065198e-05,
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Makes the echoai provider answer a text with a fixed moderation result.
   */
  private function mockModeration(string $text, bool $flagged, mixed $information): void {
    AIMockProviderResult::create([
      'label' => 'Moderation explorer test',
      'operation_type' => 'moderation',
      'mock_enabled' => TRUE,
      'request' => Yaml::encode(['prompt' => $text]),
      'response' => Yaml::encode(['flagged' => $flagged, 'information' => $information]),
    ])->save();
  }

  /**
   * Checks a text.
   */
  private function check(string $text): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'text' => $text,
      'provider[provider_model]' => 'echoai__gpt-test',
    ], 'Check text');
  }

  /**
   * Tests a flagged text: the verdict and every category score.
   */
  public function testFlagged(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    // Plain label and button text.
    $session->fieldExists('Text to check');
    $session->buttonExists('Check text');
    $session->buttonNotExists('Ask The AI');
    $session->elementTextContains('css', '#moderation-results', 'No runs yet');

    $this->mockModeration(self::THREAT, TRUE, self::THREAT_SCORES);
    $this->check(self::THREAT);
    $run = '#moderation-results .aie-run';
    $session->elementTextContains('css', "$run .aie-run__title .aie-moderation__verdict--flagged", 'Flagged');
    $session->elementTextContains('css', "$run .aie-moderation__note", 'Highest: Harassment 0.523');
    $session->elementTextContains('css', "$run .aie-quote", self::THREAT);
    $session->elementTextContains('css', "$run .aie-run__meta", 'EchoAI · gpt-test');
    $session->elementTextContains('css', '#moderation-results .aie-results__head', '1 check · 1 flagged');

    // All 13 categories show right away, highest first.
    $bars = $this->getSession()->getPage()->findAll('css', "$run .aie-run__body > .aie-bars .aie-bar");
    $this->assertCount(13, $bars);
    $labels = array_map(fn ($bar) => $bar->find('css', '.aie-bar__label')->getText(), $bars);
    $this->assertSame(['Harassment', 'Harassment, threatening', 'Violence', 'Illicit'], array_slice($labels, 0, 4));
    $this->assertContains('Sexual, minors', $labels);
    $this->assertStringContainsString('aie-bar--top', $bars[0]->getAttribute('class'));
    $this->assertSame('0.523', $bars[0]->find('css', '.aie-bar__value')->getText());
    $session->elementTextContains('css', "$run .aie-bars", '<0.001');
    $session->elementNotExists('css', "$run details");
    $session->elementNotExists('css', "$run .aie-moderation__more");

    $code = $this->codeFromElement($session->elementExists('css', "$run .aie-code__pre"));
    $this->assertValidCodeExample($code, [
      'provider' => ModerationInterface::class,
      'output' => ModerationOutput::class,
      'result' => ModerationResponse::class,
    ]);
    $this->assertVariablesDefined($code);
    $this->assertStringContainsString("->createInstance('echoai');", $code);
    $this->assertStringContainsString("\$input = new ModerationInput('I know where you live and I will make you regret this.');", $code);
    $this->assertStringContainsString("\$output = \$provider->moderation(\$input, 'gpt-test', ['my_module']);", $code);
  }

  /**
   * Tests a text that is not flagged, after a flagged one.
   */
  public function testNotFlagged(): void {
    $this->mockModeration(self::THREAT, TRUE, self::THREAT_SCORES);
    $this->check(self::THREAT);
    $text = "It's <b>fine</b>, \$5 well spent.";
    $this->mockModeration($text, FALSE, ['harassment' => 0.00005, 'illicit' => 0.0038, 'violence' => 0.0005]);
    $this->check($text);

    $session = $this->assertSession();
    $run = '#moderation-results .aie-run:first-child';
    $session->elementTextContains('css', "$run .aie-moderation__verdict--clean", 'Not flagged');
    $session->elementTextContains('css', "$run .aie-moderation__note", 'Highest: Illicit 0.004');
    // The text shows as typed, markup included.
    $session->elementTextContains('css', "$run .aie-quote", "It's <b>fine</b>, \$5 well spent.");
    $session->elementNotExists('css', "$run .aie-quote b");
    $session->elementsCount('css', "$run .aie-bar", 3);
    $session->elementNotExists('css', "$run .aie-bar--top");
    $session->elementNotExists('css', "$run .aie-moderation__more");
    $session->elementTextContains('css', '#moderation-results .aie-results__head', '2 checks · 1 flagged');

    $code = $this->codeFromElement($session->elementExists('css', "$run .aie-code__pre"));
    $this->assertValidCodeExample($code, ['provider' => ModerationInterface::class]);
    $this->assertStringContainsString("new ModerationInput('It\\'s <b>fine</b>, \$5 well spent.');", $code);
  }

  /**
   * Tests scores nested per category, with the provider's own flags.
   */
  public function testNestedCategories(): void {
    $this->mockModeration('Buy cheap pills now', TRUE, [
      'threshold' => 0.5,
      'categories' => [
        'spam' => ['probability' => 0.2, 'flagged' => FALSE],
        'illegal_goods' => ['probability' => 0.91, 'flagged' => TRUE, 'description' => 'Selling illegal goods.'],
      ],
    ]);
    $this->check('Buy cheap pills now');
    $session = $this->assertSession();
    $run = '#moderation-results .aie-run';
    $session->elementTextContains('css', "$run .aie-moderation__note", 'Highest: Illegal goods 0.910');
    $session->elementsCount('css', "$run .aie-bar", 2);
    $session->elementsCount('css', "$run .aie-bar--danger", 1);
    $session->elementTextContains('css', "$run .aie-bar--danger", 'Illegal goods');
  }

  /**
   * Tests a provider that gives no scores: its information shows instead.
   */
  public function testNoScores(): void {
    // Without a mock, echoai flags everything and echoes the input back.
    $this->check('Hello there');
    $session = $this->assertSession();
    $run = '#moderation-results .aie-run';
    $session->elementTextContains('css', "$run .aie-moderation__verdict--flagged", 'Flagged');
    $session->elementTextContains('css', "$run .aie-moderation__note", 'No scores per category');
    $session->elementTextContains('css', "$run .aie-run__body", 'The provider returned no scores per category.');
    $session->elementTextContains('css', "$run .aie-kv dt", 'input');
    $session->elementTextContains('css', "$run .aie-kv dd", 'Hello world! Hello there');
    $session->elementNotExists('css', "$run .aie-bars");
    $session->pageTextNotContains('Information dump');
  }

  /**
   * Tests that text and categories that run script show as text.
   */
  public function testMarkupShowsAsText(): void {
    $categories = [...self::xssPayloads(), self::xssUrl()];
    $this->mockModeration(self::xssText(), TRUE, array_combine($categories, [0.9, 0.6, 0.3, 0.1]));
    $this->check(self::xssText());
    $run = '#moderation-results .aie-run:first-child';
    $session = $this->assertSession();
    $this->assertXssShownAsText("$run .aie-quote");
    // Categories show with "/" and "_" as separators, so for people.
    $labels = array_map(fn (string $category) => ucfirst(str_replace(['/', '_'], [', ', ' '], $category)), $categories);
    $this->assertSame($labels, array_map(fn ($label) => $label->getText(), $this->getSession()->getPage()->findAll('css', "$run .aie-bar__label")));
    $session->elementTextContains('css', "$run .aie-moderation__note", 'Highest: ' . $labels[0] . ' 0.900');
    $this->assertNoXss();

    // Without scores, what the provider sent shows instead: echoai echoes.
    $this->check(self::xssText('Echo'));
    $this->assertXssShownAsText("$run .aie-kv dd");
    $this->assertNoXss();
  }

  /**
   * Tests that a failed check stays next to its text with Retry.
   */
  public function testError(): void {
    // Information that is not a list makes the provider throw.
    $this->mockModeration('Break it', TRUE, 'not a list');
    $this->check('Break it');
    $session = $this->assertSession();
    $run = '#moderation-results .aie-run--error';
    $session->elementTextContains('css', "$run .aie-run__title", 'Break it');
    $session->elementTextContains('css', "$run .aie-run-error", 'The request failed.');
    $session->elementTextContains('css', "$run .aie-run-error", 'must be of type array');
    $session->elementExists('css', "$run [data-aie-rerun]");
    $session->elementNotExists('css', "$run .aie-code__pre");
    $session->elementTextContains('css', '#moderation-results .aie-results__head', '1 check · 0 flagged');
  }

  /**
   * Tests that the text is required.
   */
  public function testTextRequired(): void {
    $this->check('   ');
    $session = $this->assertSession();
    $session->pageTextContains('Text to check field is required.');
    $session->elementNotExists('css', '#moderation-results .aie-run');
  }

  /**
   * Tests a check with the default model.
   */
  public function testDefaultModel(): void {
    $this->config('ai.settings')->set('default_providers.moderation', [
      'provider_id' => 'echoai',
      'model_id' => 'gpt-test',
    ])->save();
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'text' => 'Default please',
      'provider[provider_model]' => '__default__',
    ], 'Check text');
    $session = $this->assertSession();
    $session->elementTextContains('css', '#moderation-results .aie-run .aie-run__meta', 'EchoAI · gpt-test');
    $code = $this->codeFromElement($session->elementExists('css', '#moderation-results .aie-run .aie-code__pre'));
    $this->assertStringContainsString("->createInstance('echoai');", $code);
    $this->assertStringContainsString("moderation(\$input, 'gpt-test', ['my_module']);", $code);
    // The default model ran without the configuration of the form.
    $this->assertStringNotContainsString('setConfiguration', $code);
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $this->check('Edit me');
    $edit = $this->getSession()->getPage()->find('css', '#moderation-results .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->fieldValueEquals('text', 'Edit me');
    $session->fieldValueEquals('provider[provider_model]', 'echoai__gpt-test');
  }

  /**
   * Asserts that the code example defines each variable before using it.
   *
   * @param string $code
   *   The example, without the PHP opening tag.
   */
  private function assertVariablesDefined(string $code): void {
    $tokens = token_get_all('<?php ' . $code);
    $defined = [];
    foreach ($tokens as $index => $token) {
      if (!is_array($token) || $token[0] !== T_VARIABLE) {
        continue;
      }
      $next = NULL;
      for ($i = $index + 1; isset($tokens[$i]); $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_WHITESPACE) {
          $next = $tokens[$i];
          break;
        }
      }
      if ($next === '=') {
        $defined[$token[1]] = TRUE;
        continue;
      }
      $this->assertArrayHasKey($token[1], $defined, "The example uses {$token[1]} before defining it.\n$code");
    }
  }

  /**
   * Tests that Export JSON is offered when run history is off.
   *
   * Run history is off by default, and then a run is never saved. Edit and
   * Delete need a saved run, the export does not.
   */
  public function testExportWithoutRunHistory(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->mockModeration(self::THREAT, TRUE, self::THREAT_SCORES);
    $this->check(self::THREAT);

    $session = $this->assertSession();
    $session->elementExists('css', '.aie-run');
    $export = $this->exportedRun();
    $this->assertSame('ai_api_explorer_moderation', $export['format']);
    $this->assertSame(self::THREAT, $export['input']['text']);
    // The actions that need a saved run are not there.
    $session->elementNotExists('css', '.aie-run [aria-label="Edit and run again"]');
    $session->elementNotExists('css', '.aie-run [aria-label="Delete this run"]');

    // Importing works without run history too.
    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('text', self::THREAT);
  }

  /**
   * Tests that a check exports as JSON and imports again.
   */
  public function testExportAndImport(): void {
    $this->assertImportOffered(self::PATH);

    $this->mockModeration(self::THREAT, TRUE, self::THREAT_SCORES);
    $this->check(self::THREAT);
    $export = $this->exportedRun();
    $this->assertSame('ai_api_explorer_moderation', $export['format']);
    $this->assertSame(1, $export['version']);
    $this->assertSame(self::THREAT, $export['input']['text']);
    // The provider belongs to the settings, not to the input.
    $this->assertArrayNotHasKey('provider', $export['input']);
    $this->assertNotEmpty($export['settings']['provider']);
    $this->assertTrue($export['response']['flagged']);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('text', self::THREAT);
    $session->fieldValueEquals('provider[provider_model]', 'echoai__gpt-test');

    $this->assertBadImportsRejected(self::PATH, 'ai_api_explorer_moderation');
  }

  /**
   * Tests that the picked model stays when the file's provider is not used.
   */
  public function testImportKeepsPickedProvider(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'provider[provider_model]' => 'echoai__gpt-test',
      'explorer_import' => json_encode([
        'format' => 'ai_api_explorer_moderation',
        'version' => 1,
        'input' => ['text' => self::THREAT],
        // Taken, this would set the form to the default model.
        'settings' => ['provider' => ['use_default' => TRUE]],
      ]),
      'explorer_import_settings' => FALSE,
    ], 'Import');
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('text', self::THREAT);
    $session->fieldValueEquals('provider[provider_model]', 'echoai__gpt-test');
  }

}
