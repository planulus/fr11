<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Unit;

use Drupal\ai_eca_interceptor\TagNormalizer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for the shared AI event tag normalizer.
 *
 * The AI module seeds AiProviderRequestBaseEvent::$tags as a plain list, but
 * AiProviderRequestBaseEvent::setTag() — which this module's SetTagAction calls
 * — writes the tag name as an array KEY. A request that already had tags and
 * then had one added through ECA therefore carries both shapes at once, and the
 * previous implementation (`array_is_list($tags) ? $tags : array_keys($tags)`)
 * silently dropped every list-form tag in that case.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
class TagNormalizerTest extends UnitTestCase {

  /**
   * Tests tag normalization across every tag array shape.
   *
   * @param array $tags
   *   The raw tag array as returned by getTags().
   * @param array $expected
   *   The expected normalized list.
   * @param string $message
   *   Assertion message describing the case.
   *
   * @dataProvider tagShapeProvider
   */
  #[DataProvider('tagShapeProvider')]
  public function testNormalize(array $tags, array $expected, string $message): void {
    $this->assertSame($expected, TagNormalizer::normalize($tags), $message);
  }

  /**
   * Data provider for ::testNormalize().
   *
   * @return array<string, array{array, array, string}>
   *   Test cases keyed by description.
   */
  public static function tagShapeProvider(): array {
    return [
      'empty' => [
        [],
        [],
        'An empty tag array normalizes to an empty list.',
      ],
      'plain list' => [
        ['a', 'b'],
        ['a', 'b'],
        'A plain list of tag strings is returned unchanged.',
      ],
      'keyed only' => [
        ['my_tag' => TRUE],
        ['my_tag'],
        'A tag stored by setTag() is recovered from the array key.',
      ],
      'mixed list and keyed' => [
        ['a', 'b', 'my_tag' => TRUE],
        ['a', 'b', 'my_tag'],
        'The regression case: list tags must survive alongside a keyed tag.',
      ],
      'duplicate across shapes' => [
        ['a', 'b', 'a' => TRUE],
        ['a', 'b'],
        'A tag present as both a value and a key is emitted once.',
      ],
      'duplicate within list' => [
        ['a', 'b', 'a'],
        ['a', 'b'],
        'A tag repeated in the list is emitted once, keeping the first.',
      ],
      'non-string list value' => [
        ['a', 123, 'x' => TRUE],
        ['a', 'x'],
        'A non-string value at a list position is not a tag name.',
      ],
      'empty keyed name' => [
        ['a', 'b', '' => TRUE],
        ['a', 'b'],
        'An empty tag name is skipped.',
      ],
      'empty list value' => [
        ['a', '', 'b'],
        ['a', 'b'],
        'An empty string in the list is skipped.',
      ],
      'order: keyed before list' => [
        ['first' => TRUE, 'second'],
        ['first', 'second'],
        'Entries are emitted in the order PHP iterates the source array.',
      ],
    ];
  }

  /**
   * An all-numeric tag name is returned as a string, never as an integer.
   *
   * This is the trap that rules out the obvious de-duplication shortcut
   * (`$out[$name] = TRUE; return array_keys($out);`): PHP casts the string '7'
   * to the integer 7 when used as an array key, so array_keys() would hand the
   * provider an integer where the operation signature promises a string.
   */
  public function testNumericTagNameStaysString(): void {
    // A numeric tag arriving as a list value, twice, so de-duplication runs.
    $result = TagNormalizer::normalize(['7', 'a', '7']);
    $this->assertSame(['7', 'a'], $result);
    $this->assertIsString($result[0], 'The numeric tag name must not be cast to an integer.');
    $this->assertNotSame(7, $result[0]);
  }

  /**
   * A numeric tag name added through setTag() is recovered from the key.
   *
   * PHP casts an all-numeric string array key to an integer, so
   * `$event->setTag('7', TRUE)` leaves `[7 => TRUE]` behind and the string-ness
   * of the name is already gone before the normalizer sees it. The name is
   * recovered from the key and restored as a string, matching what
   * HasTagCondition reports for the same event (array_key_exists('7', [7 => …])
   * is TRUE).
   */
  public function testNumericTagNameFromSetTagIsRecovered(): void {
    $tags = [];
    // Exactly what AiProviderRequestBaseEvent::setTag('7', TRUE) produces.
    $tags['7'] = TRUE;
    $tags[] = 'a';
    // Document the PHP behavior this case exists for.
    $this->assertArrayHasKey(7, $tags);
    $this->assertSame([7, 8], array_keys($tags));

    $result = TagNormalizer::normalize($tags);
    $this->assertSame(['7', 'a'], $result);
    $this->assertIsString($result[0]);
  }

  /**
   * On an integer key with a string value, the VALUE wins over the key.
   *
   * Pins the deliberate precedence documented in TagNormalizer::normalize().
   * Two mutually exclusive origins produce this identical array shape and
   * nothing distinguishes them:
   *
   * - A holey list, e.g. array_filter() over ['a', 'b', 'c'] dropping the
   *   middle entry, leaving [0 => 'a', 2 => 'c'] where 'c' is the tag name.
   * - setTag('7', 'production'), where '7' is the tag name and 'production' is
   *   only its payload — AiProviderRequestBaseEvent::setTag() types its value
   *   as mixed, so a string payload is legal.
   *
   * The implementation prefers the value, so the holey list survives intact
   * and the numeric-name-with-string-payload case loses its name. That trade
   * is intentional: the holey list is the reachable case (SetTagAction always
   * passes TRUE, so it can never produce the other), and flipping the branches
   * would only move the breakage onto the commoner shape. This test exists so
   * the choice is recorded rather than inferred — if it starts failing,
   * someone flipped the precedence.
   */
  public function testStringValueWinsOverIntegerKey(): void {
    // The unreachable-from-this-module case, sacrificed by design: the tag
    // name '7' is lost and the payload is reported instead.
    $this->assertSame(
      ['production'],
      TagNormalizer::normalize([7 => 'production']),
      'A string value wins over its integer key.',
    );

    // The case that precedence protects: a holey list keeps its real names.
    // This is exactly what array_filter() leaves behind on a tag list.
    $holey = array_filter(['a', 'b', 'c'], static fn(string $tag): bool => $tag !== 'b');
    $this->assertSame([0 => 'a', 2 => 'c'], $holey, 'Guard the premise: array_filter() preserves keys.');
    $this->assertSame(
      ['a', 'c'],
      TagNormalizer::normalize($holey),
      'A holey list must normalize to its values, not to its surviving keys.',
    );
  }

  /**
   * The result is always a re-indexed list of strings.
   *
   * The normalized value is passed straight to an AI provider operation method
   * as its third argument, which expects a list.
   */
  public function testResultIsReindexedList(): void {
    $result = TagNormalizer::normalize(['chat', 'skip' => 1.5, 'kept' => TRUE, 'chat']);
    $this->assertSame(['chat', 'skip', 'kept'], $result);
    $this->assertTrue(array_is_list($result), 'The normalized tags must be a list.');
    foreach ($result as $tag) {
      $this->assertIsString($tag);
    }
  }

}
