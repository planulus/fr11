<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

// cspell:ignore ähnlich héllo -- non-ASCII fixtures for the byte-count tests.
use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\TextOutput;
use PHPUnit\Framework\TestCase;

/**
 * Tests the TextOutput node processor.
 *
 * TextOutput has NO throw statements: `Json::encode()` (Drupal's wrapper,
 * distinct from the `\RuntimeException`-free `Drupal\Component\Serialization
 * \Json`) returns FALSE rather than throwing on an unencodable value, and
 * that FALSE is itself scalar, so it is cast to the empty string by the
 * trailing coercion rather than escaping as an error. There is no
 * error-edge contract to bind to RT-ERR here.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(TextOutput::class)]
class TextOutputTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a TextOutput processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\TextOutput
   *   The processor instance.
   */
  private function createProcessor(): TextOutput {
    return new TextOutput([], 'text_output', ['id' => 'text_output']);
  }

  /**
   * Type-narrows a string-valued key of a process() payload.
   *
   * @param array<string, mixed> $result
   *   The process() return value.
   * @param string $key
   *   The key to narrow.
   *
   * @return string
   *   The narrowed value.
   */
  private function stringOf(array $result, string $key): string {
    $value = $result[$key];
    $this->assertIsString($value);
    return $value;
  }

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = TextOutput::create($container, [], 'text_output', ['id' => 'text_output']);
    $this->assertInstanceOf(TextOutput::class, $processor);
  }

  /**
   * Tests a missing "text" parameter defaults to an empty string.
   */
  public function testMissingTextDefaultsToEmptyString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame('', $result['text']);
    $this->assertSame(0, $result['length']);
  }

  /**
   * Tests an explicit empty string is also treated as "no text".
   *
   * The guard is `$textParam !== NULL && $textParam !== ""`, so an
   * explicit "" takes the same path as an absent parameter.
   */
  public function testExplicitEmptyStringDefaultsToEmptyString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => '']));

    $this->assertSame('', $result['text']);
  }

  /**
   * Tests a plain string passes through unchanged.
   */
  public function testPlainStringPassesThroughUnchanged(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => 'hello world']));

    $this->assertSame('hello world', $result['text']);
    $this->assertSame(11, $result['length']);
  }

  /**
   * Tests a numeric scalar is coerced to its string representation.
   */
  public function testNumericScalarCoercedToString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => 12345]));

    $this->assertSame('12345', $result['text']);
    $this->assertSame(5, $result['length']);
  }

  /**
   * Tests an array input is JSON-encoded via Drupal's Json::encode().
   *
   * That helper HTML-escapes several characters (JSON_HEX_TAG among them),
   * so "<" becomes the escaped "<" rather than surviving verbatim.
   */
  public function testArrayInputIsJsonEncodedWithHtmlEscaping(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => ['a' => '<b>']]));

    $text = $this->stringOf($result, 'text');
    $this->assertSame(['a' => '<b>'], json_decode($text, TRUE));
    $this->assertStringContainsString('u003C', $text);
  }

  /**
   * Tests an object input is also routed through the JSON-encode branch.
   *
   * Documented note: the later `$text instanceof \Stringable` allowance is
   * unreachable for any object input, because every object — Stringable or
   * not — is already intercepted by the preceding `is_object($text)` check
   * and converted to a string by `Json::encode()` first.
   */
  public function testObjectInputIsJsonEncoded(): void {
    $processor = $this->createProcessor();
    $object = new \stdClass();
    $object->greeting = 'hi';

    $result = $processor->process(new ParameterBag(['text' => $object]));

    $this->assertSame(['greeting' => 'hi'], json_decode($this->stringOf($result, 'text'), TRUE));
  }

  /**
   * Tests an array Json::encode() cannot serialize degrades to "".
   *
   * An array containing NAN fails json_encode() (JSON_ERROR_INF_OR_NAN), so
   * Json::encode() returns FALSE. FALSE is itself scalar, so the trailing
   * `(string) $text` coercion casts it to the empty string rather than
   * leaving the failure detectable.
   */
  public function testUnencodableArrayDegradesToEmptyString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => ['x' => NAN]]));

    $this->assertSame('', $result['text']);
  }

  /**
   * Tests text longer than maxLength is truncated with a trailing ellipsis.
   */
  public function testTextLongerThanMaxLengthIsTruncated(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => 'abcdefghij', 'maxLength' => 5]));

    $this->assertSame('abcde...', $result['text']);
    $this->assertSame(8, $result['length']);
  }

  /**
   * Tests text exactly at maxLength is not truncated.
   */
  public function testTextExactlyAtMaxLengthIsNotTruncated(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => 'abcde', 'maxLength' => 5]));

    $this->assertSame('abcde', $result['text']);
    $this->assertSame(5, $result['length']);
  }

  /**
   * Tests a missing maxLength falls back to the default of 1000.
   */
  public function testMissingMaxLengthFallsBackToDefault(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => str_repeat('a', 1001)]));

    $this->assertSame(1003, $result['length']);
    $this->assertStringEndsWith('...', $this->stringOf($result, 'text'));
  }

  /**
   * Tests maxLength accepts a value far above the retired 10000 ceiling.
   *
   * The schema used to declare `maximum: 10000`, which
   * `FlowDropSchemaFormBuilder` turns into both a `#max` on the config field
   * and a validation error. An author whose text genuinely ran longer — a
   * scraped page handed to an agent, say — had no way to raise the cap past
   * it. Nothing bounds the value now.
   */
  public function testMaxLengthAcceptsValueAboveRetiredCeiling(): void {
    $processor = $this->createProcessor();
    $text = str_repeat('a', 50000);
    $result = $processor->process(new ParameterBag(['text' => $text, 'maxLength' => 100000]));

    $this->assertSame($text, $result['text']);
    $this->assertSame(50000, $result['length']);
  }

  /**
   * Pins the cap to BYTES rather than code points.
   *
   * "ä" occupies two bytes in UTF-8, so a 3-byte cap admits "äh" where a
   * 3-code-point cap would have admitted "ähn". Byte counting is not the unit
   * `conventions.md` calls for, but sites run against this cap in production
   * today and recounting it would silently change what they emit. Pinned so
   * the behaviour cannot drift unnoticed.
   */
  public function testTruncationCountsBytesNotCodePoints(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => 'ähnlich', 'maxLength' => 3]));

    $this->assertSame('äh...', $result['text']);
  }

  /**
   * Tests a cap inside a multibyte sequence backs off to a character boundary.
   *
   * The cap counts bytes, but the cut must never split a character: the
   * truncated text becomes a session message, and a utf8mb4 column refuses a
   * lone lead byte with MySQL 1366 "Incorrect string value" (#3592446). For
   * every offset inside a 3-byte "█" (U+2588) and a 4-byte "😀" (U+1F600) the
   * output is valid UTF-8, no longer than the cap plus the "..." marker, and
   * ends with the last complete character before the cap.
   *
   * @param string $text
   *   The input text.
   * @param int $maxLength
   *   The byte cap.
   * @param string $expected
   *   The expected output.
   */
  #[DataProvider('multibyteBoundaryProvider')]
  public function testTruncationNeverSplitsMultibyteCharacter(string $text, int $maxLength, string $expected): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => $text, 'maxLength' => $maxLength]));

    $out = $this->stringOf($result, 'text');
    $this->assertSame($expected, $out);
    $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
    $this->assertLessThanOrEqual($maxLength + 3, strlen($out));
    $this->assertSame(strlen($out), $result['length']);
  }

  /**
   * Byte caps landing on bytes 1, 2 and 3 of a 3-byte and a 4-byte character.
   *
   * @return array<string, array{string, int, string}>
   *   Input, cap, expected output.
   */
  public static function multibyteBoundaryProvider(): array {
    // "a" (1 byte) then "█" (3 bytes, E2 96 88) ×3: 10 bytes total.
    $blocks = 'a' . str_repeat("\u{2588}", 3);
    // "a" then "😀" (4 bytes, F0 9F 98 80) ×2: 9 bytes total.
    $emoji = 'a' . str_repeat("\u{1F600}", 2);
    return [
      '3-byte char, cap after its 1st byte' => [$blocks, 2, 'a...'],
      '3-byte char, cap after its 2nd byte' => [$blocks, 3, 'a...'],
      '3-byte char, cap on its boundary' => [$blocks, 4, "a\u{2588}..."],
      '3-byte char, cap inside the 2nd char' => [$blocks, 5, "a\u{2588}..."],
      '3-byte char, cap on bench-shaped 7 of 10' => [$blocks, 7, "a\u{2588}\u{2588}..."],
      '4-byte char, cap after its 1st byte' => [$emoji, 2, 'a...'],
      '4-byte char, cap after its 2nd byte' => [$emoji, 3, 'a...'],
      '4-byte char, cap after its 3rd byte' => [$emoji, 4, 'a...'],
      '4-byte char, cap on its boundary' => [$emoji, 5, "a\u{1F600}..."],
      'cap of 1 on a leading 2-byte char' => ['ähnlich', 1, '...'],
    ];
  }

  /**
   * Pins "length" to the byte count rather than the character count.
   *
   * It agrees with a character count only for ASCII: "héllo" is five
   * characters but six bytes. (That "length" also counts an appended
   * truncation "..." is already pinned by
   * ::testTextLongerThanMaxLengthIsTruncated.)
   */
  public function testLengthCountsBytesNotCharacters(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => 'héllo']));

    $this->assertSame(6, $result['length']);
  }

  /**
   * Tests the parameter schema declares the format enum and no upper bound.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame(1000, $this->assertArrayPath($schema, 'properties.maxLength.default'));
    $this->assertSame(1, $this->assertArrayPath($schema, 'properties.maxLength.minimum'));
    $this->assertArrayNotHasKey('maximum', $this->assertArrayPathArray($schema, 'properties.maxLength'));
    $this->assertSame(['plain', 'html', 'markdown'], $this->assertArrayPath($schema, 'properties.format.enum'));
    $this->assertSame('plain', $this->assertArrayPath($schema, 'properties.format.default'));
  }

  /**
   * Tests the output schema declares "text" and "length".
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('text', $properties);
    $this->assertArrayHasKey('length', $properties);
    $this->assertSame('integer', $this->assertArrayPath($schema, 'properties.length.type'));
  }

}
