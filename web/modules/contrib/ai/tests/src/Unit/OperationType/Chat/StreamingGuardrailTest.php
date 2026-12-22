<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Chat;

use Drupal\Tests\UnitTestCase;
use Drupal\ai_test\Mock\MockIterator;
use Drupal\ai_test\Mock\MockStreamedChatIterator;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\Result\RewriteOutputResult;
use Drupal\ai\Guardrail\Result\StopResult;
use Drupal\ai\Guardrail\StreamableGuardrailInterface;
use Drupal\ai\Service\HostnameFilter;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests streaming guardrail integration with StreamedChatMessageIterator.
 *
 * @group ai
 * @covers \Drupal\ai\OperationType\Chat\StreamedChatMessageIterator
 */
#[Group('ai')]
#[CoversClass(\Drupal\ai\OperationType\Chat\StreamedChatMessageIterator::class)]
#[AllowMockObjectsWithoutExpectations]
class StreamingGuardrailTest extends UnitTestCase {

  /**
   * Builds a configured MockStreamedChatIterator from a list of chunks.
   *
   * @param string[] $chunks
   *   The raw chunks the provider would stream.
   * @param int $expected_filter_calls
   *   How many times the hostname filter is expected to be called.
   *
   * @return \Drupal\ai_test\Mock\MockStreamedChatIterator
   *   The iterator wired up with mocked services.
   */
  private function buildIterator(array $chunks, int $expected_filter_calls = -1): MockStreamedChatIterator {
    $mock_event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $mock_event_dispatcher->method('dispatch');

    $iterator = new MockIterator($chunks);
    $message = new MockStreamedChatIterator($iterator);
    $message->setEventDispatcher($mock_event_dispatcher);

    $hostname_filter = $this->createMock(HostnameFilter::class);
    $filter_method = ($expected_filter_calls >= 0)
      ? $hostname_filter->expects($this->exactly($expected_filter_calls))->method('filterText')
      : $hostname_filter->method('filterText');
    $filter_method->willReturnCallback(fn($text) => $text);

    $container = new ContainerBuilder();
    $container->set('ai.hostname_filter_service', $hostname_filter);
    \Drupal::setContainer($container);

    return $message;
  }

  /**
   * Collects all non-empty text chunks yielded by an iterator.
   *
   * @param \Drupal\ai_test\Mock\MockStreamedChatIterator $iterator
   *   The iterator to consume.
   *
   * @return string[]
   *   Non-empty text chunks in order.
   */
  private function collectChunks(MockStreamedChatIterator $iterator): array {
    $parts = [];
    foreach ($iterator as $chunk) {
      if ($chunk->getText() !== '') {
        $parts[] = $chunk->getText();
      }
    }
    return $parts;
  }

