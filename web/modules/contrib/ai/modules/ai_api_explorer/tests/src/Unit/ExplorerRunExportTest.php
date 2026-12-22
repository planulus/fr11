<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\ai_api_explorer\ExplorerRunExport;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the reader of the files that Export JSON writes.
 */
#[Group('ai_api_explorer')]
final class ExplorerRunExportTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The refusals are translated, which needs a string translation service.
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Tests that the format name drops the suffix of the plugin ID.
   */
  public function testFormatName(): void {
    // The two explorers that already wrote files keep their format names.
    $this->assertSame('ai_api_explorer_decision', ExplorerRunExport::format('decision_generator'));
    $this->assertSame('ai_api_explorer_chat', ExplorerRunExport::format('chat_generator'));
    $this->assertSame('ai_api_explorer_tools', ExplorerRunExport::format('tools_explorer'));
    $this->assertSame('ai_api_explorer_text_classification', ExplorerRunExport::format('text_classification_generator'));
    // Only a suffix at the end goes, and only one of them.
    $this->assertSame('ai_api_explorer_explorer_rerank', ExplorerRunExport::format('explorer_rerank_generator'));
    $this->assertSame('ai_api_explorer_plain', ExplorerRunExport::format('plain'));
  }

  /**
   * Tests that a file of this explorer is read.
   */
  public function testReadsItsOwnFile(): void {
    $read = ExplorerRunExport::read(json_encode([
      'format' => 'ai_api_explorer_rerank',
      'version' => 1,
      'title' => 'A ranking',
      'input' => ['query' => 'Hello'],
      'settings' => ['provider' => ['provider_id' => 'echoai']],
      'response' => ['ranking' => []],
    ]), 'ai_api_explorer_rerank');
    $this->assertSame(['query' => 'Hello'], $read['input']);
    $this->assertSame(['provider' => ['provider_id' => 'echoai']], $read['settings']);
  }

  /**
   * Tests that a file without a format is taken as the input itself.
   */
  public function testReadsPlainInput(): void {
    $read = ExplorerRunExport::read('{"query": "Hello"}', 'ai_api_explorer_rerank');
    $this->assertSame(['query' => 'Hello'], $read['input']);
    $this->assertSame([], $read['settings']);
  }

  /**
   * Tests that an older version is still read.
   */
  public function testReadsOlderVersion(): void {
    $read = ExplorerRunExport::read(json_encode([
      'format' => 'ai_api_explorer_rerank',
      'version' => 0,
      'input' => ['query' => 'Hello'],
    ]), 'ai_api_explorer_rerank');
    $this->assertSame(['query' => 'Hello'], $read['input']);
  }

  /**
   * Tests the files that are refused, and what each one says.
   */
  public function testRefusals(): void {
    $cases = [
      'another explorer' => [
        json_encode(['format' => 'ai_api_explorer_chat', 'input' => ['a' => 1]]),
        'This file is for another explorer: its format is "ai_api_explorer_chat".',
      ],
      'format of the wrong type' => [
        json_encode(['format' => ['not', 'text'], 'input' => ['a' => 1]]),
        'This file is for another explorer: its format is "?".',
      ],
      'newer version' => [
        json_encode(['format' => 'ai_api_explorer_rerank', 'version' => 2, 'input' => ['a' => 1]]),
        'This file was written by a newer AI API Explorer: it uses version 2, and this site reads version 1.',
      ],
      'version of the wrong type' => [
        json_encode(['format' => 'ai_api_explorer_rerank', 'version' => '1', 'input' => ['a' => 1]]),
        'This file was written by a newer AI API Explorer: it uses version 1, and this site reads version 1.',
      ],
      'not json' => ['{"input": ', 'The JSON is not valid: Syntax error'],
      'json but not an object' => ['"a string"', 'The JSON is not an object. Use a file made with Export JSON.'],
      'json but a number' => ['42', 'The JSON is not an object. Use a file made with Export JSON.'],
      'no input' => [
        json_encode(['format' => 'ai_api_explorer_rerank', 'version' => 1]),
        'The JSON has no input. Use a file made with Export JSON.',
      ],
      'empty input' => [
        json_encode(['format' => 'ai_api_explorer_rerank', 'version' => 1, 'input' => []]),
        'The JSON has no input. Use a file made with Export JSON.',
      ],
      'input of the wrong type' => [
        json_encode(['format' => 'ai_api_explorer_rerank', 'version' => 1, 'input' => 'text']),
        'The JSON has no input. Use a file made with Export JSON.',
      ],
    ];
    foreach ($cases as $name => [$json, $message]) {
      try {
        ExplorerRunExport::read($json, 'ai_api_explorer_rerank');
        $this->fail(sprintf('The file with %s was read.', $name));
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame($message, $exception->getMessage(), $name);
      }
    }
  }

  /**
   * Tests that the settings are dropped when they are not an array.
   */
  public function testSettingsOfTheWrongType(): void {
    $read = ExplorerRunExport::read(json_encode([
      'format' => 'ai_api_explorer_rerank',
      'input' => ['query' => 'Hello'],
      'settings' => 'echoai',
    ]), 'ai_api_explorer_rerank');
    $this->assertSame([], $read['settings']);
  }

}
