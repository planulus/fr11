<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the translations panel with and without the Locale module.
 *
 * @group webprofiler
 * @see https://www.drupal.org/project/webprofiler/issues/3579680
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
class TranslationsPanelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'tracer',
    'webprofiler',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setSetting('locale_custom_strings_en', [
      '' => ['Translated test string' => 'Translation of the test string'],
    ]);
  }

  /**
   * Tests that the panel lists the strings without links when Locale is off.
   */
  public function testPanelWithoutLocale(): void {
    $panel = $this->buildPanel();

    $translated = $panel['#tabs'][0]['content']['#data'];
    self::assertCount(2, $translated['#header']);
    self::assertSame(
      ['Translated test string', 'Translation of the test string'],
      $translated['#rows']['Translated test string'],
    );

    $untranslated = $panel['#tabs'][1]['content']['#data'];
    self::assertCount(1, $untranslated['#header']);
    self::assertSame(
      ['Untranslated test string'],
      $untranslated['#rows']['Untranslated test string'],
    );
  }

  /**
   * Tests that the panel links each string to the Locale translation page.
   */
  public function testPanelWithLocale(): void {
    $this->enableModules(['language', 'locale']);
    $this->container->get('router.builder')->rebuild();

    $panel = $this->buildPanel();

    $translated = $panel['#tabs'][0]['content']['#data'];
    self::assertCount(3, $translated['#header']);
    $row = $translated['#rows']['Translated test string'];
    self::assertSame('Translation of the test string', $row[1]);
    self::assertStringEndsWith(
      '/admin/config/regional/translate?string=Translated%20test%20string',
      $row[2]['data']['#context']['link'],
    );

    $untranslated = $panel['#tabs'][1]['content']['#data'];
    self::assertCount(2, $untranslated['#header']);
    $row = $untranslated['#rows']['Untranslated test string'];
    self::assertStringEndsWith(
      '/admin/config/regional/translate?string=Untranslated%20test%20string',
      $row[1]['data']['#context']['link'],
    );
  }

  /**
   * Translates two test strings and builds the translations panel.
   *
   * @return array<string, mixed>
   *   The render array of the panel.
   */
  private function buildPanel(): array {
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $translation */
    $translation = $this->container->get('string_translation');
    /** @var \Drupal\webprofiler\DataCollector\TranslationsDataCollector $collector */
    $collector = $this->container->get('webprofiler.translations');

    $translation->translateString($translation->translate('Translated test string'));
    $translation->translateString($translation->translate('Untranslated test string'));

    $collector->collect(Request::create('/'), new Response());

    return $collector->getPanel();
  }

}