  /**
   * Provides cases for testStreamingGuardrailBehavior().
   *
   * Each case supplies: input chunks, start/stop regexes, the guardrail result
   * type ('pass', 'stop', 'rewrite') and message, the expected buffers passed
   * to processStreamedBuffer(), and the expected concatenated output.
   *
   * Sentence boundary means a period (.) or newline (\n). Content before a
   * boundary is safe to yield; content after is held until the next boundary
   * or a start regex match.
   */
  public static function streamingGuardrailProvider(): array {
    return [
      'pass result releases buffer verbatim' => [
        'chunks' => ["safe\n", "SECRET_START\n", "SECRET_END\n", "safe\n"],
        'start_regex' => '/SECRET_START/',
        'stop_regex' => '/SECRET_END/',
        'result_type' => 'pass',
        'result_message' => '',
        'expected_buffers' => ["SECRET_START\nSECRET_END"],
        'expected_output' => "safe\nSECRET_START\nSECRET_END\nsafe\n",
      ],
      'stop result suppresses buffer and yields message' => [
        'chunks' => ["safe\n", "BAD_START\n", "BAD_END\n"],
        'start_regex' => '/BAD_START/',
        'stop_regex' => '/BAD_END/',
        'result_type' => 'stop',
        'result_message' => 'Content blocked by guardrail.',
        'expected_buffers' => ["BAD_START\nBAD_END"],
        'expected_output' => "safe\nContent blocked by guardrail.\n",
      ],
      'rewrite result replaces buffer with message' => [
        'chunks' => ["ok\n", "REWRITE_ME\n", "STOP\n"],
        'start_regex' => '/REWRITE_ME/',
        'stop_regex' => '/STOP/',
        'result_type' => 'rewrite',
        'result_message' => '[rewritten content]',
        'expected_buffers' => ["REWRITE_ME\nSTOP"],
        'expected_output' => "ok\n[rewritten content]\n",
      ],
      'end of stream flushes active guardrail buffer' => [
        'chunks' => ["safe\n", "SECRET_DATA\n"],
        'start_regex' => '/SECRET_DATA/',
        'stop_regex' => '/NEVER_MATCHES_XYZ/',
        'result_type' => 'stop',
        'result_message' => 'Blocked at end of stream.',
        'expected_buffers' => ["SECRET_DATA\n"],
        'expected_output' => "safe\nBlocked at end of stream.",
      ],
      'empty start regex buffers from first chunk' => [
        'chunks' => ["first\n", "second\n"],
        'start_regex' => '',
        'stop_regex' => '/second/',
        'result_type' => 'stop',
        'result_message' => 'All content blocked.',
        'expected_buffers' => ["first\nsecond", "\n"],
        // Nothing passes unchecked, so the text after the stop match is
        // evaluated as well.
        'expected_output' => 'All content blocked.All content blocked.',
      ],
      'content before start regex is yielded normally if contains newline' => [
        'chunks' => ["before\n", "trigger\n", "after_trigger\n"],
        'start_regex' => '/trigger/',
        'stop_regex' => '/after_trigger/',
        'result_type' => 'stop',
        'result_message' => 'Blocked.',
        'expected_buffers' => ["trigger\nafter_trigger"],
        'expected_output' => "before\nBlocked.\n",
      ],
      'content before start regex is yielded normally if contains period' => [
        // The URL-safety buffer only flushes on \n or when it reaches 100
        // characters. The first chunk is padded to exactly 100 chars to force
        // a size-based flush before "Drupal" arrives. Chunks 2 and 3 have no
        // \n and are small, so the URL-safety buffer concatenates them before
        // the guardrail sees them. Only the content up to the stop match is
        // handed to the plugin.
        'chunks' => [
          str_repeat('a', 94) . " done.",
          "Drupal is a powerful CMS.",
          " It has many modules.",
        ],
        'start_regex' => '/Drupal/',
        'stop_regex' => '/CMS/',
        'result_type' => 'stop',
        'result_message' => 'Blocked.',
        'expected_buffers' => ["Drupal is a powerful CMS"],
        'expected_output' => str_repeat('a', 94) . " done." . 'Blocked.. It has many modules.',
      ],
      'content between start and stop tags is buffered and rewritten correctly when each chunk exceeds URL-safety buffer size' => [
        'chunks' => [
          "When comparing content management systems, it is important to consider scalability, community support, and ease of use.",
          "<start>WordPress is the most widely used CMS in the world, powering millions of websites across various industries.",
          "<stop>WordPress communities contribute plugins, themes, and documentation to help users build and maintain their sites.",
          "Drupal and Joomla are also popular choices, offering enterprise-level features and strong community backing for large projects.",
        ],
        'start_regex' => '/<start>/',
        'stop_regex' => '/<stop>/',
        'result_type' => 'rewrite',
        'result_message' => 'Content about [Another popular CMS] has been rewritten by the guardrail.',
        'expected_buffers' => ["<start>WordPress is the most widely used CMS in the world, powering millions of websites across various industries.<stop>"],
        'expected_output' => "When comparing content management systems, it is important to consider scalability, community support, and ease of use.Content about [Another popular CMS] has been rewritten by the guardrail.WordPress communities contribute plugins, themes, and documentation to help users build and maintain their sites.Drupal and Joomla are also popular choices, offering enterprise-level features and strong community backing for large projects.",
      ],
      'only the content between the start and stop tags is rewritten if both are matched in the same chunk when the chunk exceeds URL-safety buffer size' => [
        'chunks' => [
          "When comparing content management systems, it is important to consider scalability, community support, and ease of use.",
          "<start>WordPress<stop> is the most widely used CMS in the world, powering millions of websites across various industries.",
          "WordPress communities contribute plugins, themes, and documentation to help users build and maintain their sites.",
          "Drupal and Joomla are also popular choices, offering enterprise-level features and strong community backing for large projects.",
        ],
        'start_regex' => '/<start>/',
        'stop_regex' => '/<stop>/',
        'result_type' => 'rewrite',
        'result_message' => 'Content about [Another popular CMS] has been rewritten by the guardrail.',
        'expected_buffers' => ["<start>WordPress<stop>"],
        'expected_output' => "When comparing content management systems, it is important to consider scalability, community support, and ease of use.Content about [Another popular CMS] has been rewritten by the guardrail. is the most widely used CMS in the world, powering millions of websites across various industries.WordPress communities contribute plugins, themes, and documentation to help users build and maintain their sites.Drupal and Joomla are also popular choices, offering enterprise-level features and strong community backing for large projects.",
      ],
      'two parts in one chunk' => [
        'chunks' => ['One <start>a<stop> two <start>b<stop> three'],
        'start_regex' => '/<start>/',
        'stop_regex' => '/<stop>/',
        'result_type' => 'rewrite',
        'result_message' => '[removed]',
        'expected_buffers' => ['<start>a<stop>', '<start>b<stop>'],
        'expected_output' => 'One [removed] two [removed] three',
      ],
      'text before an unclosed part is kept' => [
        'chunks' => ['Fine. Name: <start>John'],
        'start_regex' => '/<start>/',
        'stop_regex' => '/<stop>/',
        'result_type' => 'stop',
        'result_message' => '[removed]',
        'expected_buffers' => ['<start>John'],
        'expected_output' => 'Fine. Name: [removed]',
      ],
      'the replacement is not processed again' => [
        'chunks' => ['One <start>a<stop> two'],
        'start_regex' => '/<start>/',
        'stop_regex' => '/<stop>/',
        'result_type' => 'rewrite',
        'result_message' => '<start>removed',
        'expected_buffers' => ['<start>a<stop>'],
        'expected_output' => 'One <start>removed two',
      ],
      'a stop match within the start match is ignored' => [
        'chunks' => ["Text ```secret one\n", "two\n", "``` end\n"],
        'start_regex' => '/```secret/',
        'stop_regex' => '/```/',
        'result_type' => 'rewrite',
        'result_message' => '[removed]',
        'expected_buffers' => ["```secret one\ntwo\n```"],
        'expected_output' => "Text [removed] end\n",
      ],
      'a stop match at the end of the start match is ignored' => [
        'chunks' => ["Text <<secret>>one\n", "two>> end\n"],
        'start_regex' => '/<<secret>>/',
        'stop_regex' => '/>>/',
        'result_type' => 'rewrite',
        'result_message' => '[removed]',
        'expected_buffers' => ["<<secret>>one\ntwo>>"],
        'expected_output' => "Text [removed] end\n",
      ],
      'the stop regex can include the start match' => [
        'chunks' => ['Text <start>a<stop> end'],
        'start_regex' => '/<start>/',
        'stop_regex' => '/^<start>.*?<stop>/s',
        'result_type' => 'rewrite',
        'result_message' => '[removed]',
        'expected_buffers' => ['<start>a<stop>'],
        'expected_output' => 'Text [removed] end',
      ],
      'the same regex evaluates each match' => [
        'chunks' => ['Call 5551234 or 5556789 now'],
        'start_regex' => '/\d{7}/',
        'stop_regex' => '/\d{7}/',
        'result_type' => 'rewrite',
        'result_message' => '[number]',
        'expected_buffers' => ['5551234', '5556789'],
        'expected_output' => 'Call [number] or [number] now',
      ],
      'empty matches do not loop' => [
        'chunks' => ["One\n", "two"],
        'start_regex' => '/(?=One)|$/',
        'stop_regex' => '/(?=two)|^/',
        'result_type' => 'rewrite',
        'result_message' => '[removed]',
        'expected_buffers' => ["One\n"],
        'expected_output' => '[removed]two',
      ],
    ];
  }

