<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\OperationType\Decision\DecisionCapabilityDetails;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the wording of the known-limits summary.
 *
 * @group ai
 */
#[CoversClass(DecisionCapabilityDetails::class)]
#[Group('ai')]
class DecisionCapabilityDetailsTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Profiles and the sentence their limits render to.
   */
  public static function profiles(): array {
    $unknown = 'unknown; checked by the provider';
    return [
      'noul only' => [
        new DecisionCapabilities([Capability::DecisionNoul]),
        "Choice options: not supported. Score levels: not supported. Questions per request: $unknown. Files per request: not supported.",
      ],
      'choice maximum only' => [
        new DecisionCapabilities([Capability::DecisionChoice], maxChoiceOptions: 3, maxQuestions: 1),
        'Choice options: maximum 3. Score levels: not supported. Questions per request: 1. Files per request: not supported.',
      ],
      'choice minimum only' => [
        new DecisionCapabilities([Capability::DecisionChoice], minChoiceOptions: 2),
        "Choice options: minimum 2, maximum $unknown. Score levels: not supported. Questions per request: $unknown. Files per request: not supported.",
      ],
      'all known' => [
        new DecisionCapabilities([
          Capability::DecisionChoice,
          Capability::DecisionScore,
          Capability::DecisionMultipleQuestions,
          Capability::DecisionImageFiles,
        ], maxChoiceOptions: 3, maxScoreLevels: 4, maxQuestions: 2, maxFiles: 1, minChoiceOptions: 2),
        'Choice options: minimum 2, maximum 3. Score levels: 4. Questions per request: 2. Files per request: 1.',
      ],
    ];
  }

  /**
   * Limits are described only for supported question types.
   *
   * @dataProvider profiles
   */
  #[DataProvider('profiles')]
  public function testLimits(DecisionCapabilities $profile, string $expected): void {
    $this->assertSame($expected, (string) DecisionCapabilityDetails::limits($profile)['#markup']);
  }

}
