<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Guardrail;

use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Exception\AiSetupFailureException;
use Drupal\ai\Guardrail\OperationAwareGuardrailInterface;
use Drupal\ai\Plugin\AiGuardrail\InputLengthLimit;
use Drupal\ai\Plugin\AiGuardrail\ModerationGuardrail;
use Drupal\ai\Plugin\AiGuardrail\RegexpGuardrail;
use Drupal\ai\Utility\TokenizerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the operations and phases that built-in guardrails declare.
 *
 * @group ai
 */
#[Group('ai')]
class OperationAwareGuardrailTest extends TestCase {

  /**
   * Built-ins declare only the phases their checks inspect.
   *
   * @dataProvider supportMatrix
   */
  #[DataProvider('supportMatrix')]
  public function testSupportMatrix(string $plugin_id, string $operation_type, bool $pre, bool $post): void {
    $plugin = $this->plugin($plugin_id, ['regexp_pattern' => '/x/', 'max_length' => 10]);
    $this->assertSame($pre, $plugin->supportsOperation($operation_type, AiGuardrailModeEnum::PreGenerate));
    $this->assertSame($post, $plugin->supportsOperation($operation_type, AiGuardrailModeEnum::PostGenerate));
  }

  /**
   * Provides each built-in's expected pre and post support per operation.
   */
  public static function supportMatrix(): array {
    return [
      ['regexp_guardrail', 'chat', TRUE, TRUE],
      ['regexp_guardrail', 'decision', TRUE, TRUE],
      ['regexp_guardrail', 'embeddings', FALSE, FALSE],
      ['input_length_limit', 'chat', TRUE, FALSE],
      ['input_length_limit', 'decision', TRUE, FALSE],
      ['input_length_limit', 'embeddings', FALSE, FALSE],
      ['moderation', 'chat', TRUE, FALSE],
      ['moderation', 'decision', TRUE, FALSE],
      ['moderation', 'embeddings', FALSE, FALSE],
    ];
  }

  /**
   * Decision configurations that cannot apply fail with a reason.
   *
   * @dataProvider unusableDecisionConfigurations
   */
  #[DataProvider('unusableDecisionConfigurations')]
  public function testUnusableDecisionConfiguration(string $plugin_id, array $configuration, string $message): void {
    $plugin = $this->plugin($plugin_id, $configuration);
    // Chat keeps its existing handling of these configurations.
    $this->assertTrue($plugin->supportsOperation('chat', AiGuardrailModeEnum::PreGenerate));
    $this->expectException(AiSetupFailureException::class);
    $this->expectExceptionMessage($message);
    $plugin->supportsOperation('decision', AiGuardrailModeEnum::PreGenerate);
  }

  /**
   * Provides configurations that Decision checks reject before any request.
   */
  public static function unusableDecisionConfigurations(): array {
    return [
      'empty pattern' => ['regexp_guardrail', [], 'require a pattern'],
      'invalid pattern' => ['regexp_guardrail', ['regexp_pattern' => '/[/'], 'regular expression failed'],
      'token counting' => ['input_length_limit', ['max_length' => 10, 'use_tokens' => TRUE], 'unsupported'],
      'no maximum' => ['input_length_limit', ['max_length' => 0], 'require a maximum length'],
    ];
  }

  /**
   * Builds a built-in guardrail without a Drupal container.
   */
  private function plugin(string $plugin_id, array $configuration): OperationAwareGuardrailInterface {
    $definition = ['id' => $plugin_id, 'label' => $plugin_id];
    return match ($plugin_id) {
      'regexp_guardrail' => new RegexpGuardrail($configuration, $plugin_id, $definition),
      'input_length_limit' => new InputLengthLimit($configuration, $plugin_id, $definition, $this->createStub(TokenizerInterface::class)),
      'moderation' => new ModerationGuardrail($configuration, $plugin_id, $definition),
    };
  }

}