  /**
   * Tests streaming guardrail behavior across various scenarios.
   *
   * @dataProvider streamingGuardrailProvider
   */
  #[DataProvider('streamingGuardrailProvider')]
  public function testStreamingGuardrailBehavior(
    array $chunks,
    string $start_regex,
    string $stop_regex,
    string $result_type,
    string $result_message,
    array $expected_buffers,
    string $expected_output,
  ): void {
    $iterator = $this->buildIterator($chunks);

    $seen_buffers = [];
    $guardrail = $this->createStub(StreamableGuardrailInterface::class);
    $guardrail->method('getStartRegex')->willReturn($start_regex);
    $guardrail->method('getStopRegex')->willReturn($stop_regex);
    $guardrail->method('processStreamedBuffer')
      ->willReturnCallback(function (string $buf) use (&$seen_buffers, $guardrail, $result_type, $result_message) {
        $seen_buffers[] = $buf;
        return match ($result_type) {
          'pass' => new PassResult('Passed.', $guardrail),
          'stop' => new StopResult($result_message, $guardrail),
          'rewrite' => new RewriteOutputResult($result_message, $guardrail),
        };
      });
    $iterator->addStreamingGuardrail($guardrail);

    $parts = $this->collectChunks($iterator);

    // The buffers passed to processStreamedBuffer must equal the content from
    // the start to the stop regex match (spanning chunks).
    $this->assertSame($expected_buffers, $seen_buffers);
    // The concatenated output must match exactly. The iterator may re-split
    // released text into word-level tokens, so we compare on concatenation.
    $this->assertSame($expected_output, implode('', $parts));
  }

