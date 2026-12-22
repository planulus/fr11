<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision;

use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\OperationType\Decision\DecisionRequestValidator;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\BoxQuestion;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\GenericType\GenericFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks actual request semantics independently of provider transport.
 *
 * @group ai
 */
#[CoversClass(DecisionRequestValidator::class)]
#[CoversClass(DecisionCapabilities::class)]
#[Group('ai')]
class DecisionRequestValidatorTest extends TestCase {

  /**
   * Supported field shapes and their distinct required features.
   */
  public static function requests(): array {
    return [
      'image files' => [
        new DecisionInput('Text', ['q' => new NoulQuestion('Does the second photo show the first item?')], [
          new ImageFile('reference', 'image/png', 'reference.png'),
          new ImageFile('target', 'image/jpeg', 'target.jpg'),
        ]),
        [Capability::DecisionImageFiles, Capability::DecisionNoul],
      ],
      'bare noul' => [new DecisionInput('Text', ['q' => new NoulQuestion('Q')]), [Capability::DecisionNoul]],
      'string criteria' => [
        new DecisionInput('Text', ['q' => new NoulQuestion('Q', ['true' => 'Yes', 'false' => 'No'])]),
        [Capability::DecisionNoul, Capability::DecisionNoulCriteria],
      ],
      'structured criteria' => [
        new DecisionInput('Text', ['q' => new NoulQuestion('Q', ['true' => ['example' => 'Yes'], 'false' => 'No'])]),
        [Capability::DecisionNoul, Capability::DecisionNoulCriteria, Capability::DecisionStructuredNoulCriteria],
      ],
      'structured input' => [
        new DecisionInput(['text' => 'Text'], ['q' => new NoulQuestion(['question' => 'Q'])]),
        [Capability::DecisionStructuredState, Capability::DecisionNoul, Capability::DecisionStructuredInstructions],
      ],
      'bare choice' => [
        new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Q', ['a'])]),
        [Capability::DecisionChoice],
      ],
      'described choice' => [
        new DecisionInput('Text', ['q' => new ChoiceQuestion('Q', ['a' => 'A'])]),
        [Capability::DecisionChoice, Capability::DecisionChoiceDescriptions],
      ],
      'structured choice' => [
        new DecisionInput('Text', ['q' => new ChoiceQuestion('Q', ['a' => ['label' => 'A']])]),
        [
          Capability::DecisionChoice,
          Capability::DecisionChoiceDescriptions,
          Capability::DecisionStructuredChoiceDescriptions,
        ],
      ],
      'score' => [
        new DecisionInput('Text', ['q' => new ScoreQuestion('Q', ['Low', 'High'])]),
        [Capability::DecisionScore],
      ],
      'structured score' => [
        new DecisionInput('Text', ['q' => new ScoreQuestion('Q', ['Low', ['label' => 'High']])]),
        [Capability::DecisionScore, Capability::DecisionStructuredScoreLevels],
      ],
      'mixed' => [
        new DecisionInput('Text', ['a' => new NoulQuestion('Q'), 'b' => new ScoreQuestion('Q', ['Low', 'High'])]),
        [Capability::DecisionMultipleQuestions, Capability::DecisionNoul, Capability::DecisionScore],
      ],
      'box' => [
        new DecisionInput('Text', [
          'present' => new NoulQuestion('Is there a mug in the photo?'),
          'mug' => new BoxQuestion('the mug in the photo'),
        ], [new ImageFile('photo', 'image/png', 'photo.png')]),
        [
          Capability::DecisionMultipleQuestions,
          Capability::DecisionImageFiles,
          Capability::DecisionNoul,
          Capability::DecisionBox,
        ],
      ],
    ];
  }

  /**
   * Each derived feature is required; no validation changes the request.
   *
   * @dataProvider requests
   */
  #[DataProvider('requests')]
  public function testRequiredFeatures(DecisionInput $input, array $required): void {
    $before = $input->toString();
    $this->assertSame($required, DecisionRequestValidator::getRequiredCapabilities($input));
    DecisionRequestValidator::validate($input, new DecisionCapabilities($required), 'provider', 'model');
    // Keep the profile valid while excluding all tested optional features.
    $basic = new DecisionCapabilities([Capability::DecisionNoul]);
    if ($required !== [Capability::DecisionNoul]) {
      try {
        DecisionRequestValidator::validate($input, $basic, 'provider', 'model');
        $this->fail('An undeclared feature must be rejected.');
      }
      catch (AiMissingFeatureException $e) {
        $this->assertStringContainsString('provider "provider", model "model"', $e->getMessage());
        $this->assertStringContainsString('decision_', $e->getMessage());
      }
    }
    $this->assertSame($before, $input->toString());
  }

