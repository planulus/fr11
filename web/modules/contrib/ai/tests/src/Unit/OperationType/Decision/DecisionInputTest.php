<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use Drupal\ai\OperationType\GenericType\GenericFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests the decision input.
 *
 * @group ai
 */
#[CoversClass(DecisionInput::class)]
#[Group('ai')]
class DecisionInputTest extends TestCase {

  /**
   * Array question definitions are normalized to question objects.
   */
  public function testConstructorNormalizesArrayDefinitions(): void {
    $input = new DecisionInput('Some text', [
      'urgent' => ['type' => 'noul', 'instructions' => 'Is it urgent?'],
      'team' => new ChoiceQuestion('Which team?', ['a' => NULL]),
    ]);
    $this->assertInstanceOf(NoulQuestion::class, $input->getQuestions()['urgent']);
    $this->assertInstanceOf(ChoiceQuestion::class, $input->getQuestions()['team']);
    $this->assertTrue($input->hasQuestions());
    $this->assertSame('Some text', $input->getState());
  }

  /**
   * The string form is JSON that fromString() reverses.
   */
  public function testStringRoundTrip(): void {
    $input = new DecisionInput(['ticket' => ['subject' => 'Charged twice', 'body' => 'Please refund.']], [
      'refund' => new NoulQuestion('Is a refund requested?', ['true' => 'Asks for money back', 'false' => 'Does not']),
      'team' => new ChoiceQuestion('Which team?', ['billing' => 'Money', 'support' => NULL]),
      'urgency' => new ScoreQuestion('How urgent?', ['Low', 'High']),
    ]);
    $json = $input->toString();
    $this->assertSame($json, (string) $input);
    $this->assertJson($json);

    $copy = DecisionInput::fromString($json);
    $this->assertSame($input->toArray(), $copy->toArray());
    $this->assertSame(['refund', 'team', 'urgency'], array_keys($copy->getQuestions()));
  }

  /**
   * Numeric-looking ids still serialize the questions as a JSON object.
   */
  public function testNumericIdsSerializeAsObject(): void {
    $input = new DecisionInput('text', [
      '0' => ['type' => 'noul', 'instructions' => 'First?'],
      '1' => ['type' => 'noul', 'instructions' => 'Second?'],
    ]);
    $json = $input->toString();
    $decoded = json_decode($json, FALSE);
    $this->assertIsObject($decoded->questions);
    $this->assertSame('Second?', $decoded->questions->{'1'}->instructions);
    $this->assertSame([0, 1], array_keys(DecisionInput::fromString($json)->getQuestions()));
  }

  /**
   * The array form holds state and plain question arrays.
   */
  public function testToArray(): void {
    $input = new DecisionInput('text', ['q' => new NoulQuestion('Yes?')]);
    $this->assertSame([
      'state' => 'text',
      'questions' => ['q' => ['type' => 'noul', 'instructions' => 'Yes?']],
    ], $input->toArray());
  }

  /**
   * A state key is required.
   */
  public function testFromArrayRequiresState(): void {
    $this->expectException(\InvalidArgumentException::class);
    DecisionInput::fromArray(['questions' => []]);
  }

  /**
   * Invalid JSON is rejected.
   */
  public function testFromStringRejectsInvalidJson(): void {
    $this->expectException(\InvalidArgumentException::class);
    DecisionInput::fromString('not json');
  }

  /**
   * Question ids must not be empty.
   */
  public function testAddQuestionRejectsEmptyId(): void {
    $input = new DecisionInput('text');
    $this->assertFalse($input->hasQuestions());
    $this->expectException(\InvalidArgumentException::class);
    $input->addQuestion(' ', new NoulQuestion('Yes?'));
  }

  /**
   * Debug data behaves like every other AI module input.
   */
  public function testDebugDataIsInherited(): void {
    $input = new DecisionInput('text');
    $input->setDebugDataValue('source', 'test');
    $this->assertSame(['source' => 'test'], $input->getDebugData());
  }

  /**
   * Every structured input location rejects objects hidden inside arrays.
   *
   * @dataProvider structuredLocations
   */
  #[DataProvider('structuredLocations')]
  public function testRejectsNestedObjects(string $location): void {
    $hidden = ['nested' => (object) ['text' => 'BLOCK_ME']];
    $question = match ($location) {
      'instructions' => new NoulQuestion($hidden),
      'noul criteria' => new NoulQuestion('Check', ['true' => $hidden, 'false' => 'No']),
      'choice criteria' => new ChoiceQuestion('Pick', ['a' => $hidden]),
      'score criteria' => new ScoreQuestion('Rate', [$hidden, 'High']),
      default => new NoulQuestion('Check'),
    };
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('objects and resources are unsupported');
    new DecisionInput($location === 'state' ? $hidden : 'Text', ['q' => $question]);
  }

  /**
   * Provides all structured content locations in a Decision request.
   */
  public static function structuredLocations(): array {
    return array_map(static fn (string $location): array => [$location], [
      'state', 'instructions', 'noul criteria', 'choice criteria', 'score criteria',
    ]);
  }

