<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Rerank;

use Drupal\ai\OperationType\Rerank\ReRankOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the rerank output.
 */
#[CoversClass(ReRankOutput::class)]
#[Group('ai')]
final class ReRankOutputTest extends TestCase {

  /**
   * The normalized results.
   */
  private const RESULTS = [
    ['index' => 1, 'relevance_score' => 0.9],
    ['index' => 0, 'relevance_score' => 0.2],
  ];

  /**
   * Tests that the raw output is the response the provider passed.
   */
  public function testRawOutput(): void {
    $raw = [
      'model' => 'rerank-test',
      'data' => [
        ['index' => 1, 'relevance_score' => 0.9, 'document' => ['text' => 'B']],
        ['index' => 0, 'relevance_score' => 0.2, 'document' => ['text' => 'A']],
      ],
    ];
    $output = new ReRankOutput(self::RESULTS, 'rerank-test', ['took' => 5], $raw);
    $this->assertSame($raw, $output->getRawOutput());
    $this->assertSame(self::RESULTS, $output->getNormalized());
    $this->assertSame(['took' => 5], $output->getMetadata());
  }

  /**
   * Tests that providers that pass no raw output get the results, as before.
   */
  public function testWithoutRawOutput(): void {
    $output = new ReRankOutput(self::RESULTS, 'rerank-test', []);
    $this->assertSame(self::RESULTS, $output->getRawOutput());
    $this->assertSame(self::RESULTS, $output->getNormalized());
  }

}
