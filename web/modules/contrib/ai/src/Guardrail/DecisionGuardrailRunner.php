<?php

namespace Drupal\ai\Guardrail;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai\Exception\AiSetupFailureException;
use Drupal\ai\Guardrail\Result\GuardrailResultInterface;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\Result\StopResult;
use Drupal\ai\Exception\AiDecisionBlockedException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\Value\JsonValueValidation;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Executes guardrails that declare Decision support over typed content.
 */
final class DecisionGuardrailRunner implements OperationGuardrailHandlerInterface {

  /**
   * Constructs the runner.
   */
  public function __construct(
    #[Autowire(service: 'ai.provider')]
    protected AiProviderPluginManager $providerManager,
    protected GuardrailExecutionContext $guardrailContext,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getOperationType(): string {
    return 'decision';
  }

  /**
   * {@inheritdoc}
   */
  public function preGenerate(PreGenerateResponseEvent $event): void {
    $input = $event->getInput();
    if (!$input instanceof DecisionInput) {
      throw new AiBadRequestException('The Decision operation requires a DecisionInput object.');
    }
    $this->validate($input);
    $this->run($input);
  }

  /**
   * {@inheritdoc}
   */
  public function postGenerate(PostGenerateResponseEvent $event): void {
    $input = $event->getInput();
    $output = $event->getOutput();
    if (!$input instanceof DecisionInput || !$output instanceof DecisionOutput) {
      throw new AiBrokenOutputException('The Decision operation requires typed input and output objects.');
    }
    $this->run($input, $output);
  }

  /**
   * Rejects unsupported checks in either phase before spending provider tokens.
   *
   * Checks in global sets that cannot run on Decision are logged and skipped.
   */
  public function validate(DecisionInput $input): void {
    foreach ($input->getGuardrailSets() as $set) {
      foreach ([AiGuardrailModeEnum::PreGenerate, AiGuardrailModeEnum::PostGenerate] as $phase) {
        $checks = $phase === AiGuardrailModeEnum::PreGenerate ? $set->getPreGenerateGuardrails() : $set->getPostGenerateGuardrails();
        foreach ($checks as $guardrail) {
          $this->supportedGuardrail($set, $guardrail, $phase, TRUE);
        }
      }
    }
  }

  /**
   * Executes a phase, recording every result and aggregating scores per set.
   */
  public function run(DecisionInput $input, ?DecisionOutput $output = NULL): void {
    try {
      // Recheck at this public entry point, including before native guardrails.
      if ($output === NULL) {
        $input->validate();
      }
      else {
        JsonValueValidation::validate($output->getNormalized()->toArray()['answers']);
      }
    }
    catch (\InvalidArgumentException $e) {
      throw $output === NULL
        ? new AiBadRequestException($e->getMessage(), 0, $e)
        : new AiBrokenOutputException($e->getMessage(), 0, $e);
    }
    $phase = $output === NULL ? AiGuardrailModeEnum::PreGenerate : AiGuardrailModeEnum::PostGenerate;
    foreach ($input->getGuardrailSets() as $set) {
      $score = 0.0;
      $messages = [];
      $results = [];
      $checks = $output === NULL ? $set->getPreGenerateGuardrails() : $set->getPostGenerateGuardrails();
      foreach ($checks as $guardrail) {
        $guardrail = $this->supportedGuardrail($set, $guardrail, $phase);
        if ($guardrail === NULL) {
          continue;
        }
        if ($guardrail instanceof NonDeterministicGuardrailInterface) {
          if ($this->guardrailContext->isActive()) {
            continue;
          }
          $guardrail->setAiPluginManager($this->providerManager);
          $result = $this->guardrailContext->run(fn () => $this->process($guardrail, $input, $output));
        }
        else {
          $result = $this->process($guardrail, $input, $output);
        }
        if (!$result instanceof PassResult && !$result instanceof StopResult) {
          throw new AiSetupFailureException('Decision guardrails only support pass or stop results; rewriting is unsupported.');
        }
        $input->addGuardrailResult($result, $phase);
        $results[] = $result;
        if ($result instanceof StopResult) {
          if (!is_finite($result->getScore()) || $result->getScore() < 0) {
            throw new AiSetupFailureException('Decision guardrail scores must be finite and nonnegative.');
          }
          $score += $result->getScore();
          $messages[] = $result->getMessage();
          if ($score >= $set->getStopThreshold()) {
            throw new AiDecisionBlockedException(implode(' ', $messages), $phase, $results);
          }
        }
      }
    }
  }

  /**
   * Checks declared support instead of interpreting a silent skip as a pass.
   *
   * Global sets apply to every operation, so a check there that cannot run on
   * Decision returns NULL to be skipped instead of failing every Decision
   * call. Sets the caller attached fail closed.
   */
  private function supportedGuardrail(AiGuardrailSetInterface $set, ?AiGuardrailInterface $guardrail, AiGuardrailModeEnum $phase, bool $log = FALSE): ?DecisionGuardrailInterface {
    if ($guardrail === NULL) {
      throw new AiSetupFailureException('A configured Decision guardrail plugin is missing.');
    }
    try {
      if ($guardrail instanceof DecisionGuardrailInterface && $guardrail->supportsOperation($this->getOperationType(), $phase) && $guardrail->isAvailable()) {
        return $guardrail;
      }
      $exception = new AiSetupFailureException(sprintf('Guardrail "%s" is unavailable or unsupported for Decision %s checks. Decision checks implement %s.', $guardrail->label(), $phase->value, DecisionGuardrailInterface::class));
    }
    catch (AiSetupFailureException $e) {
      $exception = $e;
    }
    if (!in_array($set->id(), $this->configFactory->get('ai.settings')->get('global_guardrails') ?? [], TRUE)) {
      throw $exception;
    }
    if ($log) {
      $this->loggerFactory->get('ai')->warning('Skipped guardrail "@guardrail" in global guardrail set "@set" for Decision @phase checks: @reason', [
        '@guardrail' => $guardrail->label(),
        '@set' => $set->label(),
        '@phase' => $phase->value,
        '@reason' => $exception->getMessage(),
      ]);
    }
    return NULL;
  }

  /**
   * Runs a check that declared support for the current phase.
   */
  private function process(DecisionGuardrailInterface $guardrail, DecisionInput $input, ?DecisionOutput $output): GuardrailResultInterface {
    return $output === NULL ? $guardrail->processDecisionInput($input) : $guardrail->processDecisionOutput($output);
  }

}