  /**
   * A rejected setter cannot replace previously valid content.
   */
  public function testStateSetterRejectsObjects(): void {
    $input = new DecisionInput('Original');
    try {
      $input->setState(['ticket' => (object) ['text' => 'BLOCK_ME']]);
      $this->fail('Nested objects must be rejected.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame('Original', $input->getState());
    }
  }

  /**
   * Files keep their order; setFile() replaces them and getFile() is first.
   */
  public function testFilesKeepOrder(): void {
    $reference = new ImageFile('reference', 'image/png', 'reference.png');
    $target = new ImageFile('target', 'image/jpeg', 'target.jpg');
    $input = new DecisionInput('Listing', ['q' => new NoulQuestion('Q')], ['a' => $reference]);
    $this->assertSame([$reference], $input->getFiles());
    $this->assertSame($input, $input->addFile($target));
    $this->assertSame([$reference, $target], $input->getFiles());
    $this->assertSame($reference, $input->getFile());

    $input->setFile($target);
    $this->assertSame([$target], $input->getFiles());
    $input->setFile(NULL);
    $this->assertSame([], $input->getFiles());
    $this->assertNull($input->getFile());
  }

  /**
   * Files that cannot be sent are rejected without replacing valid ones.
   */
  public static function invalidFiles(): array {
    return [
      'not a file' => ['photo.png'],
      'empty' => [new ImageFile('', 'image/png', 'empty.png')],
      'no MIME type' => [new ImageFile('binary', '', 'unknown')],
    ];
  }

  /**
   * Each entry must be a non-empty file with a MIME type.
   *
   * @dataProvider invalidFiles
   */
  #[DataProvider('invalidFiles')]
  public function testInvalidFilesRejected(mixed $file): void {
    $valid = new ImageFile('photo', 'image/png', 'photo.png');
    $input = new DecisionInput('Text', [], [$valid]);
    try {
      $input->setFiles([$valid, $file]);
      $this->fail('The file must be rejected.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame([$valid], $input->getFiles());
    }
  }

  /**
   * The array form carries file contents; the string form never does.
   */
  public function testFileSerialization(): void {
    $input = new DecisionInput('Listing', ['q' => new NoulQuestion('Q')], [new ImageFile('pixels', 'image/png', 'photo.png')]);
    $this->assertSame([
      'state' => 'Listing',
      'questions' => ['q' => ['type' => 'noul', 'instructions' => 'Q']],
      'files' => [['filename' => 'photo.png', 'mime_type' => 'image/png', 'base64' => base64_encode('pixels')]],
    ], $input->toArray());

    $json = $input->toString();
    $this->assertStringNotContainsString(base64_encode('pixels'), $json);
    $this->assertStringNotContainsString('pixels', $json);
    $this->assertSame([['filename' => 'photo.png', 'mime_type' => 'image/png', 'bytes' => 6]], json_decode($json, TRUE)['files']);

    // The string form lists files without contents, so they are reattached.
    $copy = DecisionInput::fromString($json);
    $this->assertSame([], $copy->getFiles());
    $this->assertSame(array_diff_key($input->toArray(), ['files' => TRUE]), $copy->toArray());
  }

  /**
   * The array form round-trips files and never trusts a class name.
   */
  public function testFilesFromArray(): void {
    $original = new DecisionInput('Text', ['q' => new NoulQuestion('Q')], [
      new ImageFile('pixels', 'image/png', 'photo.png'),
      new GenericFile('notes', 'text/plain', 'notes.txt'),
    ]);
    $copy = DecisionInput::fromArray($original->toArray());
    $this->assertSame($original->toArray(), $copy->toArray());
    $this->assertInstanceOf(ImageFile::class, $copy->getFiles()[0]);
    $this->assertInstanceOf(GenericFile::class, $copy->getFiles()[1]);

    $data_url = DecisionInput::fromArray([
      'state' => 'Text',
      'files' => [['type' => \stdClass::class, 'base64' => 'data:image/gif;base64,' . base64_encode('GIF89a')]],
    ]);
    $this->assertInstanceOf(ImageFile::class, $data_url->getFile());
    $this->assertSame('image/gif', $data_url->getFile()->getMimeType());
    $this->assertSame('GIF89a', $data_url->getFile()->getBinary());

    $object = new ImageFile('photo', 'image/png');
    $this->assertSame($object, DecisionInput::fromArray(['state' => 'Text', 'files' => [$object]])->getFile());
  }

  /**
   * File entries without contents or with invalid base64 are rejected.
   */
  public static function invalidFileEntries(): array {
    return [
      'metadata only' => [['filename' => 'photo.png', 'mime_type' => 'image/png', 'bytes' => 6]],
      'invalid base64' => [['mime_type' => 'image/png', 'base64' => '***']],
      'not a list' => ['photo.png'],
    ];
  }

  /**
   * Metadata-only entries from toString() cannot build a request by accident.
   *
   * @dataProvider invalidFileEntries
   */
  #[DataProvider('invalidFileEntries')]
  public function testFromArrayRejectsInvalidFiles(mixed $entry): void {
    $this->expectException(\InvalidArgumentException::class);
    DecisionInput::fromArray(['state' => 'Text', 'files' => is_array($entry) ? [$entry] : $entry]);
  }

}
