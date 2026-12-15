<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider_metering\Kernel;

use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop_ai_provider_metering\Cost\AiMeteringCostCalculator;
use Drupal\flowdrop_ai_provider_metering\EventSubscriber\AimContextSubscriber;
use Drupal\flowdrop_ai_provider_metering\Uuid\UuidV5;
use Drupal\Tests\flowdrop_ai_provider\Kernel\FlowDropAiProviderKernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the cost and the run grouping that AI Metering adds to the Chat node.
 *
 * AI Metering is enabled for real, so its own post-generate subscriber logs
 * every call of the Chat node in ai_metering_usage, the table these tests
 * read.
 */
#[Group('flowdrop_ai_provider_metering')]
#[RunTestsInSeparateProcesses]
final class RunCostKernelTest extends FlowDropAiProviderKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'views_data_export',
    'ai_metering',
    'flowdrop_ai_provider_metering',
  ];

  /**
   * The message the mock request ChatWithTokenUsage.yml matches.
   *
   * The response reports 1840 input, 312 output and 1200 cached tokens.
   */
  private const USAGE_MESSAGE = 'flowdrop-ai-provider-token-usage-test';

  /**
   * The USD price per token of the echoai model gpt-test.
   */
  private const PRICE = [
    'input_per_token' => 0.000002,
    'output_per_token' => 0.00001,
    'cache_read_per_token' => 0.0000005,
    'cache_write_per_token' => 0.0000025,
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('ai_metering', ['ai_metering_usage', 'ai_metering_quota']);
    $this->installConfig(['ai_metering']);

    // A manual price, stored like the AI Metering settings form stores it
    // (MeteringSettingsForm::submitForm()): an entry of the pricing map keyed
    // by "<provider id>:<model id>", marked as manual.
    $settings = $this->config('ai_metering.settings');
    $pricing = $settings->get('pricing') ?? [];
    $pricing['echoai:gpt-test'] = self::PRICE + ['source' => 'manual'];
    $settings->set('pricing', $pricing)->save();

    // AI Metering gives anonymous traffic a shared budget of 5000 tokens, and
    // each call here reports 2152. A signed-in user has the default monthly
    // budget, and the "use ai_metering" permission that AI Metering requires.
    $this->installEntitySchema('user');
    $this->setUpCurrentUser(['uid' => 2], ['use ai_metering']);
  }

  /**
   * Builds the context the FlowDrop runtime injects into a node.
   */
  private function context(string $execution_id): ExecutionContextDTO {
    return new ExecutionContextDTO(
      initialData: [],
      workflowId: 'metering_test_workflow',
      pipelineId: '7',
      executionId: $execution_id,
      nodeId: 'chat.1',
    );
  }

  /**
   * Returns the rows AI Metering logged, oldest first.
   *
   * @return object[]
   *   The ai_metering_usage rows.
   */
  private function loggedCalls(): array {
    return $this->container->get('database')
      ->select('ai_metering_usage', 'u')
      ->fields('u')
      ->orderBy('id')
      ->execute()
      ->fetchAll();
  }

  /**
   * Tests that the cost of a node is the price AI Metering applies.
   */
  public function testCostMatchesAiMeteringPrice(): void {
    $this->assertInstanceOf(AiMeteringCostCalculator::class, $this->container->get('flowdrop_ai_provider.cost_calculator'));

    $output = $this->runChatNode(self::USAGE_MESSAGE, $this->context('exec_1795000000_aaaa'));

    $this->assertSame(1840, $output['usage']['input']);
    $this->assertSame(312, $output['usage']['output']);
    $this->assertSame(1200, $output['usage']['cached']);
    $this->assertNull($output['usage']['cache_write']);

    // 1840 * 0.000002, 312 * 0.00001, 1200 * 0.0000005 and no cache writes.
    $cost = $output['usage']['cost'];
    $this->assertSame('USD', $cost['currency']);
    $this->assertEqualsWithDelta(0.00368, $cost['input'], 1e-12);
    $this->assertEqualsWithDelta(0.00312, $cost['output'], 1e-12);
    $this->assertEqualsWithDelta(0.0006, $cost['cached'], 1e-12);
    $this->assertEqualsWithDelta(0.0, $cost['cache_write'], 1e-12);
    $this->assertEqualsWithDelta(0.0074, $cost['total'], 1e-12);

    // The same call, as AI Metering priced it for its own log.
    $rows = $this->loggedCalls();
    $this->assertCount(1, $rows);
    $this->assertEqualsWithDelta((float) $rows[0]->estimated_cost_usd, $cost['total'], 1e-8);
  }

  /**
   * Tests the cost of a provider that counts cached tokens in the input.
   *
   * AI Metering applies the correction, so this compares the node cost with
   * the cost AI Metering logs for the same call.
   */
  public function testCacheInclusiveProviderMatchesAiMeteringLog(): void {
    $this->config('ai_metering.settings')
      ->set('quota.cache_inclusive_providers', ['echoai'])
      ->save();

    $output = $this->runChatNode(self::USAGE_MESSAGE, $this->context('exec_1795000000_aaaa'));

    // The 1200 cached tokens are taken out of the 1840 input tokens:
    // 640 * 0.000002, 312 * 0.00001 and 1200 * 0.0000005.
    $cost = $output['usage']['cost'];
    $this->assertEqualsWithDelta(0.00128, $cost['input'], 1e-12);
    $this->assertEqualsWithDelta(0.00312, $cost['output'], 1e-12);
    $this->assertEqualsWithDelta(0.0006, $cost['cached'], 1e-12);
    $this->assertEqualsWithDelta(0.005, $cost['total'], 1e-12);

    // The counts on the node stay the ones the provider reported.
    $this->assertSame(1840, $output['usage']['input']);

    $rows = $this->loggedCalls();
    $this->assertCount(1, $rows);
    $this->assertEqualsWithDelta((float) $rows[0]->estimated_cost_usd, $cost['total'], 1e-8);
  }

  /**
   * Tests that a cache write count is priced at the cache write rate.
   */
  public function testCacheWriteIsPriced(): void {
    $calculator = $this->container->get('flowdrop_ai_provider.cost_calculator');
    $cost = $calculator->calculate('echoai', 'gpt-test', [
      'input' => 100,
      'output' => 10,
      'total' => 110,
      'reasoning' => NULL,
      'cached' => 50,
      'cache_write' => 400,
    ]);

    $this->assertEqualsWithDelta(400 * 0.0000025, $cost['cache_write'], 1e-12);
    $this->assertEqualsWithDelta(0.0002 + 0.0001 + 0.000025 + 0.001, $cost['total'], 1e-12);
  }

  /**
   * Tests that a model AI Metering has no price for gets no cost.
   */
  public function testUnpricedModelHasNoCost(): void {
    $calculator = $this->container->get('flowdrop_ai_provider.cost_calculator');
    $this->assertNull($calculator->calculate('echoai', 'model-without-price', [
      'input' => 100,
      'output' => 10,
      'total' => 110,
      'reasoning' => NULL,
      'cached' => NULL,
      'cache_write' => NULL,
    ]));
  }

  /**
   * Tests that one run shares a context and another run has its own.
   */
  public function testCallsOfOneRunShareOneContext(): void {
    $run_a = 'exec_1795000000_aaaa';
    $run_b = 'exec_1795000001_bbbb';

    $this->runChatNode(self::USAGE_MESSAGE, $this->context($run_a));
    $this->runChatNode(self::USAGE_MESSAGE, $this->context($run_a));
    $this->runChatNode(self::USAGE_MESSAGE, $this->context($run_b));

    $rows = $this->loggedCalls();
    $this->assertCount(3, $rows);
    foreach ($rows as $row) {
      $this->assertSame('flowdrop', $row->caller);
      $this->assertSame('echoai', $row->provider_id);
      $this->assertSame('gpt-test', $row->model_id);
    }

    $this->assertNotNull($rows[0]->context_id);
    $this->assertSame($rows[0]->context_id, $rows[1]->context_id, 'The two calls of one run share a context.');
    $this->assertNotSame($rows[0]->context_id, $rows[2]->context_id, 'Another run has another context.');

    // The context is the UUID v5 of the execution id: stable across calls,
    // and the same one a later call of that run would get.
    $this->assertSame(UuidV5::generate(AimContextSubscriber::NAMESPACE_UUID, $run_a), $rows[0]->context_id);
    $this->assertSame(UuidV5::generate(AimContextSubscriber::NAMESPACE_UUID, $run_b), $rows[2]->context_id);
    foreach ([$rows[0]->context_id, $rows[2]->context_id] as $uuid) {
      // RFC 4122: version 5 in the third group, variant 10xx in the fourth.
      $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);
    }
  }

  /**
   * Tests that a call outside a run is logged without a context.
   */
  public function testCallWithoutRunHasNoContext(): void {
    $this->runChatNode(self::USAGE_MESSAGE);

    $rows = $this->loggedCalls();
    $this->assertCount(1, $rows);
    $this->assertNull($rows[0]->context_id, 'Without an execution id there is nothing to group by.');
  }

}
