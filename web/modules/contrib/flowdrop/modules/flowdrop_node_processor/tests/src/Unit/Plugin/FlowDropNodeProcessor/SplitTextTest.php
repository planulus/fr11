<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\SplitText;
use PHPUnit\Framework\TestCase;

/**
 * Tests the SplitText node processor.
 *
 * SplitText has NO throw statements: chunkSize/separator/text are all
 * coerced with permissive defaults (max(1, ...) for size, fallback " " for
 * a non-string/empty separator, "" for a non-scalar text), and an unknown
 * "method" simply falls through the switch leaving $chunks = []. The error
 * contract is silent in-band degrade, never \RuntimeException.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(SplitText::class)]
class SplitTextTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a SplitText processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\SplitText
   *   The processor instance.
   */
  private function createProcessor(): SplitText {
    return new SplitText([], 'split_text', ['id' => 'split_text']);
  }

  // -----------------------------------------------------------------------
  // words (default method).
  // -----------------------------------------------------------------------

  /**
   * Tests words is the default method when omitted.
   */
  public function testWordsIsDefaultMethod(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => 'a b c']));

    $this->assertSame('words', $result['method']);
  }

  /**
   * Tests words splitting chunks by chunkSize word count.
   */
  public function testWordsChunkedBySize(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'one two three four five',
      'method' => 'words',
      'chunkSize' => 2,
    ]));

    $this->assertSame(['one two', 'three four', 'five'], $result['chunks']);
    $this->assertSame(3, $result['total_chunks']);
  }

  /**
   * Tests words splitting with a custom separator.
   */
  public function testWordsCustomSeparator(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'one,two,three,four',
      'method' => 'words',
      'chunkSize' => 2,
      'separator' => ',',
    ]));

    $this->assertSame(['one,two', 'three,four'], $result['chunks']);
  }

  /**
   * Tests an empty text still yields a single (empty) chunk.
   *
   * Explode() on an empty string yields [""], so array_chunk still produces
   * one chunk containing that single empty element.
   */
  public function testWordsEmptyTextYieldsOneEmptyChunk(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => '',
      'method' => 'words',
    ]));

    $this->assertSame([''], $result['chunks']);
    $this->assertSame(1, $result['total_chunks']);
  }

  /**
   * Tests a separator that does not appear in the text yields one chunk.
   */
  public function testWordsSeparatorNotPresentYieldsOneChunk(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'nodelimiterhere',
      'method' => 'words',
      'separator' => ',',
      'chunkSize' => 100,
    ]));

    $this->assertSame(['nodelimiterhere'], $result['chunks']);
    $this->assertSame(1, $result['total_chunks']);
  }

  /**
   * Tests a trailing separator produces a final empty-word element.
   */
  public function testWordsTrailingSeparatorYieldsEmptyElement(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'a b ',
      'method' => 'words',
      'chunkSize' => 100,
    ]));

    $this->assertSame(['a b '], $result['chunks']);
  }

  // -----------------------------------------------------------------------
  // characters.
  // -----------------------------------------------------------------------

  /**
   * Tests characters splitting into fixed-size chunks.
   */
  public function testCharactersChunkedBySize(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'abcdefgh',
      'method' => 'characters',
      'chunkSize' => 3,
    ]));

    $this->assertSame(['abc', 'def', 'gh'], $result['chunks']);
    $this->assertSame(3, $result['total_chunks']);
  }

  /**
   * Tests characters on empty text yields no chunks (str_split edge case).
   *
   * Str_split('', n) returns [] in PHP 8, distinct from words' [''].
   */
  public function testCharactersEmptyTextYieldsNoChunks(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => '',
      'method' => 'characters',
      'chunkSize' => 5,
    ]));

    $this->assertSame([], $result['chunks']);
    $this->assertSame(0, $result['total_chunks']);
  }

  // -----------------------------------------------------------------------
  // sentences.
  // -----------------------------------------------------------------------

  /**
   * Tests sentences splitting on ./!/? boundaries.
   *
   * Preg_split() on "/[.!?]+/" strips the punctuation but keeps whatever
   * whitespace preceded the NEXT sentence as part of it (e.g. " How are
   * you"), so re-joining with ". " doubles that space. With chunkSize=100
   * (larger than the sentence count) all sentences land in one chunk.
   */
  public function testSentencesSplitOnPunctuation(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'Hello there. How are you? Fine!',
      'method' => 'sentences',
      'chunkSize' => 100,
    ]));

    $this->assertSame(['Hello there.  How are you.  Fine.'], $result['chunks']);
  }

  /**
   * Tests sentences chunked by chunkSize sentence count.
   *
   * ChunkSize bounds the RAW preg_split() segments (which retain their
   * leading whitespace), not the human-readable sentences, so the second
   * chunk carries the space that preceded "Three".
   */
  public function testSentencesChunkedBySize(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'One. Two. Three. Four.',
      'method' => 'sentences',
      'chunkSize' => 2,
    ]));

    $this->assertSame(['One.  Two.', ' Three.  Four.'], $result['chunks']);
    $this->assertSame(2, $result['total_chunks']);
  }

  /**
   * Tests text with no sentence-ending punctuation yields no sentences.
   *
   * PREG_SPLIT_NO_EMPTY drops the sole (non-terminated) segment because
   * preg_split on text with no delimiter match still returns the whole
   * string as one non-empty piece — so this actually yields one sentence.
   * Verifies the boundary explicitly rather than assuming.
   */
  public function testSentencesNoPunctuationStillYieldsOneSentence(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'no terminal punctuation here',
      'method' => 'sentences',
      'chunkSize' => 100,
    ]));

    $this->assertSame(['no terminal punctuation here.'], $result['chunks']);
  }

  /**
   * Tests an empty text yields no sentences at all.
   */
  public function testSentencesEmptyTextYieldsNoChunks(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => '',
      'method' => 'sentences',
    ]));

    $this->assertSame([], $result['chunks']);
    $this->assertSame(0, $result['total_chunks']);
  }

  // -----------------------------------------------------------------------
  // paragraphs.
  // -----------------------------------------------------------------------

  /**
   * Tests paragraphs splitting on blank-line boundaries.
   *
   * ChunkSize=1 keeps each paragraph as its own chunk so the split is
   * directly observable; a larger chunkSize (see
   * testParagraphsChunkedBySize()) re-joins multiple paragraphs with
   * "\n\n", which for a 100-size chunk on 3 paragraphs reconstitutes
   * something close to the original text — chunking, not splitting, is
   * chunkSize's real job here.
   */
  public function testParagraphsSplitOnBlankLines(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "First paragraph.\n\nSecond paragraph.\n\nThird.",
      'method' => 'paragraphs',
      'chunkSize' => 1,
    ]));

    $this->assertSame(['First paragraph.', 'Second paragraph.', 'Third.'], $result['chunks']);
    $this->assertSame(3, $result['total_chunks']);
  }

  /**
   * Tests paragraphs chunked by chunkSize paragraph count.
   */
  public function testParagraphsChunkedBySize(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "One.\n\nTwo.\n\nThree.\n\nFour.",
      'method' => 'paragraphs',
      'chunkSize' => 2,
    ]));

    $this->assertSame(["One.\n\nTwo.", "Three.\n\nFour."], $result['chunks']);
    $this->assertSame(2, $result['total_chunks']);
  }

  /**
   * Tests a single-paragraph text (no blank-line separator) yields one chunk.
   */
  public function testParagraphsNoSeparatorYieldsOneChunk(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "Just one paragraph, no blank lines.",
      'method' => 'paragraphs',
    ]));

    $this->assertSame(['Just one paragraph, no blank lines.'], $result['chunks']);
  }

  /**
   * Tests an empty text yields no paragraphs at all.
   */
  public function testParagraphsEmptyTextYieldsNoChunks(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => '',
      'method' => 'paragraphs',
    ]));

    $this->assertSame([], $result['chunks']);
  }

  // -----------------------------------------------------------------------
  // unknown method.
  // -----------------------------------------------------------------------

  /**
   * Tests an unknown method falls through the switch to no chunks.
   */
  public function testUnknownMethodYieldsNoChunks(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'some text',
      'method' => 'not_a_real_method',
    ]));

    $this->assertSame([], $result['chunks']);
    $this->assertSame('not_a_real_method', $result['method']);
    $this->assertSame(0, $result['total_chunks']);
  }

  // -----------------------------------------------------------------------
  // chunkSize coercion and boundary.
  // -----------------------------------------------------------------------

  /**
   * Tests a numeric string chunkSize is coerced to an int.
   */
  public function testChunkSizeNumericStringCoerced(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'a b c d',
      'method' => 'words',
      'chunkSize' => '2',
    ]));

    $this->assertSame(2, $result['chunk_size']);
    $this->assertSame(['a b', 'c d'], $result['chunks']);
  }

  /**
   * Tests a non-numeric chunkSize falls back to the default of 100.
   */
  public function testChunkSizeNonNumericFallsBackToDefault(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'a b c',
      'method' => 'words',
      'chunkSize' => 'not_a_number',
    ]));

    $this->assertSame(100, $result['chunk_size']);
  }

  /**
   * Tests a zero chunkSize is clamped up to 1 (max(1, ...)).
   */
  public function testChunkSizeZeroClampedToOne(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'a b',
      'method' => 'words',
      'chunkSize' => 0,
    ]));

    $this->assertSame(1, $result['chunk_size']);
    $this->assertSame(['a', 'b'], $result['chunks']);
  }

  /**
   * Tests a negative chunkSize is clamped up to 1.
   */
  public function testChunkSizeNegativeClampedToOne(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'a b',
      'method' => 'words',
      'chunkSize' => -5,
    ]));

    $this->assertSame(1, $result['chunk_size']);
  }

  // -----------------------------------------------------------------------
  // separator coercion.
  // -----------------------------------------------------------------------

  /**
   * Tests an empty-string separator falls back to a single space.
   */
  public function testEmptySeparatorFallsBackToSpace(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'a b c',
      'method' => 'words',
      'separator' => '',
      'chunkSize' => 100,
    ]));

    $this->assertSame(['a b c'], $result['chunks']);
  }

  /**
   * Tests a non-string separator falls back to a single space.
   */
  public function testNonStringSeparatorFallsBackToSpace(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 'a b c',
      'method' => 'words',
      'separator' => 42,
      'chunkSize' => 100,
    ]));

    $this->assertSame(['a b c'], $result['chunks']);
  }

  // -----------------------------------------------------------------------
  // text coercion.
  // -----------------------------------------------------------------------

  /**
   * Tests a non-string scalar text is coerced to a string.
   */
  public function testNonStringScalarTextCoerced(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => 12345,
      'method' => 'characters',
      'chunkSize' => 2,
    ]));

    $this->assertSame(['12', '34', '5'], $result['chunks']);
  }

  /**
   * Tests a non-scalar text (array) coerces to an empty string.
   */
  public function testNonScalarTextBecomesEmptyString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => ['not', 'scalar'],
      'method' => 'characters',
    ]));

    $this->assertSame([], $result['chunks']);
  }

  /**
   * Tests an absent text parameter defaults to an empty string.
   */
  public function testAbsentTextDefaultsToEmptyString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['method' => 'characters']));

    $this->assertSame([], $result['chunks']);
  }

  // -----------------------------------------------------------------------
  // create() / schema shape.
  // -----------------------------------------------------------------------

  /**
   * Tests the static create() factory builds a working instance.
   */
  public function testCreateFactory(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = SplitText::create($container, [], 'split_text', ['id' => 'split_text']);

    $this->assertInstanceOf(SplitText::class, $processor);
    $result = $processor->process(new ParameterBag(['text' => 'a b', 'method' => 'words']));
    $this->assertSame(['a b'], $result['chunks']);
  }

  /**
   * Tests the parameter schema declares the method enum and defaults.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame(
      ['words', 'characters', 'sentences', 'paragraphs'],
      $this->assertArrayPath($schema, 'properties.method.enum'),
    );
    $this->assertSame('words', $this->assertArrayPath($schema, 'properties.method.default'));
    $this->assertSame(100, $this->assertArrayPath($schema, 'properties.chunkSize.default'));
    $this->assertSame(' ', $this->assertArrayPath($schema, 'properties.separator.default'));
  }

  /**
   * Tests the output schema declares the four output keys.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('chunks', $properties);
    $this->assertArrayHasKey('method', $properties);
    $this->assertArrayHasKey('chunk_size', $properties);
    $this->assertArrayHasKey('total_chunks', $properties);
  }

}
