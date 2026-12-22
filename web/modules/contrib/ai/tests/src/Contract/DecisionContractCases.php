<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Contract;

use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\BoxQuestion;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\QuestionInterface;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\GenericType\ImageFile;

/**
 * Fresh, provider-independent inputs and wire-neutral response fixtures.
 *
 * Expected requirements are explicit: never derive them using the validator
 * under test. Responses remain arrays so malformed fixtures reach the provider.
 */
final class DecisionContractCases {

  /**
   * A 300x300 PNG and a 300x300 baseline JPEG, so file order is observable.
   *
   * PNG and JPEG are the formats image-capable Decision models accept, and
   * 300 pixels per side is within every known model's size limits.
   */
  private const IMAGES = [
    [
      'image/png',
      'reference.png',
      // cspell:disable-next-line
      'iVBORw0KGgoAAAANSUhEUgAAASwAAAEsCAIAAAD2HxkiAAAACXBIWXMAAA7EAAAOxAGVKw4bAAACeUlEQVR42u3TMQ0AQAjAwOcFMeAP72hgYrmT0KSRXQ+48yUAE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCQETggkBE4IJAROCCcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYSACcGEgAnBhIAJwYRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCwIRgQsCEYELAhGBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhYEIwIWBCMCFgQjAhmFACMCGYEDAhmBAwIZgQMCGYEDAhmBAwIZgQMCGYEDAhmBAwIZgQMCGYEDAhmBAwIZgQMCGYEDAhmBAwIZgQMCGYEDAhmBAwIZgQMCGYEDAhmBDYGXMBAzUR91RoAAAAAElFTkSuQmCC',
    ],
    [
      'image/jpeg',
      'target.jpg',
      // cspell:disable-next-line
      '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNzUK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8AAEQgBLAEsAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A5aiiivtD5UKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooA//2Q==',
    ],
  ];

  /**
   * Builds fresh image files in a fixed order.
   *
   * @return \Drupal\ai\OperationType\GenericType\ImageFile[]
   *   The images.
   */
  public static function images(int $count): array {
    $images = [];
    for ($i = 0; $i < $count; $i++) {
      [$mime_type, $filename, $base64] = self::IMAGES[$i % count(self::IMAGES)];
      $images[] = new ImageFile((string) base64_decode($base64, TRUE), $mime_type, $filename);
    }
    return $images;
  }

  /**
   * Builds a minimal question supported by the expected model profile.
   */
  public static function question(DecisionCapabilities $profile, string|array $instructions = 'Evaluate the text.'): QuestionInterface {
    if ($profile->has(Capability::DecisionNoul)) {
      return new NoulQuestion($instructions);
    }
    if ($profile->has(Capability::DecisionChoice)) {
      return ChoiceQuestion::fromOptions($instructions, self::options(self::minimumOptions($profile)));
    }
    return new ScoreQuestion($instructions, ['Low', 'High']);
  }

  /**
   * The smallest option count a choice question needs for this profile.
   *
   * A declared minimum is at least 1, which the constructor guarantees. An
   * undeclared minimum generates the single-option request that any choice
   * model without a declared minimum must accept.
   */
  public static function minimumOptions(DecisionCapabilities $profile): int {
    return $profile->minChoiceOptions ?? 1;
  }

  /**
   * Builds option keys in a fixed order.
   *
   * @return string[]
   *   The keys option_1 to option_$count.
   */
  public static function options(int $count): array {
    return array_map(static fn (int $i): string => 'option_' . $i, range(1, $count));
  }

