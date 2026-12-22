<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\EventSubscriber;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Entity\AiGuardrail;
use Drupal\ai\Entity\AiGuardrailSet;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Guardrail\ChatGuardrailHandler;
use Drupal\ai\Guardrail\OperationGuardrailHandlerInterface;
use Drupal\ai\Guardrail\OperationGuardrailHandlerRegistry;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that guardrail phases are dispatched to the operation's handler.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class OperationGuardrailHandlerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'key', 'file', 'system'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('ai_test.embeddings_guardrail_handler', RecordingEmbeddingsGuardrailHandler::class)
      ->addTag('ai.guardrail_operation_handler');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai']);
    $this->installEntitySchema('ai_mock_provider_result');
  }

  /**
   * Chat is guarded by the built-in chat handler.
   */
  public function testChatHandlerIsRegistered(): void {
    $registry = $this->container->get(OperationGuardrailHandlerRegistry::class);
    $this->assertInstanceOf(ChatGuardrailHandler::class, $registry->get('chat'));
  }

  /**
   * A tagged handler receives both phases of its operation only.
   */
  public function testHandlerReceivesOperationPhases(): void {
    AiGuardrail::create([
      'id' => 'blocking_guardrail',
      'label' => 'Blocking guardrail',
      'description' => 'Stops every request.',
      'guardrail' => 'counting_stub_guardrail',
      'guardrail_settings' => ['tag' => 'blocking', 'mode' => 'stop', 'message' => 'Blocked', 'score' => 1.0],
    ])->save();
    AiGuardrailSet::create([
      'id' => 'blocking_set',
      'label' => 'Blocking set',
      'description' => 'Global blocking set.',
      'stop_threshold' => 1.0,
      'pre_generate_guardrails' => ['plugin_id' => ['blocking_guardrail']],
      'post_generate_guardrails' => ['plugin_id' => []],
    ])->save();
    $this->config('ai.settings')->set('global_guardrails', ['blocking_set'])->save();

    $provider = $this->container->get('ai.provider')->createInstance('echoai');
    $provider->embeddings(new EmbeddingsInput('Hi'), 'gpt-test', ['test']);

    $this->assertSame(['pre', 'post'], RecordingEmbeddingsGuardrailHandler::$calls);
    $this->assertSame(0, (int) \Drupal::state()->get('ai_test.counting_stub.blocking', 0), 'The chat handler did not run for embeddings.');
  }

}

/**
 * Records the guardrail phases dispatched for embeddings.
 */
final class RecordingEmbeddingsGuardrailHandler implements OperationGuardrailHandlerInterface {

  /**
   * The phases received, in order.
   *
   * @var string[]
   */
  public static array $calls = [];

  /**
   * {@inheritdoc}
   */
  public function getOperationType(): string {
    return 'embeddings';
  }

  /**
   * {@inheritdoc}
   */
  public function preGenerate(PreGenerateResponseEvent $event): void {
    self::$calls[] = 'pre';
  }

  /**
   * {@inheritdoc}
   */
  public function postGenerate(PostGenerateResponseEvent $event): void {
    self::$calls[] = 'post';
  }

}
