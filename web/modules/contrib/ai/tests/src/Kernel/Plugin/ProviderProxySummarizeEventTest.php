<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Plugin;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\Summarization\SummarizationInput;
use Drupal\ai\Plugin\ProviderProxy;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests summarize() goes through the same event flow as other operations.
 *
 * SummarizationInterface is named differently from its summarize() method, so
 * the proxy has to find the trigger method through the operation type id.
 *
 * @coversDefaultClass \Drupal\ai\Plugin\ProviderProxy
 *
 * @group ai
 */
#[Group('ai')]
#[CoversMethod(ProviderProxy::class, 'getOperationTypeTriggerMethods')]
#[RunTestsInSeparateProcesses]
class ProviderProxySummarizeEventTest extends KernelTestBase {

  /**
   * Modules to enable.
   *
   * @var array
   */
  protected static $modules = [
    'ai',
    'ai_test',
    'key',
    'file',
    'user',
    'field',
    'system',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['ai', 'ai_test']);
    $this->installEntitySchema('ai_mock_provider_result');
  }

  /**
   * Pre and post events are dispatched with tags and the input metadata.
   *
   * @covers ::getOperationTypeTriggerMethods
   */
  #[Test]
  public function testSummarizeDispatchesEvents(): void {
    $context = ['entity_type' => 'node', 'bundle' => 'page', 'id' => '1'];
    $pre = NULL;
    $post = NULL;
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event) use (&$pre): void {
        $pre = [
          'operation_type' => $event->getOperationType(),
          'tags' => $event->getTags(),
          'entity_context' => $event->getMetadata('entity_context'),
        ];
      },
    );
    $dispatcher->addListener(
      PostGenerateResponseEvent::EVENT_NAME,
      function (PostGenerateResponseEvent $event) use (&$post): void {
        $post = $event->getOperationType();
      },
    );

    $input = new SummarizationInput('A long text to summarize.');
    $input->setRequestMetadataValue('entity_context', $context);
    $this->container->get('ai.provider')
      ->createInstance('echoai')
      ->summarize($input, 'test', ['custom_tag']);

    $this->assertNotNull($pre, 'The pre generate event was not dispatched.');
    $this->assertSame('summarize', $pre['operation_type']);
    $this->assertContains('summarize', $pre['tags']);
    $this->assertContains('custom_tag', $pre['tags']);
    $this->assertSame($context, $pre['entity_context']);
    $this->assertSame('summarize', $post);
  }

}
