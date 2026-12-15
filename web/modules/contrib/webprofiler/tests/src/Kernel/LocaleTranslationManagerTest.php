<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\webprofiler\StringTranslation\TraceableTranslationInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the translation manager of WebProfiler together with Locale.
 *
 * @group webprofiler
 * @see https://www.drupal.org/project/webprofiler/issues/3579681
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
class LocaleTranslationManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'tracer',
  ];

  /**
   * Tests the translation manager when Locale is enabled first.
   */
  public function testLocaleEnabledBeforeWebprofiler(): void {
    $this->enableModules(['language', 'locale']);
    $this->enableModules(['webprofiler']);

    $this->assertTranslationManager();
  }

  /**
   * Tests the translation manager when WebProfiler is enabled first.
   */
  public function testLocaleEnabledAfterWebprofiler(): void {
    $this->enableModules(['webprofiler']);
    $this->enableModules(['language', 'locale']);

    $this->assertTranslationManager();
  }

  /**
   * Asserts that the translation manager traces strings and keeps plurals.
   */
  private function assertTranslationManager(): void {
    if (!\class_exists('Drupal\locale\TranslationManager')) {
      $this->markTestSkipped('Locale does not provide a translation manager on this core version.');
    }

    // Polish uses a third plural form for counts such as 5 and 25.
    $formula = [];
    for ($n = 0; $n < 200; $n++) {
      $last_digit = $n % 10;
      $last_two_digits = $n % 100;
      $formula[$n] = match (TRUE) {
        $n === 1 => 0,
        $last_digit >= 2 && $last_digit <= 4 && ($last_two_digits < 10 || $last_two_digits >= 20) => 1,
        default => 2,
      };
    }
    $formula['default'] = 2;
    $this->container->get('locale.plural.formula')->setPluralFormula('pl', 3, $formula);

    $translation = $this->container->get('string_translation');
    $forms = "1 item\x03@count items (few)\x03@count items (many)";
    self::assertSame('@count items (few)', $translation->selectPluralForm(3, $forms, 'pl'));
    self::assertSame('@count items (many)', $translation->selectPluralForm(5, $forms, 'pl'));

    self::assertInstanceOf(TraceableTranslationInterface::class, $translation);
    $translation->translateString($translation->translate('Untranslated test string'));
    self::assertArrayHasKey('Untranslated test string', $translation->getUntranslated());
  }

}
