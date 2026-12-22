<?php

namespace Drupal\Tests\ai\Kernel\OperationType\Decision;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Exception\AiDecisionBlockedException;
use Drupal\ai\Exception\AiUnsafePromptException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai_decision_test\Plugin\AiProvider\TestDecisionProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Reports a block by the provider's own filter as an unsafe prompt.
 *
 * The provider blocks the whole request, so there are no answers and no
 * refusals: callers get the exception that guardrail blocks extend.
 *
 * @group ai
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
class DecisionProviderBlockTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'file', 'key', 'ai', 'ai_decision_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai']);
  }

  /**
   * A provider-side block is an unsafe prompt, not broken output.
   */
  public function testProviderBlock(): void {
    $logger = new class() extends AbstractLogger {

      /**
       * Logged error messages.
       *
       * @var string[]
       */
      public array $errors = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if ($level === 'error' || $level === 3) {
          $this->errors[] = (string) $message;
        }
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);
    $events = [];
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(AiExceptionEvent::class, static function (AiExceptionEvent $event) use (&$events): void {
      $events[] = $event->getException();
    });
    $dispatcher->addListener(PostGenerateResponseEvent::EVENT_NAME, static function () use (&$events): void {
      $events[] = 'post';
    });

    $input = new DecisionInput('Text ' . TestDecisionProvider::BLOCK_MARKER, [
      'first' => new NoulQuestion('Is it damaged?'),
      'second' => new NoulQuestion('Is it urgent?'),
    ]);
    try {
      $this->container->get('ai.provider')->createInstance('decision_test')->decision($input, 'test-model');
      $this->fail('The provider must block the request.');
    }
    catch (AiUnsafePromptException $e) {
      // The guardrail exception needs a phase and results a provider lacks.
      $this->assertNotInstanceOf(AiDecisionBlockedException::class, $e);
      $this->assertSame('Decision test blocked the request (safety): the input violates the provider policy.', $e->getMessage());
    }
    // The exception event fired once, and nothing ran after generation.
    $this->assertSame([$e], $events);
    $this->assertSame(['The Prompt is unsafe: ' . $e->getMessage()], $logger->errors);
  }

}