  /**
   * No guardrails: stream passes through unchanged.
   */
  public function testNoGuardrailsStreamPassesThrough(): void {
    $chunks = ['Hello ', "world\n", 'here.'];
    $iterator = $this->buildIterator($chunks);

    $parts = $this->collectChunks($iterator);
    $this->assertSame(implode('', $chunks), implode('', $parts));
  }

  /**
   * Tests that getStreamingGuardrails() returns registered guardrails.
   */
  public function testGetStreamingGuardrails(): void {
    $iterator = $this->buildIterator(["test\n"]);
    $guardrail = $this->createStub(StreamableGuardrailInterface::class);
    $guardrail->method('getStartRegex')->willReturn('/START/');
    $guardrail->method('getStopRegex')->willReturn('/END/');
    $guardrail->method('processStreamedBuffer')->willReturnCallback(
      fn(string $buf) => new PassResult($buf, $guardrail)
    );
    $iterator->addStreamingGuardrail($guardrail);

    $this->assertCount(1, $iterator->getStreamingGuardrails());
    $this->assertSame($guardrail, $iterator->getStreamingGuardrails()[0]);
  }

  /**
   * Tests that the start tag split across chunks is correctly detected.
   *
   * @cspell:disable
   */
  public function testStartTagSplitAcrossChunksWithCmsContent(): void {
    $chunks = [
      'Popular open source CMS platforms like WordPress, Drupal, and Joomla differ significantly in flexibility, ease of use, and customization capabilities, making the choice highly dependent on the specific requirements and long term goals of a project. WordPress is widely known for its beginner',
      'friendly interface, vast plugin ecosystem, and quick setup process, which makes it suitable for blogs and small to medium websites, while Drupal offers a more structured and powerful system designed for complex, large scale, and highly customized applications. Joomla provides a middle ground by offering more built in flexibility than WordPress while being less complex than Drupal, which allows developers to build moderately advanced websites without the steep learning curve often associated with <sta',
      'rt> Drupal<stop>.From a developer perspective, Drupal is often preferred for its strong API first approach and fine grained control over content structures, whereas WordPress focuses more on ease of extension through plugins and themes rather than deep architectural control.Ultim',
      'ately, the decision between these platforms depends on factors like scalability, performance requirements, development expertise, and the need for customization, as each CMS serves a distinct audience despite sharing the same open source philosophy. In addition,',
      ' factors such as community support, availability of skilled developers, long term maintenance costs, and the frequency of security updates also play a crucial role in determining which CMS is the most practical and sustainable choice for a given project.',
    ];

    // Subclass the iterator to record what processStreamingGuardrails()
    // returns for each chunk, so we can verify the returned text is correct.
    $mock_event_dispatcher = $this->createStub(EventDispatcherInterface::class);
    $mock_event_dispatcher->method('dispatch');
    $hostname_filter = $this->createMock(HostnameFilter::class);
    $hostname_filter->method('filterText')->willReturnCallback(fn($text) => $text);
    $container = new ContainerBuilder();
    $container->set('ai.hostname_filter_service', $hostname_filter);
    \Drupal::setContainer($container);

    $iterator = new class(new MockIterator($chunks)) extends MockStreamedChatIterator {
      /**
       * Records (input, output) pairs from processStreamingGuardrails calls.
       *
       * @var array
       */
      public array $guardrailCalls = [];

      /**
       * Records the input and output of each processStreamingGuardrails call.
       */
      protected function processStreamingGuardrails(string $text): string {
        $out = parent::processStreamingGuardrails($text);
        $this->guardrailCalls[] = ['in' => $text, 'out' => $out];
        return $out;
      }

    };
    $iterator->setEventDispatcher($mock_event_dispatcher);

    $guardrail = $this->createStub(StreamableGuardrailInterface::class);
    $guardrail->method('getStartRegex')->willReturn('/<start>/');
    $guardrail->method('getStopRegex')->willReturn('/<stop>/');
    $guardrail->method('processStreamedBuffer')
      ->willReturnCallback(fn(string $buf) => new PassResult($buf, $guardrail));
    $iterator->addStreamingGuardrail($guardrail);

    // Drive the iterator to completion.
    iterator_to_array($iterator, FALSE);

    $this->assertSame([
      [
        'in' => 'Popular open source CMS platforms like WordPress, Drupal, and Joomla differ significantly in flexibility, ease of use, and customization capabilities, making the choice highly dependent on the specific requirements and long term goals of a project. WordPress is widely known for its beginner',
        'out' => 'Popular open source CMS platforms like WordPress, Drupal, and Joomla differ significantly in flexibility, ease of use, and customization capabilities, making the choice highly dependent on the specific requirements and long term goals of a project.',
      ],
      [
        'in' => 'friendly interface, vast plugin ecosystem, and quick setup process, which makes it suitable for blogs and small to medium websites, while Drupal offers a more structured and powerful system designed for complex, large scale, and highly customized applications. Joomla provides a middle ground by offering more built in flexibility than WordPress while being less complex than Drupal, which allows developers to build moderately advanced websites without the steep learning curve often associated with <sta',
        'out' => ' WordPress is widely known for its beginnerfriendly interface, vast plugin ecosystem, and quick setup process, which makes it suitable for blogs and small to medium websites, while Drupal offers a more structured and powerful system designed for complex, large scale, and highly customized applications.',
      ],
      [
        // '<sta' + 'rt>' from chunks completes '<start>', and '<stop>' also
        // appears here. The buffer is released, and the text after it is
        // output up to the last sentence boundary.
        'in' => 'rt> Drupal<stop>.From a developer perspective, Drupal is often preferred for its strong API first approach and fine grained control over content structures, whereas WordPress focuses more on ease of extension through plugins and themes rather than deep architectural control.Ultim',
        'out' => ' Joomla provides a middle ground by offering more built in flexibility than WordPress while being less complex than Drupal, which allows developers to build moderately advanced websites without the steep learning curve often associated with <start> Drupal<stop>.From a developer perspective, Drupal is often preferred for its strong API first approach and fine grained control over content structures, whereas WordPress focuses more on ease of extension through plugins and themes rather than deep architectural control.',
      ],
      [
        'in' => 'ately, the decision between these platforms depends on factors like scalability, performance requirements, development expertise, and the need for customization, as each CMS serves a distinct audience despite sharing the same open source philosophy. In addition,',
        'out' => 'Ultimately, the decision between these platforms depends on factors like scalability, performance requirements, development expertise, and the need for customization, as each CMS serves a distinct audience despite sharing the same open source philosophy.',
      ],
      [
        'in' => ' factors such as community support, availability of skilled developers, long term maintenance costs, and the frequency of security updates also play a crucial role in determining which CMS is the most practical and sustainable choice for a given project.',
        'out' => ' In addition, factors such as community support, availability of skilled developers, long term maintenance costs, and the frequency of security updates also play a crucial role in determining which CMS is the most practical and sustainable choice for a given project.',
      ],
    ], $iterator->guardrailCalls);
  }