  /**
   * Exercises each optional feature without assuming noul support.
   *
   * @return array<string, array{0: \Drupal\ai\OperationType\Decision\DecisionInput, 1: array}>
   *   Named input/required-capability pairs.
   */
  public static function requests(DecisionCapabilities $profile): array {
    $basic = self::question($profile);
    $type = match ($basic->getType()) {
      'noul' => Capability::DecisionNoul,
      'choice' => Capability::DecisionChoice,
      'score' => Capability::DecisionScore,
    };
    $options = self::options(self::minimumOptions($profile));
    $cases = [
      'noul' => [
        new DecisionInput('Text', ['q' => new NoulQuestion('Q')]),
        [Capability::DecisionNoul],
      ],
      'custom criteria' => [
        new DecisionInput('Text', ['q' => new NoulQuestion('Q', ['true' => 'Yes', 'false' => 'No'])]),
        [Capability::DecisionNoul, Capability::DecisionNoulCriteria],
      ],
      'structured criteria' => [
        new DecisionInput('Text', ['q' => new NoulQuestion('Q', ['true' => ['examples' => ['Yes']], 'false' => 'No'])]),
        [Capability::DecisionNoul, Capability::DecisionNoulCriteria, Capability::DecisionStructuredNoulCriteria],
      ],
      'choice' => [
        new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Q', $options)]),
        [Capability::DecisionChoice],
      ],
      'choice descriptions' => [
        new DecisionInput('Text', ['q' => new ChoiceQuestion('Q', array_combine($options, array_map('ucfirst', $options)))]),
        [Capability::DecisionChoice, Capability::DecisionChoiceDescriptions],
      ],
      'structured choices' => [
        new DecisionInput('Text', ['q' => new ChoiceQuestion('Q', array_combine($options, array_map(static fn (string $key): array => ['examples' => [ucfirst($key)]], $options)))]),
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
      'structured levels' => [
        new DecisionInput('Text', ['q' => new ScoreQuestion('Q', ['Low', ['examples' => ['High']]])]),
        [Capability::DecisionScore, Capability::DecisionStructuredScoreLevels],
      ],
      'structured state' => [
        new DecisionInput([
          'ticket' => ['text' => "Original\ntext", 'active' => TRUE, 'missing' => NULL],
        ], ['q' => $basic]),
        [$type, Capability::DecisionStructuredState],
      ],
      'structured instructions' => [
        new DecisionInput('Text', ['q' => self::question($profile, ['task' => 'Evaluate', 'examples' => ['A', 'B']])]),
        [$type, Capability::DecisionStructuredInstructions],
      ],
      'multiple questions' => [
        new DecisionInput('Text', ['01' => $basic, '1' => self::question($profile)]),
        [$type, Capability::DecisionMultipleQuestions],
      ],
      'image file' => [
        new DecisionInput('Text', ['q' => self::question($profile, 'Does the photo match the text?')], self::images(1)),
        [$type, Capability::DecisionImageFiles],
      ],
      'box' => [
        new DecisionInput('Text', ['q' => new BoxQuestion('Find the item described by the text in the photo.')], self::images(1)),
        [Capability::DecisionImageFiles, Capability::DecisionBox],
      ],
    ];
    // A model limited to one file would reject two for their count instead.
    if (!$profile->has(Capability::DecisionImageFiles) || $profile->maxFiles === NULL || $profile->maxFiles >= 2) {
      $cases['image files'] = [
        new DecisionInput('Text', ['q' => self::question($profile, 'Does the second photo show the item in the first?')], self::images(2)),
        [$type, Capability::DecisionImageFiles],
      ];
    }
    return $cases;
  }

  /**
   * Builds valid answers without using production answer factories.
   *
   * @return array
   *   A response with model, usage (input/output/total), and keyed answers.
   */
  public static function response(DecisionInput $input, string $model): array {
    $answers = [];
    foreach ($input->getQuestions() as $id => $question) {
      $answer = ['type' => $question->getType()];
      if ($question->getType() === 'noul') {
        $answer['noul'] = 0.75;
      }
      elseif ($question->getType() === 'box') {
        $answer['box'] = ['top' => 0.25, 'bottom' => 0.75, 'left' => 0.125, 'right' => 0.875];
        $answer['confidence'] = 0.9;
      }
      else {
        $criteria = $question->getCriteria();
        $probabilities = array_fill_keys(array_keys($criteria), 0.0);
        $probabilities[array_key_first($criteria)] = 1.0;
        $answer['probabilities'] = $probabilities;
        $answer['confidence'] = 1.0;
        if ($question->getType() === 'choice') {
          $answer['choice'] = (string) array_key_first($criteria);
        }
        else {
          $answer['legend'] = $criteria;
          $answer['score'] = 0.0;
        }
      }
      $answers[$id] = $answer;
    }
    return [
      'model' => $model,
      'usage' => ['input' => 10, 'output' => 2, 'total' => 12],
      'answers' => $answers,
    ];
  }

  /**
   * Builds a response that refuses one question and answers any other.
   *
   * @return array{0: \Drupal\ai\OperationType\Decision\DecisionInput, 1: array}|null
   *   An input/response pair, or NULL when the profile does not declare
   *   refusals. Question "refused" is declined; with multiple questions,
   *   question "answered" keeps a valid answer.
   */
  public static function refusal(DecisionCapabilities $profile, string $model): ?array {
    if (!$profile->has(Capability::DecisionRefusals)) {
      return NULL;
    }
    $questions = ['refused' => self::question($profile)];
    if ($profile->has(Capability::DecisionMultipleQuestions) && ($profile->maxQuestions === NULL || $profile->maxQuestions >= 2)) {
      $questions['answered'] = self::question($profile);
    }
    $input = new DecisionInput('Text', $questions);
    $response = self::response($input, $model);
    $response['answers']['refused'] = ['type' => 'refusal'];
    return [$input, $response];
  }

  /**
   * Builds count boundary inputs only for explicitly known limits.
   *
   * Known maxima yield the maximum and one more; a known choice minimum above
   * one yields the minimum and one fewer. A minimum equal to the maximum is
   * already covered by the maximum's accepted case.
   *
   * @return \Generator<string, array{0: \Drupal\ai\OperationType\Decision\DecisionInput, 1: bool}>
   *   Named input/accepted pairs. Unsupported multiple questions stay separate.
   */
  public static function boundaries(DecisionCapabilities $profile): \Generator {
    $minimum = $profile->minChoiceOptions;
    if ($minimum !== NULL && $minimum > 1) {
      foreach ([$minimum - 1, $minimum] as $count) {
        if ($count !== $profile->maxChoiceOptions) {
          $question = ChoiceQuestion::fromOptions('Pick', self::options($count));
          yield "choices/$count" => [new DecisionInput('Text', ['q' => $question]), $count === $minimum];
        }
      }
    }
    $limits = [
      'choices' => $profile->maxChoiceOptions,
      'levels' => $profile->maxScoreLevels,
      'questions' => $profile->maxQuestions,
      'files' => $profile->maxFiles,
    ];
    foreach ($limits as $kind => $maximum) {
      if ($maximum === NULL || ($kind === 'questions' && !$profile->has(Capability::DecisionMultipleQuestions))) {
        continue;
      }
      foreach ([$maximum, $maximum + 1] as $count) {
        $questions = match ($kind) {
          'choices' => ['q' => ChoiceQuestion::fromOptions('Pick', self::options($count))],
          'levels' => ['q' => new ScoreQuestion('Rate', array_fill(0, $count, 'Level'))],
          'questions' => array_combine(array_map(static fn (int $i): string => 'q_' . $i, range(1, $count)), array_fill(0, $count, self::question($profile))),
          'files' => ['q' => self::question($profile)],
        };
        $files = $kind === 'files' ? self::images($count) : [];
        yield "$kind/$count" => [new DecisionInput('Text', $questions, $files), $count === $maximum];
      }
    }
  }

  /**
   * Supplies malformed answers applicable to a model's supported types.
   *
   * @return \Generator<string, array{0: \Drupal\ai\OperationType\Decision\DecisionInput, 1: array}>
   *   Named input/response pairs.
   */
  public static function malformed(DecisionCapabilities $profile, string $model): \Generator {
    foreach (['noul', 'choice', 'score', 'box'] as $name) {
      [$input, $required] = self::requests($profile)[$name];
      if (!$profile->supports($required)) {
        continue;
      }
      $response = self::response($input, $model);
      yield "$name/missing answer" => [$input, array_replace($response, ['answers' => []])];
      $answer = $response['answers']['q'];
      $wrong_type = $name === 'noul'
        ? ['type' => 'choice', 'choice' => 'a', 'probabilities' => ['a' => 1.0], 'confidence' => 1.0]
        : ['type' => 'noul', 'noul' => 0.5];
      $bad = ['wrong type' => $wrong_type];
      if (!$profile->has(Capability::DecisionRefusals)) {
        // Only models that declare refusals may decline a question.
        $bad['refusal'] = ['type' => 'refusal'];
      }
      if ($name === 'noul') {
        foreach ([-0.1, 1.1, 'bad', NULL] as $i => $value) {
          $bad["noul/$i"] = array_replace($answer, ['noul' => $value]);
        }
      }
      elseif ($name === 'box') {
        $bad['missing box'] = array_diff_key($answer, ['box' => TRUE]);
        $bad['missing edge'] = array_replace($answer, ['box' => array_diff_key($answer['box'], ['left' => TRUE])]);
        foreach ([-0.1, 1.1, 'bad', NULL] as $i => $value) {
          $bad["edge/$i"] = array_replace($answer, ['box' => array_replace($answer['box'], ['left' => $value])]);
        }
        $inverted = [
          'inverted width' => ['left' => 0.8, 'right' => 0.2],
          'inverted height' => ['top' => 0.9, 'bottom' => 0.1],
        ];
        foreach ($inverted as $case => $edges) {
          $bad[$case] = array_replace($answer, ['box' => array_replace($answer['box'], $edges)]);
        }
        $bad['missing confidence'] = array_diff_key($answer, ['confidence' => TRUE]);
        $bad['excess confidence'] = array_replace($answer, ['confidence' => 1.5]);
      }
      else {
        $bad['missing probabilities'] = array_diff_key($answer, ['probabilities' => TRUE]);
        $bad['zero total'] = array_replace($answer, ['probabilities' => array_fill_keys(array_keys($answer['probabilities']), 0.0)]);
        $bad['missing confidence'] = array_diff_key($answer, ['confidence' => TRUE]);
        if ($name === 'choice') {
          $bad['unknown candidate'] = array_replace($answer, [
            'choice' => 'other',
            'probabilities' => ['other' => 1.0],
          ]);
        }
        else {
          $bad['excess total'] = array_replace($answer, ['probabilities' => [1.0, 1.0]]);
          $bad['incomplete levels'] = array_replace($answer, ['probabilities' => [1.0]]);
          $bad['incorrect mean'] = array_replace($answer, ['score' => 0.5, 'probabilities' => [0.1, 0.9]]);
          $bad['changed legend'] = array_replace($answer, ['legend' => ['Changed', 'High']]);
        }
      }
      foreach ($bad as $case => $bad_answer) {
        yield "$name/$case" => [$input, array_replace($response, ['answers' => ['q' => $bad_answer]])];
      }
    }
    if ($profile->has(Capability::DecisionChoice) && ($profile->maxChoiceOptions === NULL || $profile->maxChoiceOptions >= 2) && self::minimumOptions($profile) <= 2) {
      $input = new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Pick', ['a', 'b'])]);
      $response = self::response($input, $model);
      $distributions = [
        'incomplete options' => ['a' => 1.0],
        'excess total' => ['a' => 1.0, 'b' => 1.0],
        'incorrect winner' => ['a' => 0.1, 'b' => 0.9],
        'invalid number' => ['a' => 'bad', 'b' => 1.0],
      ];
      foreach ($distributions as $case => $probabilities) {
        $response['answers']['q']['probabilities'] = $probabilities;
        yield "choice/$case" => [$input, $response];
      }
    }
  }

}
