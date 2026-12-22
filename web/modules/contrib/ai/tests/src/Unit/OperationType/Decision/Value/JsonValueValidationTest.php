<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision\Value;

use Drupal\ai\OperationType\Decision\Value\JsonValueValidation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks that inspected content is safe to encode without hidden conversions.
 *
 * @group ai
 */
#[Group('ai')]
class JsonValueValidationTest extends TestCase {

  /**
   * Valid structured data retains its types and characters.
   */
  public function testValidDataIsUnchanged(): void {
    $value = ['text' => "Original\ntext", 'list' => [NULL, TRUE, FALSE, 1, 1.5, [], ['01' => 'Value']]];
    $original = $value;
    JsonValueValidation::validate($value);
    $this->assertSame($original, $value);
  }

  /**
   * Values outside the JSON data contract fail explicitly.
   *
   * @dataProvider invalidValues
   */
  #[DataProvider('invalidValues')]
  public function testInvalidData(mixed $value): void {
    $this->expectException(\InvalidArgumentException::class);
    JsonValueValidation::validate(['nested' => $value]);
  }

  /**
   * Provides malformed strings, numbers and recursive arrays.
   */
  public static function invalidValues(): array {
    $recursive = [];
    $recursive['self'] = &$recursive;
    return [
      'object' => [(object) ['text' => 'Hidden']],
      'infinity' => [INF],
      'not a number' => [NAN],
      'invalid UTF-8 value' => ["\xFF"],
      'invalid UTF-8 key' => [["\xFF" => 'Value']],
      'recursive array' => [$recursive],
    ];
  }

  /**
   * Reject custom serializers before they can execute or introduce content.
   */
  public function testSerializerIsNeverCalled(): void {
    $value = new class implements \JsonSerializable {

      /**
       * {@inheritdoc}
       */
      public function jsonSerialize(): mixed {
        throw new \LogicException('Serialization must not run.');
      }

    };
    $this->expectException(\InvalidArgumentException::class);
    JsonValueValidation::validate(['nested' => $value]);
  }

  /**
   * Resources cannot silently disappear from inspected content.
   */
  public function testResourceIsRejected(): void {
    $resource = fopen('php://memory', 'r');
    try {
      $this->expectException(\InvalidArgumentException::class);
      JsonValueValidation::validate(['nested' => $resource]);
    }
    finally {
      fclose($resource);
    }
  }

}
