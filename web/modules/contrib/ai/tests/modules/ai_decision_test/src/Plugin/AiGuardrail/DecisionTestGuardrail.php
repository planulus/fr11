<?php

namespace Drupal\ai_decision_test\Plugin\AiGuardrail;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Drupal\ai\Attribute\AiGuardrail;
use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Guardrail\AiGuardrailPluginBase;
use Drupal\ai\Guardrail\NeedsAiPluginManagerTrait;
use Drupal\ai\Guardrail\NonDeterministicGuardrailInterface;
use Drupal\ai\Guardrail\Result\GuardrailResultInterface;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\Result\RewriteInputResult;
use Drupal\ai\OperationType\InputInterface;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\OutputInterface;
use Drupal\ai\Guardrail\DecisionGuardrailInterface;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionOutput;

/**
 * Exercises native Decision checks, nested calls, and unsupported rewriting.
 */
#[AiGuardrail(id: 'decision_test_guardrail', label: new TranslatableMarkup('Test Decision check'))]
final class DecisionTestGuardrail extends AiGuardrailPluginBase implements DecisionGuardrailInterface, NonDeterministicGuardrailInterface, ContainerFactoryPluginInterface {

  use NeedsAiPluginManagerTrait;

  /**
   * Constructs a native test guardrail.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, protected StateInterface $state, protected EventDispatcherInterface $eventDispatcher) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('state'), $container->get('event_dispatcher'));
  }

  /**
   * {@inheritdoc}
   */
  public function supportsOperation(string $operation_type, AiGuardrailModeEnum $phase): bool {
    return $phase === AiGuardrailModeEnum::PreGenerate && in_array($operation_type, ['chat', 'decision'], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function processDecisionInput(DecisionInput $input): GuardrailResultInterface {
    $state = $this->state;
    $state->set('ai_decision_test.checks', $state->get('ai_decision_test.checks', 0) + 1);
    if ($state->get('ai_decision_test.suspend') && \Fiber::getCurrent() !== NULL) {
      \Fiber::suspend();
    }
    if ($state->get('ai_decision_test.rewrite')) {
      return new RewriteInputResult('Replacement', $this);
    }
    if ($state->get('ai_decision_test.nested_chat')) {
      $chat = new ChatInput([new ChatMessage('user', 'Nested chat')]);
      $this->eventDispatcher->dispatch(new PreGenerateResponseEvent('nested', 'test', 'chat', [], $chat, 'test-model'), PreGenerateResponseEvent::EVENT_NAME);
    }
    if ($state->get('ai_decision_test.nested')) {
      $this->getAiPluginManager()->createInstance('decision_test')->decision(clone $input, 'test-model');
    }
    return new PassResult('Accepted', $this);
  }

  /**
   * {@inheritdoc}
   */
  public function processDecisionOutput(DecisionOutput $output): GuardrailResultInterface {
    return new PassResult('Accepted', $this);
  }

  /**
   * {@inheritdoc}
   */
  public function processInput(InputInterface $input): GuardrailResultInterface {
    $this->state->set('ai_decision_test.chat_checks', $this->state->get('ai_decision_test.chat_checks', 0) + 1);
    if ($this->state->get('ai_decision_test.chat_nested_decision')) {
      $input = new DecisionInput('Nested decision', ['answer' => new NoulQuestion('Check')]);
      $this->getAiPluginManager()->createInstance('decision_test')->decision($input, 'test-model');
    }
    return new PassResult('Accepted chat input.', $this);
  }

  /**
   * {@inheritdoc}
   */
  public function processOutput(OutputInterface $output): GuardrailResultInterface {
    return new PassResult('Not a Decision request.', $this);
  }

}
