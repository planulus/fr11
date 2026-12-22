<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit;

use Drupal\Core\Form\FormState;
use Drupal\Tests\UnitTestCase;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\ExplorerUi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the shared helpers that need no Drupal.
 *
 * CSpell:ignore مرحبا
 */
#[Group('ai_api_explorer')]
final class ExplorerHelpersTest extends UnitTestCase {

  /**
   * Builds a PNG chunk; readers here do not check the CRC.
   */
  private static function pngChunk(string $type, string $data): string {
    return pack('N', strlen($data)) . $type . $data . "\0\0\0\0";
  }

  /**
   * Builds the start of a PNG.
   */
  private static function png(int $color_type, bool $trns = FALSE): string {
    return "\x89PNG\r\n\x1a\n"
      . self::pngChunk('IHDR', pack('NN', 4, 4) . chr(8) . chr($color_type) . "\0\0\0")
      . ($trns ? self::pngChunk('tRNS', "\0") : '')
      . self::pngChunk('IDAT', 'data');
  }

  /**
   * Builds a GIF with one frame, with or without a transparent colour.
   */
  private static function gif(bool $transparent): string {
    // A global colour table of two colours.
    $data = 'GIF89a' . pack('vv', 1, 1) . chr(0x80) . "\0\0" . str_repeat("\0", 6);
    // A graphic control extension.
    $data .= "\x21\xF9\x04" . chr($transparent ? 0x01 : 0x00) . "\0\0\0\0";
    // The image descriptor, the minimum code size and one data sub-block.
    $data .= "\x2C" . pack('vvvv', 0, 0, 1, 1) . "\0\x02\x02\x44\x01\0";
    return $data . "\x3B";
  }

  /**
   * Images with and without alpha.
   */
  public static function images(): array {
    $webp = fn (string $chunk, string $data) => 'RIFF' . pack('V', 4 + 8 + strlen($data)) . 'WEBP' . $chunk . pack('V', strlen($data)) . $data;
    $avif = fn (string $extra) => pack('N', 20) . 'ftypavif' . "\0\0\0\0" . 'mif1' . $extra;
    return [
      'png rgba' => [self::png(6), TRUE],
      'png gray alpha' => [self::png(4), TRUE],
      'png rgb' => [self::png(2), FALSE],
      'png palette with tRNS' => [self::png(3, TRUE), TRUE],
      'gif transparent' => [self::gif(TRUE), TRUE],
      'gif opaque' => [self::gif(FALSE), FALSE],
      'webp extended with alpha' => [$webp('VP8X', chr(0x10) . str_repeat("\0", 9)), TRUE],
      'webp extended without alpha' => [$webp('VP8X', str_repeat("\0", 10)), FALSE],
      'webp lossless with alpha' => [$webp('VP8L', "\x2F" . pack('V', 1 << 28)), TRUE],
      'webp lossless without alpha' => [$webp('VP8L', "\x2F" . pack('V', 0)), FALSE],
      'webp lossy' => [$webp('VP8 ', str_repeat("\0", 10)), FALSE],
      'avif with alpha' => [$avif('auxCurn:mpeg:mpegB:cicp:systems:auxiliary:alpha'), TRUE],
      'avif without alpha' => [$avif('ispe'), FALSE],
      'jpeg' => ["\xFF\xD8\xFF\xE0" . str_repeat("\0", 20), FALSE],
      'empty' => ['', FALSE],
    ];
  }

  /**
   * Tests that alpha is found in the headers of each format.
   */
  #[DataProvider('images')]
  public function testHasAlpha(string $data, bool $expected): void {
    $this->assertSame($expected, ExplorerUi::hasAlpha($data));
  }

  /**
   * Returns keys that depend on the model, as an explorer would.
   */
  public static function modelKeys(string $provider_id, string $model_id): array {
    return $model_id === 'voice-model' ? ['voice_id'] : [];
  }