  /**
   * String criteria support does not imply structured criteria support.
   */
  public function testStructuredCriteriaNeedTheirOwnDeclaration(): void {
    $profile = new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionNoulCriteria]);
    DecisionRequestValidator::validate(self::requests()['string criteria'][0], $profile, 'p', 'm');
    $this->expectException(AiMissingFeatureException::class);
    $this->expectExceptionMessage('question "q"');
    DecisionRequestValidator::validate(self::requests()['structured criteria'][0], $profile, 'p', 'm');
  }

  /**
   * Count failures report actual and allowed counts with question context.
   */
  public static function overflows(): array {
    return [
      'choices' => [
        new DecisionInput('', ['q' => ChoiceQuestion::fromOptions('Q', range(1, 256))]),
        new DecisionCapabilities([Capability::DecisionChoice], maxChoiceOptions: 255),
        '256 choice options; the maximum is 255',
      ],
      'scores' => [
        new DecisionInput('', ['q' => new ScoreQuestion('Q', array_fill(0, 11, 'Level'))]),
        new DecisionCapabilities([Capability::DecisionScore], maxScoreLevels: 10),
        '11 score levels; the maximum is 10',
      ],
      'questions' => [
        new DecisionInput('', [
          'a' => new NoulQuestion('Q'),
          'b' => new NoulQuestion('Q'),
          'c' => new NoulQuestion('Q'),
        ]),
        new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionMultipleQuestions], maxQuestions: 2),
        '3 questions; the maximum is 2',
      ],
      'files' => [
        new DecisionInput('', ['q' => new NoulQuestion('Q')], [
          new ImageFile('a', 'image/png'),
          new ImageFile('b', 'image/png'),
          new ImageFile('c', 'image/png'),
        ]),
        new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionImageFiles], maxFiles: 2),
        '3 files; the maximum is 2',
      ],
      'choice minimum' => [
        new DecisionInput('', ['q' => ChoiceQuestion::fromOptions('Q', ['a'])]),
        new DecisionCapabilities([Capability::DecisionChoice], minChoiceOptions: 2),
        '1 choice options; the minimum is 2',
      ],
    ];
  }

  /**
   * Counts on a declared minimum or maximum are accepted unchanged.
   */
  public function testChoiceBoundariesAccepted(): void {
    $profile = new DecisionCapabilities([Capability::DecisionChoice], maxChoiceOptions: 3, minChoiceOptions: 2);
    foreach ([2, 3] as $count) {
      $input = new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Q', range(1, $count))]);
      $before = $input->toString();
      DecisionRequestValidator::validate($input, $profile, 'p', 'm');
      $this->assertSame([Capability::DecisionChoice], DecisionRequestValidator::getRequiredCapabilities($input));
      $this->assertSame($before, $input->toString());
    }
    $exact = new DecisionCapabilities([Capability::DecisionChoice], maxChoiceOptions: 2, minChoiceOptions: 2);
    DecisionRequestValidator::validate(new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Q', ['a', 'b'])]), $exact, 'p', 'm');
    $this->expectException(AiBadRequestException::class);
    $this->expectExceptionMessage('question "q": supplied 1 choice options; the minimum is 2.');
    DecisionRequestValidator::validate(new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Q', ['a'])]), $exact, 'p', 'm');
  }

  /**
   * Only images are supported, whatever the model declares.
   */
  public function testNonImageFilesRejected(): void {
    $input = new DecisionInput('Text', ['q' => new NoulQuestion('Q')], [
      new ImageFile('photo', 'image/png', 'photo.png'),
      new GenericFile('%PDF', 'application/pdf', 'manual.pdf'),
    ]);
    $this->assertSame([Capability::DecisionImageFiles, Capability::DecisionNoul], DecisionRequestValidator::getRequiredCapabilities($input));
    $this->expectException(AiBadRequestException::class);
    $this->expectExceptionMessage('Decision requests support image files only; file 2 is application/pdf.');
    $profile = new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionImageFiles]);
    DecisionRequestValidator::validate($input, $profile, 'p', 'm');
  }

  /**
   * A box question needs an image, after its own capability is checked.
   */
  public function testBoxNeedsImage(): void {
    $input = new DecisionInput('Text', ['mug' => new BoxQuestion('the mug in the photo')]);
    $this->assertSame([Capability::DecisionBox], DecisionRequestValidator::getRequiredCapabilities($input));
    try {
      DecisionRequestValidator::validate($input, new DecisionCapabilities([Capability::DecisionNoul]), 'p', 'm');
      $this->fail('A model without box support must reject the question type.');
    }
    catch (AiMissingFeatureException $e) {
      $this->assertStringContainsString('question "mug" does not declare support for decision_box', $e->getMessage());
    }
    $this->expectException(AiBadRequestException::class);
    $this->expectExceptionMessage('Decision provider "p", model "m", question "mug": a box question needs at least one image file to search.');
    $profile = new DecisionCapabilities([
      Capability::DecisionNoul,
      Capability::DecisionImageFiles,
      Capability::DecisionBox,
    ]);
    DecisionRequestValidator::validate($input, $profile, 'p', 'm');
  }

  /**
   * Unknown numeric ceilings do not invent provider limits.
   *
   * @dataProvider overflows
   */
  #[DataProvider('overflows')]
  public function testCountLimits(DecisionInput $input, DecisionCapabilities $profile, string $message): void {
    DecisionRequestValidator::validate($input, new DecisionCapabilities($profile->getCapabilities()), 'p', 'm');
    $this->expectException(AiBadRequestException::class);
    $this->expectExceptionMessage($message);
    DecisionRequestValidator::validate($input, $profile, 'p', 'm');
  }

  /**
   * Incremental empty inputs may be constructed but cannot be executed.
   */
  public function testEmptyExecutionRejected(): void {
    $this->expectException(AiBadRequestException::class);
    DecisionRequestValidator::validate(new DecisionInput(''), new DecisionCapabilities([Capability::DecisionNoul]), 'p', 'm');
  }

  /**
   * Capability filtering rejects unknown values and unrelated operations.
   */
  public function testFilteringAndCandidateEligibility(): void {
    $basic = new DecisionCapabilities([Capability::DecisionNoul]);
    $criteria = new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionNoulCriteria]);
    $required = DecisionRequestValidator::getRequiredCapabilities(self::requests()['string criteria'][0]);
    $this->assertFalse($basic->supports($required));
    $this->assertTrue($criteria->supports($required));
    $this->assertFalse($criteria->supports(['decision_noul']));
    $this->assertFalse($criteria->supports([Capability::ChatWithImageVision]));
    $this->assertNull($criteria->maxQuestions);
    foreach ($required as $capability) {
      $this->assertSame('decision', $capability->getBaseOperationType());
      $this->assertNotEmpty($capability->getTitle());
      $this->assertNotEmpty($capability->getDescription());
    }
  }

  /**
   * Inconsistent declarations cannot be constructed.
   */
  public static function invalidProfiles(): array {
    return [
      'no types' => [[]],
      'unrelated' => [[Capability::ChatWithImageVision]],
      'missing basic criteria' => [[Capability::DecisionNoul, Capability::DecisionStructuredNoulCriteria]],
      'missing choice' => [[Capability::DecisionNoul, Capability::DecisionChoiceDescriptions]],
      'missing descriptions' => [[Capability::DecisionChoice, Capability::DecisionStructuredChoiceDescriptions]],
      'missing score' => [[Capability::DecisionNoul, Capability::DecisionStructuredScoreLevels]],
      'choice minimum' => [[Capability::DecisionChoice], 0],
      'score minimum' => [[Capability::DecisionScore], NULL, 1],
      'no questions' => [[Capability::DecisionNoul], NULL, NULL, 0],
      'multiple without support' => [[Capability::DecisionNoul], NULL, NULL, 2],
      'contradictory single limit' => [
        [Capability::DecisionNoul, Capability::DecisionMultipleQuestions],
        NULL,
        NULL,
        1,
      ],
      'files without support' => [[Capability::DecisionNoul], NULL, NULL, NULL, 2],
      'box without images' => [[Capability::DecisionNoul, Capability::DecisionBox]],
      'box only' => [[Capability::DecisionImageFiles, Capability::DecisionBox]],
      'no files' => [[Capability::DecisionNoul, Capability::DecisionImageFiles], NULL, NULL, NULL, 0],
      'choice minimum below one' => [[Capability::DecisionChoice], NULL, NULL, NULL, NULL, 0],
      'choice minimum without support' => [[Capability::DecisionNoul], NULL, NULL, NULL, NULL, 2],
      'choice minimum above maximum' => [[Capability::DecisionChoice], 2, NULL, NULL, NULL, 3],
    ];
  }

  /**
   * Numeric and feature declarations agree with structural requirements.
   *
   * @dataProvider invalidProfiles
   */
  #[DataProvider('invalidProfiles')]
  public function testInvalidProfile(array $features, ?int $choices = NULL, ?int $scores = NULL, ?int $questions = NULL, ?int $files = NULL, ?int $min_choices = NULL): void {
    $this->expectException(\InvalidArgumentException::class);
    new DecisionCapabilities($features, $choices, $scores, $questions, $files, $min_choices);
  }

}
