<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit\CodeExample;

use Drupal\Tests\UnitTestCase;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\TranslateText\TranslateTextInput;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\CodeExample\PhpExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the PHP exporter and the code example builder.
 */
#[Group('ai_api_explorer')]
final class CodeExampleTest extends UnitTestCase {

  /**
   * Values that must survive a round trip through PHP.
   */
  public static function valueProvider(): array {
    return [
      'plain' => ['Hello'],
      'quotes' => ["It's \"quoted\""],
      'backslashes' => ['C:\\path\\to\\file \\\' end\\'],
      'dollar and braces' => ['$var {$other} ${x}'],
      'php tags and html' => ["<?php echo 1; ?> <b>bold</b> </script>"],
      'newlines and unicode' => ["Line one\nLine two\r\n\tÄnderung ✓"],
      'empty' => [''],
      'int' => [42],
      'smallest int' => [PHP_INT_MIN],
      'largest int' => [PHP_INT_MAX],
      'negative float' => [-2.5],
      'tiny float' => [1.0E-10],
      'true in list' => [[TRUE, FALSE, NULL]],
      'quoted keys' => [["it's" => 1, 'back\\slash' => 2]],
      'float' => [0.1],
      'whole float' => [2.0],
      'bool' => [FALSE],
      'null' => [NULL],
      'list' => [['de', 'nl', "it's"]],
      'nested' => [['name' => 'product', 'schema' => ['type' => 'object', 'required' => ['a', 'b']], 'strict' => TRUE]],
      'long list' => [array_fill(0, 20, 'a long-ish value')],
      'empty array' => [[]],
      'numeric keys' => [[3 => 'three', 7 => 'seven']],
    ];
  }

  /**
   * Tests that exported values are valid PHP that evaluates to the value.
   */
  #[DataProvider('valueProvider')]
  public function testExportRoundTrip(mixed $value): void {
    $export = PhpExporter::export($value);
    $this->assertNull(CodeExample::parseError('$value = ' . $export . ';'));
    // phpcs:ignore Drupal.Functions.DiscouragedFunctions.Discouraged
    $this->assertSame($value, eval('return ' . $export . ';'));
  }

  /**
   * Tests that floats keep their value with a lower serialize_precision.
   */
  public function testFloatIgnoresSerializePrecision(): void {
    $precision = ini_get('serialize_precision');
    ini_set('serialize_precision', '14');
    try {
      foreach ([0.1 + 0.2, 1 / 3, -2.5, 1.0E+25] as $value) {
        // phpcs:ignore Drupal.Functions.DiscouragedFunctions.Discouraged
        $this->assertSame($value, eval('return ' . PhpExporter::export($value) . ';'));
      }
      $this->assertSame('0.30000000000000004', PhpExporter::export(0.1 + 0.2));
      $this->assertSame('14', ini_get('serialize_precision'), 'The site setting is restored.');
    }
    finally {
      ini_set('serialize_precision', (string) $precision);
    }
  }

  /**
   * Tests that a negative number after a minus stays a subtraction.
   */
  public function testNegativeAfterMinus(): void {
    $code = (new CodeExample())
      ->line('$a = 1-@0;', -1)
      ->line('$b = 1-@0;', -2.5)
      ->line('$c = 1-@0;', PHP_INT_MIN)
      ->line('$d = @0 - @1;', -1, 2)
      ->line('$e = 1-@0;', 3)
      ->render();

    $this->assertNull(CodeExample::parseError($code));
    $this->assertStringContainsString('$a = 1-(-1);', $code);
    $this->assertStringContainsString('$b = 1-(-2.5);', $code);
    $this->assertStringContainsString('$c = 1-PHP_INT_MIN;', $code);
    $this->assertStringContainsString('$d = -1 - 2;', $code);
    $this->assertStringContainsString('$e = 1-3;', $code);
    // phpcs:ignore Drupal.Functions.DiscouragedFunctions.Discouraged
    $this->assertSame(2, eval(str_replace('$a = ', 'return ', strtok($code, "\n"))));
  }

