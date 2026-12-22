<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiSetupFailureException;
use Drupal\ai\Guardrail\AiGuardrailInterface;
use Drupal\ai\Guardrail\AiGuardrailPluginBase;
use Drupal\ai\Guardrail\AiGuardrailSetInterface;
use Drupal\ai\Guardrail\GuardrailExecutionContext;
use Drupal\ai\Guardrail\OperationAwareGuardrailInterface;
use Drupal\ai\Guardrail\Result\GuardrailResultInterface;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\OperationType\InputInterface;
use Drupal\ai\OperationType\OutputInterface;
use Drupal\ai\Plugin\AiGuardrail\RegexpGuardrail;
use Drupal\ai\OperationType\Decision\DecisionRequestValidator;
use Drupal\ai\EventSubscriber\DecisionValidationEventSubscriber;
use Drupal\ai\Exception\AiDecisionBlockedException;
use Drupal\ai\Guardrail\DecisionGuardrailRunner;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Rechecks mutable request content at execution and guardrail boundaries.
 *
 * @group ai
 */
#[Group('ai')]
class DecisionContentValidationTest extends TestCase {

  /**
   * Objects introduced through references cannot bypass execution validation.
   *
   * @dataProvider validationBoundaries
   */
  #[DataProvider('validationBoundaries')]
  public function testContentIsRechecked(string $boundary): void {
    $content = ['text' => 'Original'];
    $input = new DecisionInput(['ticket' => &$content], ['q' => new NoulQuestion('Check')]);
    $content = (object) ['text' => 'BLOCK_ME'];
    $this->expectException(AiBadRequestException::class);
    $this->expectExceptionMessage('objects and resources are unsupported');
    switch ($boundary) {
      case 'provider':
        DecisionRequestValidator::validate($input, new DecisionCapabilities([
          AiModelCapability::DecisionNoul,
          AiModelCapability::DecisionStructuredState,
        ]), 'test', 'test-model');
        break;

      case 'event':
        // Pre-generation checks never consult the final provider manager.
        $manager = (new \ReflectionClass(AiProviderPluginManager::class))->newInstanceWithoutConstructor();
        (new DecisionValidationEventSubscriber($manager))->preGenerate(new PreGenerateResponseEvent('test', 'test', 'decision', [], $input, 'test-model'));
        break;

      case 'guardrail':
        $this->runner()->run($input);
        break;
    }
  }

  /**
   * Provides the public entry points that must reject unsupported content.
   */
  public static function validationBoundaries(): array {
    return [['provider'], ['event'], ['guardrail']];
  }

  /**
   * Nested array content is still inspected with its original characters.
   */
  public function testNestedArrayIsBlocked(): void {
    $guardrail = new RegexpGuardrail(['regexp_pattern' => '/BLOCK\nME/'], 'regexp_guardrail', ['label' => 'RegEx']);
    $this->expectException(AiDecisionBlockedException::class);
    $this->runner()->run($this->guardedInput($guardrail, ['ticket' => ['text' => "BLOCK\nME"]]));
  }

  /**
   * Subclasses of built-in checks inherit their declared Decision support.
   */
  public function testSubclassInheritsDecisionSupport(): void {
    $guardrail = new class(['regexp_pattern' => '/BLOCK/'], 'regexp_guardrail', ['label' => 'RegEx']) extends RegexpGuardrail {};
    $this->expectException(AiDecisionBlockedException::class);
    $this->runner()->run($this->guardedInput($guardrail, 'BLOCK'));
  }

  /**
   * Declaring support is not enough without typed Decision processing.
   */
  public function testDeclaredSupportRequiresDecisionProcessing(): void {
    $guardrail = new class([], 'aware', ['label' => 'Aware']) extends AiGuardrailPluginBase implements OperationAwareGuardrailInterface {

      /**
       * {@inheritdoc}
       */
      public function supportsOperation(string $operation_type, AiGuardrailModeEnum $phase): bool {
        return TRUE;
      }

      /**
       * {@inheritdoc}
       */
      public function processInput(InputInterface $input): GuardrailResultInterface {
        return new PassResult('Checked', $this);
      }

      /**
       * {@inheritdoc}
       */
      public function processOutput(OutputInterface $output): GuardrailResultInterface {
        return new PassResult('Checked', $this);
      }

    };
    $this->expectException(AiSetupFailureException::class);
    $this->expectExceptionMessage('unsupported');
    $this->runner()->run($this->guardedInput($guardrail, 'Safe'));
  }

  /**
   * Builds an input with one pre-generation set holding the given check.
   */
  private function guardedInput(AiGuardrailInterface $guardrail, mixed $state): DecisionInput {
    $set = $this->createStub(AiGuardrailSetInterface::class);
    $set->method('id')->willReturn('test');
    $set->method('getPreGenerateGuardrails')->willReturn([$guardrail]);
    $set->method('getStopThreshold')->willReturn(1.0);
    $input = new DecisionInput($state, ['q' => new NoulQuestion('Check')]);
    $input->setGuardrailSets([$set]);
    return $input;
  }

  /**
   * Builds the deterministic runner without a Drupal container or transport.
   */
  private function runner(): DecisionGuardrailRunner {
    // Deterministic checks never consult the final provider manager service.
    $manager = (new \ReflectionClass(AiProviderPluginManager::class))->newInstanceWithoutConstructor();
    // No global sets: every set here is caller-attached and fails closed.
    $settings = $this->createStub(ImmutableConfig::class);
    $settings->method('get')->willReturn([]);
    $config_factory = $this->createStub(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($settings);
    return new DecisionGuardrailRunner($manager, new GuardrailExecutionContext(), $config_factory, $this->createStub(LoggerChannelFactoryInterface::class));
  }

}