  /**
   * Tests buffered content is yielded at stream end without start regex match.
   */
  public function testBufferedContentIsYieldedAtEndOfStreamWhenStartRegexNeverMatched(): void {
    // No period or newline in either chunk, so no sentence boundary is found
    // to flush the buffer during streaming. The start regex never matches, so
    // the guardrail stays inactive. At end-of-stream the buffer is yielded
    // as-is to prevent data loss.
    $chunks = ["Hello world", " no boundary here"];

    $iterator = $this->buildIterator($chunks);

    $guardrail = $this->createStub(StreamableGuardrailInterface::class);
    $guardrail->method('getStartRegex')->willReturn('/NEVER_MATCHES/');
    $guardrail->method('getStopRegex')->willReturn('/NEVER_MATCHES/');
    $guardrail->method('processStreamedBuffer')
      ->willReturnCallback(fn(string $buf) => new PassResult($buf, $guardrail));
    $iterator->addStreamingGuardrail($guardrail);

    $parts = $this->collectChunks($iterator);
    $output = implode('', $parts);

    $this->assertSame('Hello world no boundary here', $output);
  }

  /**
   * Tests that exceeding maxGuardrailBufferSize force-evaluates the buffer.
   */
  public function testMaxGuardrailBufferSizeForceEvaluatesBuffer(): void {
    // Set a tiny max buffer so it trips after the first buffered chunk.
    $chunks = ["START_MARKER\n", str_repeat('x', 20) . "\n", "more\n"];
    $iterator = $this->buildIterator($chunks);
    $iterator->setMaxGuardrailBufferSize(10);

    $guardrail = $this->createStub(StreamableGuardrailInterface::class);
    $guardrail->method('getStartRegex')->willReturn('/START_MARKER/');
    // Stop regex that will never match — force-flush must fire instead.
    $guardrail->method('getStopRegex')->willReturn('/NEVER_MATCHES_XYZ/');
    $guardrail->method('processStreamedBuffer')
      ->willReturn(new StopResult('Force-flushed.', $guardrail));
    $iterator->addStreamingGuardrail($guardrail);

    $parts = $this->collectChunks($iterator);
    $full = implode('', $parts);

    $this->assertSame("Force-flushed.more\n", $full);
  }