  /**
   * Tests that objects are refused.
   */
  public function testExportRefusesObjects(): void {
    $this->expectException(\InvalidArgumentException::class);
    PhpExporter::export(['file' => new \stdClass()]);
  }

  /**
   * Tests building and rendering an example.
   */
  public function testBuilder(): void {
    $text = "It's a \\ test with \$money";
    $code = (new CodeExample())
      ->use(TranslateTextInput::class, '\\' . TranslateTextInput::class)
      ->provider('google_translate', ['temperature' => 0.2])
      ->comment("NULL lets the provider\ndetect the source language.")
      ->line('$input = new TranslateTextInput(@0, @1, @2);', $text, NULL, 'de')
      ->blank()
      ->line('$output = $provider->translateText($input, @0, @1);', 'nmt', ['my_module'])
      ->file(ImageFile::class, 'photo.png', 'image/png', 'image')
      ->render();

    $this->assertNull(CodeExample::parseError($code));
    $this->assertStringStartsWith("use Drupal\\ai\\OperationType\\GenericType\\ImageFile;\nuse Drupal\\ai\\OperationType\\TranslateText\\TranslateTextInput;\n\n", $code);
    $this->assertStringContainsString("\$provider = \\Drupal::service('ai.provider')->createInstance('google_translate');", $code);
    $this->assertStringContainsString("\$provider->setConfiguration([\n  'temperature' => 0.2,\n]);", $code);
    $this->assertStringContainsString("// NULL lets the provider detect the source language.", $code);
    $this->assertStringContainsString("\$input = new TranslateTextInput('It\\'s a \\\\ test with \$money', NULL, 'de');", $code);
    $this->assertStringContainsString("\$output = \$provider->translateText(\$input, 'nmt', ['my_module']);", $code);
    $this->assertStringContainsString("\$image = new ImageFile(file_get_contents('path/to/photo.png'), 'image/png', 'photo.png');", $code);
    $this->assertSame(1, substr_count($code, 'TranslateTextInput;'));
  }

  /**
   * Tests that nested arrays in indented lines keep their indentation.
   */
  public function testIndentedArray(): void {
    $code = (new CodeExample())
      ->line('$input = new ChatInput([')
      ->line('  new ChatMessage(@0, @1, [], @2),', 'user', 'Hi', ['a' => ['b' => 1]])
      ->line(']);')
      ->render();
    $this->assertNull(CodeExample::parseError($code));
    $this->assertStringContainsString("  new ChatMessage('user', 'Hi', [], [\n    'a' => [\n      'b' => 1,\n    ],\n  ]),", $code);
  }

  /**
   * Tests that a missing argument is an error, not silent output.
   */
  public function testMissingArgument(): void {
    $this->expectException(\InvalidArgumentException::class);
    (new CodeExample())->line('$a = @1;', 'only one');
  }

  /**
   * Tests the parse check.
   */
  public function testParseError(): void {
    $this->assertNull(CodeExample::parseError('$a = 1;'));
    $this->assertNotNull(CodeExample::parseError('$a = ;'));
  }

  /**
   * Tests that a comment from user text cannot end the PHP code.
   */
  public function testCommentCannotClosePhp(): void {
    $code = (new CodeExample())
      ->comment("Stop here ?> <b>not code</b>\r\nnext line ?>")
      ->line('$a = @0;', 'after the comment')
      ->render();

    $this->assertNull(CodeExample::parseError($code));
    $this->assertStringNotContainsString('?>', $code);
    $this->assertStringContainsString("// Stop here ? > <b>not code</b> next line ? >\n", $code);
    foreach (token_get_all('<?php ' . $code) as $token) {
      if (is_array($token)) {
        $this->assertNotSame(T_CLOSE_TAG, $token[0], 'The comment does not close the PHP tag.');
        $this->assertNotSame(T_INLINE_HTML, $token[0], 'Nothing after the comment is inline HTML.');
      }
    }
  }

}