  /**
   * Tests that a provider element leaves out the settings an explorer owns.
   */
  public function testOwnedProviderSettings(): void {
    $element = [
      '#parents' => ['provider'],
      '#aie_owned_keys' => ['size'],
      '#aie_owned_keys_callback' => [self::class, 'modelKeys'],
      'provider_model' => ['#ajax' => ['callback' => 'core']],
      'config' => [
        '#type' => 'details',
        '#id' => 'edit-provider-config',
        '#title' => 'Configuration',
        'size' => ['#type' => 'select'],
        'voice_id' => ['#type' => 'select'],
        'temperature' => ['#type' => 'number'],
      ],
    ];
    $form_state = (new FormState())->setUserInput(['provider' => ['provider_model' => 'acme__voice-model']]);
    // The callback changes the element it gets, so it gets a copy.
    $process = function (array $element) use ($form_state): array {
      $complete_form = [];
      return AiApiExplorerPluginBase::processOwnedSettings($element, $form_state, $complete_form);
    };
    $processed = $process($element);
    $this->assertSame([AiApiExplorerPluginBase::class, 'ajaxOwnedSettings'], $processed['provider_model']['#ajax']['callback']);
    $this->assertFalse($processed['config']['size']['#access']);
    $this->assertFalse($processed['config']['voice_id']['#access']);
    $this->assertArrayNotHasKey('#access', $processed['config']['temperature']);
    $this->assertSame('details', $processed['config']['#type']);

    // Without other settings, the Configuration box goes, but keeps its ID
    // for the AJAX replacement.
    unset($element['config']['temperature']);
    $form_state->setUserInput(['provider' => ['provider_model' => 'acme__other']]);
    $processed = $process($element);
    $this->assertArrayNotHasKey('#access', $processed['config']['voice_id']);
    $this->assertSame('details', $processed['config']['#type']);
    $element['config']['voice_id']['#access'] = FALSE;
    $processed = $process($element);
    $this->assertSame('container', $processed['config']['#type']);
    $this->assertSame('edit-provider-config', $processed['config']['#attributes']['id']);
    $this->assertArrayNotHasKey('#title', $processed['config']);
  }

  /**
   * Durations that read right at the minute boundaries.
   */
  public static function durationProvider(): array {
    return [
      'nothing' => [NULL, ''],
      'zero' => [0, '0.00 s'],
      'sub second' => [330, '0.33 s'],
      'under ten seconds' => [9994, '9.99 s'],
      'rounds up to ten seconds' => [9999, '10.0 s'],
      'ten seconds' => [10000, '10.0 s'],
      'seconds' => [12345, '12.3 s'],
      'rounds up within a minute' => [59940, '59.9 s'],
      'rounds up to a minute' => [59960, '1 min 0 s'],
      'one minute' => [60000, '1 min 0 s'],
      'minute and seconds' => [64000, '1 min 4 s'],
      'rounds up to the next minute' => [119600, '2 min 0 s'],
      'many minutes' => [3725000.4, '62 min 5 s'],
    ];
  }

  /**
   * Tests that a duration never shows 60 seconds.
   */
  #[DataProvider('durationProvider')]
  public function testDuration(int|float|null $milliseconds, string $expected): void {
    $this->assertSame($expected, ExplorerUi::duration($milliseconds));
  }

  /**
   * Tests that a text is wrapped in the two isolate characters.
   */
  public function testIsolate(): void {
    $this->assertSame("\u{2068}ab\u{2069}", ExplorerUi::isolate('ab'));
    $this->assertSame("\u{2068}مرحبا.\u{2069}", ExplorerUi::isolate('مرحبا.'));
    // Nothing to isolate, so nothing is added.
    $this->assertSame('', ExplorerUi::isolate(''));
  }

  /**
   * Language codes and the direction they give.
   */
  public static function languageDirectionProvider(): array {
    return [
      'arabic' => ['ar', 'rtl'],
      'hebrew' => ['he', 'rtl'],
      'farsi' => ['fa', 'rtl'],
      'urdu' => ['ur', 'rtl'],
      'english' => ['en', 'ltr'],
      'german' => ['de', 'ltr'],
      'region falls back to the language' => ['pt-pt', 'ltr'],
      'region of a right to left language' => ['ar-EG', 'rtl'],
      'unknown code' => ['klingon', NULL],
      'nothing' => ['', NULL],
    ];
  }

  /**
   * Tests the direction of a language code.
   */
  #[DataProvider('languageDirectionProvider')]
  public function testLanguageDirection(string $code, ?string $expected): void {
    $this->assertSame($expected, ExplorerUi::languageDirection($code));
  }

}