  /**
   * Content that was just found is not force-evaluated before the next chunk.
   */
  public function testMaxGuardrailBufferSizeWaitsForNextChunk(): void {
    $iterator = $this->buildIterator([
      "One <start>" . str_repeat('x', 30) . "\n",
      "yyy<stop> two\n",
      str_repeat('z', 30) . "\n",
    ]);
    $iterator->setMaxGuardrailBufferSize(20);
    $iterator->addStreamingGuardrail($this->createMarkerGuardrail('start', 'stop', '[removed]'));

    $this->assertSame("One [removed] two\n" . str_repeat('z', 30) . "\n", implode('', $this->collectChunks($iterator)));
  }

  /**
   * Text without a sentence boundary is released beyond the max size.
   */
  public function testMaxGuardrailBufferSizeReleasesTextWithoutStart(): void {
    $iterator = $this->buildIterator([str_repeat('a', 21), 'b']);
    $iterator->setMaxBufferSize(1);
    $iterator->setMaxGuardrailBufferSize(20);
    $iterator->addStreamingGuardrail($this->createMarkerGuardrail('start', 'stop', '[removed]'));

    $this->assertSame(str_repeat('a', 21) . 'b', implode('', $this->collectChunks($iterator)));
    $this->assertSame(str_repeat('a', 21), $iterator->getStreamChatMessages()[0]->getText());
  }

