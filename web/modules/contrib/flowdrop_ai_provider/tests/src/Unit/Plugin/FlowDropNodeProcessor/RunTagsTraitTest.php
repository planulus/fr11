<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor\RunTagsTrait;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the run tags that node processors pass to the AI provider.
 */
#[CoversTrait(RunTagsTrait::class)]
#[Group('flowdrop_ai_provider')]
class RunTagsTraitTest extends TestCase {

  /**
   * Tests the tags built from the execution context.
   */
  #[DataProvider('runTagsProvider')]
  public function testRunTags(?ExecutionContextDTO $context, array $expected): void {
    $subject = new class() implements ExecutionContextAwareInterface {

      use RunTagsTrait;

      /**
       * Returns the run tags.
       *
       * @return string[]
       *   The tags.
       */
      public function tags(): array {
        return $this->runTags();
      }

    };
    if ($context !== NULL) {
      $subject->setExecutionContext($context);
    }

    $this->assertSame($expected, $subject->tags());
  }

  /**
   * Data provider for testRunTags().
   *
   * @return array
   *   The execution context the runtime injects (NULL for none) and the
   *   expected tags.
   */
  public static function runTagsProvider(): array {
    return [
      'full context' => [
        new ExecutionContextDTO([], 'blog_review', '42', 'exec_1700000000_abc', 'chat.1'),
        [
          'flowdrop',
          'flowdrop_workflow:blog_review',
          'flowdrop_execution:exec_1700000000_abc',
          'flowdrop_node:chat.1',
        ],
      ],
      'empty ids left out' => [
        new ExecutionContextDTO([], '', '42', 'exec_1', ''),
        ['flowdrop', 'flowdrop_execution:exec_1'],
      ],
      'no context' => [
        NULL,
        ['flowdrop'],
      ],
    ];
  }

}
