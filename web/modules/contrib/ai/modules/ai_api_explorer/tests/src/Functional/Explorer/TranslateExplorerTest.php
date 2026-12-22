<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\ExportImportAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\TranslateText\TranslateTextInterface;
use Drupal\ai\OperationType\TranslateText\TranslateTextOutput;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Translate Text explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class TranslateExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use ExportImportAssertionsTrait;
  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/translation_generator';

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
   * Translates text.
   */
  private function translate(string $text, string $source = '', string $target = 'de'): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'text' => $text,
      'source' => $source,
      'target' => $target,
      'provider[provider_model]' => 'ai_api_explorer_test_translate__tagger',
    ], 'Translate');
  }

  /**
   * Tests a translation with the detected language and its code.
   */
  public function testTranslate(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    // Languages are picked by name; one target per run.
    $session->optionExists('source', 'Detect automatically');
    $session->optionExists('target', 'German');
    $this->assertSame('select', $session->fieldExists('target')->getTagName());

    $this->translate("It's \$5");
    $session->elementTextContains('css', '#translate-results .aie-run .aie-badge', 'Detected English → German');
    $session->elementTextContains('css', '#translate-results .aie-run .aie-quote', "It's \$5");
    $session->elementTextContains('css', '#translate-results .aie-run .aie-output', "[de] It's \$5");
    $session->elementTextContains('css', '#translate-results .aie-run .aie-run__meta', 'Test translator · tagger');

    $code = $this->codeFromElement($session->elementExists('css', '#translate-results .aie-run .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => TranslateTextInterface::class,
      'output' => TranslateTextOutput::class,
    ]);
    $this->assertStringContainsString("new TranslateTextInput('It\\'s \$5', NULL, 'de');", $code);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_translate');", $code);
    $this->assertStringContainsString("translateText(\$input, 'tagger', ['my_module']);", $code);
  }

  /**
   * Tests that markup in the text and the translation shows as text.
   */
  public function testMarkupIsEscaped(): void {
    $this->translate('<em>Hi</em>');
    $session = $this->assertSession();
    $session->elementNotExists('css', '#translate-results .aie-quote em');
    $session->elementTextContains('css', '#translate-results .aie-quote', '<em>Hi</em>');
    $session->elementTextContains('css', '#translate-results .aie-output', '[de] <em>Hi</em>');

    // Markup that runs script shows as text too, in the text, the
    // translation the provider sent back, its copy button and the code.
    $this->translate(self::xssText());
    $this->assertXssShownAsText('#translate-results .aie-run:first-child .aie-quote');
    $this->assertXssShownAsText('#translate-results .aie-run:first-child .aie-output');
    $copy = $session->elementExists('css', '#translate-results .aie-run:first-child [data-aie-copy-text]');
    $this->assertSame('[de] ' . self::xssText(), $copy->getAttribute('data-aie-copy-text'));
    $code = $this->codeFromElement($session->elementExists('css', '#translate-results .aie-run:first-child .aie-code__pre'));
    $this->assertValidCodeExample($code);
    $this->assertStringContainsString(var_export(self::xssText(), TRUE), $code);
    $this->assertNoXss();
  }

  /**
   * Tests that a long text still makes a run.
   */
  public function testLongText(): void {
    $this->translate(str_repeat('Long text ', 60));
    $this->assertSession()->elementTextContains('css', '#translate-results .aie-run .aie-output', '[de] Long text');
  }

  /**
   * Tests a translation from a chosen language.
   */
  public function testSourceLanguage(): void {
    $this->translate('Bonjour', 'fr', 'nl');
    $this->assertSession()->elementTextContains('css', '#translate-results .aie-run .aie-badge', 'French → Dutch');
    $this->assertSession()->elementTextContains('css', '#translate-results .aie-run .aie-output', '[nl] Bonjour');
  }

  /**
   * Tests that an empty translation is an error, not provider metadata.
   */
  public function testEmptyTranslation(): void {
    $this->translate('empty');
    $session = $this->assertSession();
    $session->elementTextContains('css', '#translate-results .aie-run--error', 'The provider returned no translation.');
    $session->pageTextNotContains('Array');
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $this->translate('Hej', 'sv', 'fi');
    $edit = $this->getSession()->getPage()->find('css', '#translate-results .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->fieldValueEquals('text', 'Hej');
    $session->fieldValueEquals('source', 'sv');
    $session->fieldValueEquals('target', 'fi');
    $session->fieldValueEquals('provider[provider_model]', 'ai_api_explorer_test_translate__tagger');
  }

  /**
   * Tests that a translation exports as JSON and imports again.
   */
  public function testExportAndImport(): void {
    $this->assertImportOffered(self::PATH);

    $this->translate('Good morning', 'en', 'fr');
    $export = $this->exportedRun();
    $this->assertSame('ai_api_explorer_translation', $export['format']);
    $this->assertSame(1, $export['version']);
    $this->assertSame('Good morning', $export['input']['text']);
    $this->assertSame('en', $export['input']['source']);
    $this->assertSame('fr', $export['input']['target']);
    $this->assertArrayNotHasKey('provider', $export['input']);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('text', 'Good morning');
    $session->fieldValueEquals('source', 'en');
    $session->fieldValueEquals('target', 'fr');
    $session->fieldValueEquals('provider[provider_model]', 'ai_api_explorer_test_translate__tagger');

    // A language this site does not offer falls back instead of being shown.
    $this->drupalGet(self::PATH);
    $this->importExport([
      'format' => 'ai_api_explorer_translation',
      'version' => 1,
      'input' => ['text' => 'Hello', 'source' => 'zz-not-a-language', 'target' => 'qq'],
    ]);
    $session->fieldValueEquals('text', 'Hello');
    $session->fieldValueEquals('source', '');
    $session->fieldValueEquals('target', 'de');

    $this->assertBadImportsRejected(self::PATH, 'ai_api_explorer_translation');
  }

}
