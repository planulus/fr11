<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel\Explorer;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\OperationType\Rerank\ReRankOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\RerankGenerator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tests how the Rerank explorer reads and shows rerank results.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class RerankGeneratorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_test',
    'ai_api_explorer',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('ai_api_explorer_run');
    $this->installConfig(['system', 'ai', 'ai_api_explorer']);
    // Runs stay in the form state, so no user is needed.
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
  }

  /**
   * Runs the explorer and returns the run.
   *
   * @param array $values
   *   Form values on top of a query, four documents and the provider.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface
   *   The run.
   */
  private function runExplorer(array $values): ExplorerRunInterface {
    $explorer = $this->container->get('plugin.manager.ai_api_explorer')->createInstance('rerank_generator');
    $form_state = (new FormState())
      ->setValues($values + [
        'query' => 'Capital of France?',
        'documents' => "Paris\n\nLondon\n\nLyon is in France\n\nBerlin",
        'top_n' => 2,
        'return_all' => 0,
        'provider' => ['provider' => 'echoai', 'model' => 'gpt-test', 'config' => [], 'use_default' => FALSE],
      ])
      ->setTriggeringElement(['#name' => 'aie_run']);
    $form = [];
    $explorer->submitForm($form, $form_state);
    $runs = $this->container->get('ai_api_explorer.run_manager')->getRuns('rerank_generator', $form_state);
    $this->assertCount(1, $runs);
    return $runs[0];
  }

  /**
   * Makes the ai_test provider answer with other results.
   *
   * @param array $results
   *   The normalized results to return.
   *
   * @return \ArrayObject
   *   Gets the input the provider got, under "input".
   */
  private function answerWith(array $results): \ArrayObject {
    $seen = new \ArrayObject();
    $this->container->get('event_dispatcher')->addListener(PostGenerateResponseEvent::EVENT_NAME, function (PostGenerateResponseEvent $event) use ($results, $seen): void {
      if ($event->getOperationType() === 'rerank') {
        $seen['input'] = $event->getInput();
        $event->setOutput(new ReRankOutput($results, 'stub', []));
      }
    });
    return $seen;
  }

  /**
   * Renders the output of a run.
   */
  private function renderOutput(ExplorerRunInterface $run): Crawler {
    $explorer = $this->container->get('plugin.manager.ai_api_explorer')->createInstance('rerank_generator');
    $build = (new \ReflectionMethod($explorer, 'buildRunOutput'))->invoke($explorer, $run);
    return new Crawler((string) $this->container->get('renderer')->renderInIsolation($build));
  }

  /**
   * Tests splitting the documents field: a blank line ends a document.
   */
  public function testParseDocuments(): void {
    $this->assertSame(
      ["One\nstill one", 'Two', "Three\n  indented"],
      RerankGenerator::parseDocuments("\r\n  One\r\nstill one\r\n\r\nTwo\n \t\n\n\nThree\n  indented\n\n"),
    );
    $this->assertSame([], RerankGenerator::parseDocuments(" \n\n "));
  }

  /**
   * Tests reading the normalized output the way ReRankInterface defines it.
   */
  public function testReadRanking(): void {
    $results = [
      (object) ['index' => 2, 'score' => '0.8', 'document' => (object) ['text' => 'Ignored']],
      ['index' => '0', 'relevance_score' => 0.5],
      ['index' => 1.0],
      // Repeats, unknown documents and results without an index are dropped.
      ['index' => 2, 'relevance_score' => 0.1],
      ['index' => 7, 'relevance_score' => 0.1],
      ['index' => -1, 'relevance_score' => 0.1],
      ['index' => 'two', 'relevance_score' => 0.1],
      ['relevance_score' => 0.9],
      'not a result',
    ];
    $this->assertSame([
      ['index' => 2, 'score' => 0.8],
      ['index' => 0, 'score' => 0.5],
      ['index' => 1, 'score' => NULL],
    ], RerankGenerator::readRanking($results, 4));
  }

  /**
   * Tests the rows: ranked first, the rest under the cut.
   */
  public function testRankRows(): void {
    $ranking = [['index' => 2, 'score' => 0.8], ['index' => 0, 'score' => 0.5], ['index' => 3, 'score' => 0.2]];
    $this->assertSame([
      ['index' => 2, 'score' => 0.8, 'rank' => 1, 'below' => FALSE],
      ['index' => 0, 'score' => 0.5, 'rank' => 2, 'below' => FALSE],
      ['index' => 3, 'score' => 0.2, 'rank' => 3, 'below' => TRUE],
      ['index' => 1, 'score' => NULL, 'rank' => NULL, 'below' => TRUE],
    ], RerankGenerator::rankRows($ranking, 4, 2));
    // With all asked for, only documents left out are under the cut.
    $this->assertSame([FALSE, FALSE, FALSE, TRUE], array_column(RerankGenerator::rankRows($ranking, 4, 0), 'below'));
  }

  /**
   * Tests a provider that returns objects, only the top N, with its own text.
   *
   * The old explorer guessed the text and the score from each result; the
   * text now always comes from the documents that were sent.
   */
  public function testProviderOutputShape(): void {
    $seen = $this->answerWith([
      (object) ['index' => 2, 'score' => 0.8, 'document' => (object) ['text' => 'Not what was sent']],
      (object) ['index' => 0, 'score' => 0.3],
    ]);
    $run = $this->runExplorer([]);
    $this->assertSame(ExplorerRunStatus::Success, $run->getStatus(), $run->getError());
    $this->assertSame(2, $seen['input']->getTopN());
    $this->assertSame(['Paris', 'London', 'Lyon is in France', 'Berlin'], $seen['input']->getInputs());
    $output = $run->getOutput();
    $this->assertSame([['index' => 2, 'score' => 0.8], ['index' => 0, 'score' => 0.3]], $output['ranking']);
    // Objects are stored as arrays.
    $this->assertSame(['text' => 'Not what was sent'], $output['response'][0]['document']);

    $html = $this->renderOutput($run);
    $ranked = $html->filter('ol.aie-rerank__list > li');
    $this->assertSame(['Lyon is in France', 'Paris'], $ranked->filter('.aie-rerank__text')->each(fn (Crawler $text) => $text->text()));
    $this->assertSame(['↑2 · Up 2 places, was #3', '↓1 · Down 1 place, was #1'], $ranked->filter('.aie-rerank__move')->each(fn (Crawler $move) => $move->text()));
    $this->assertSame('width: 80%', $ranked->filter('.aie-rerank__fill')->attr('style'));
    $this->assertSame('Below the top 2', $html->filter('.aie-rerank__cut')->text());
    // The documents the provider left out stay visible under the cut.
    $below = $html->filter('ul.aie-rerank__list--below > li');
    $this->assertSame(['London', 'Berlin'], $below->filter('.aie-rerank__text')->each(fn (Crawler $text) => $text->text()));
    $this->assertSame(['Not returned · was #2', 'Not returned · was #4'], $below->filter('.aie-rerank__move')->each(fn (Crawler $move) => $move->text()));
    $this->assertCount(0, $below->filter('.aie-rerank__fill'));
    $lists = implode(' ', $html->filter('ol, ul')->each(fn (Crawler $list) => $list->text()));
    $this->assertStringNotContainsString('Not what was sent', $lists);

    // The code example reads the results as arrays, objects included.
    $explorer = $this->container->get('plugin.manager.ai_api_explorer')->createInstance('rerank_generator');
    $code = (string) (new \ReflectionMethod($explorer, 'buildRunCode'))->invoke($explorer, $run);
    $this->assertStringContainsString("  \$result = (array) \$result;\n  \$text = \$documents[\$result['index']];", $code);
  }

  /**
   * Tests scores outside 0 to 1: the bars span the run's range.
   */
  public function testScoresOutsideZeroToOne(): void {
    // Logits rather than probabilities.
    $this->answerWith([
      ['index' => 1, 'relevance_score' => 6.5],
      ['index' => 0, 'relevance_score' => -1.5],
      ['index' => 3, 'relevance_score' => -3.5],
      ['index' => 2, 'relevance_score' => -3.5],
    ]);
    $html = $this->renderOutput($this->runExplorer(['return_all' => 1]));
    $this->assertSame(['width: 100%', 'width: 20%', 'width: 0%', 'width: 0%'], $html->filter('.aie-rerank__fill')->each(fn (Crawler $fill) => $fill->attr('style')));
    $this->assertSame(['6.500', '-1.500', '-3.500', '-3.500'], $html->filter('.aie-rerank__value')->each(fn (Crawler $value) => trim(str_replace('Score', '', $value->text()))));
    $this->assertStringContainsString('the bars span the lowest to the highest score', $html->filter('.aie-rerank__foot')->text());
    $this->assertCount(0, $html->filter('.aie-rerank__cut'));
  }

  /**
   * Tests that results that point to no document fail the run.
   */
  public function testNoUsableResults(): void {
    // The ai_test provider answers this model without indexes.
    $run = $this->runExplorer([
      'provider' => ['provider' => 'echoai', 'model' => 'unusable-rerank', 'config' => [], 'use_default' => FALSE],
    ]);
    $this->assertSame(ExplorerRunStatus::Error, $run->getStatus());
    $this->assertSame('The provider returned no results that point to a document.', $run->getError());
  }

}