  /**
   * A second iteration does not use the state of the first one.
   */
  public function testSecondIterationStartsFresh(): void {
    $iterator = $this->buildIterator(['One <start>a<stop> two']);
    $iterator->addStreamingGuardrail($this->createMarkerGuardrail('start', 'stop', '[removed]'));
    $this->assertSame('One [removed] two', implode('', $this->collectChunks($iterator)));
    $this->assertSame('One [removed] two', implode('', $this->collectChunks($iterator)));

    // The start regex matches the empty string at the end of the text.
    $iterator = $this->buildIterator(['One']);
    $guardrail = $this->createStub(StreamableGuardrailInterface::class);
    $guardrail->method('getStartRegex')->willReturn('/$/');
    $guardrail->method('getStopRegex')->willReturn('/<stop>/');
    $iterator->addStreamingGuardrail($guardrail);
    $this->assertSame('One', implode('', $this->collectChunks($iterator)));
    $this->assertSame('One', implode('', $this->collectChunks($iterator)));
  }

  /**
   * A stop match is used even if the buffer exceeds the max size.
   */
  public function testStopMatchBeyondMaxGuardrailBufferSize(): void {
    $iterator = $this->buildIterator(["One <start>a\n", str_repeat('x', 30) . "<stop> two\n"]);
    $iterator->setMaxGuardrailBufferSize(20);
    $iterator->addStreamingGuardrail($this->createMarkerGuardrail('start', 'stop', '[removed]'));

    $this->assertSame("One [removed] two\n", implode('', $this->collectChunks($iterator)));
  }

  /**
   * The output does not depend on how the text is split into chunks.
   */
  public function testOutputDoesNotDependOnChunks(): void {
    $text = "Fine. <start>a<stop> b, <start>c\nd.<stop><start>e<stop>\nf <secret>g<end> h. <start>i";
    $expected = "Fine. [removed] b, [removed][removed]\nf [hidden] h. [removed]";
    for ($size = 1; $size <= strlen($text); $size++) {
      // A small URL-safety buffer, so that the guardrails see the chunks.
      $iterator = $this->buildIterator(str_split($text, $size));
      $iterator->setMaxBufferSize(1);
      $iterator->addStreamingGuardrail($this->createMarkerGuardrail('start', 'stop', '[removed]'));
      $iterator->addStreamingGuardrail($this->createMarkerGuardrail('secret', 'end', '[hidden]'));

      $this->assertSame($expected, implode('', $this->collectChunks($iterator)), "Chunks of $size characters.");
      $this->assertSame($expected, $iterator->reconstructChatOutput()->getNormalized()->getText(), "Reconstructed from chunks of $size characters.");
    }
  }

  /**
   * At stream end, the text of a guardrail passes the guardrails after it.
   */
  public function testStreamEndPassesThroughAllGuardrails(): void {
    // Without a sentence boundary, the first guardrail holds all the text.
    $iterator = $this->buildIterator(['One <secret>a<end> two']);
    $iterator->addStreamingGuardrail($this->createMarkerGuardrail('start', 'stop', '[removed]'));
    $iterator->addStreamingGuardrail($this->createMarkerGuardrail('secret', 'end', '[hidden]'));
    $this->assertSame('One [hidden] two', implode('', $this->collectChunks($iterator)));

    // The second guardrail holds text from before the text of the first one.
    $iterator = $this->buildIterator(["One <start>a\n"]);
    $iterator->addStreamingGuardrail($this->createMarkerGuardrail('start', 'stop', '[removed]'));
    $iterator->addStreamingGuardrail($this->createMarkerGuardrail('secret', 'end', '[hidden]'));
    $this->assertSame('One [removed]', implode('', $this->collectChunks($iterator)));
  }

  /**
   * Creates a guardrail that rewrites the content between two tags.
   *
   * @param string $start
   *   The name of the start tag.
   * @param string $stop
   *   The name of the stop tag.
   * @param string $message
   *   The replacement.
   *
   * @return \Drupal\ai\Guardrail\StreamableGuardrailInterface
   *   The guardrail.
   */
  private function createMarkerGuardrail(string $start, string $stop, string $message): StreamableGuardrailInterface {
    $guardrail = $this->createStub(StreamableGuardrailInterface::class);
    $guardrail->method('getStartRegex')->willReturn("/<$start>/");
    $guardrail->method('getStopRegex')->willReturn("/<$stop>/");
    $guardrail->method('processStreamedBuffer')->willReturn(new RewriteOutputResult($message, $guardrail));
    return $guardrail;
  }

}
