<?php

namespace Drupal\ai\OperationType\Decision;

use Drupal\ai\OperationType\GenericType\FileBaseInterface;
use Drupal\ai\OperationType\GenericType\GenericFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\InputBase;
use Drupal\ai\OperationType\InputInterface;
use Drupal\ai\OperationType\Decision\Value\QuestionFactory;
use Drupal\ai\OperationType\Decision\Value\QuestionInterface;
use Drupal\ai\OperationType\Decision\Value\JsonValueValidation;

/**
 * The input for a decision request: state, typed questions and files.
 *
 * State is the material the model judges (a string, or an array that encodes
 * to a JSON object or list). Questions are keyed by an id of the caller's
 * choosing; the id correlates each answer with its question. Providers control
 * whether IDs reach the model; questions should carry their complete meaning.
 *
 * Files, such as photos, are judged together with the state. They are ordered
 * and providers must keep that order: by convention the first file is the
 * reference and the second the target, so questions can refer to "the photo"
 * or "the second photo". File support is a model capability.
 */
class DecisionInput extends InputBase implements InputInterface {

  /**
   * The questions keyed by id.
   *
   * @var \Drupal\ai\OperationType\Decision\Value\QuestionInterface[]
   */
  private array $questions = [];

  /**
   * The files, in order.
   *
   * @var \Drupal\ai\OperationType\GenericType\FileBaseInterface[]
   */
  private array $files = [];

  /**
   * Constructs a decision input.
   *
   * @param string|array $state
   *   The state to judge.
   * @param array $questions
   *   Questions keyed by id. Each value is a QuestionInterface or an array
   *   definition accepted by QuestionFactory::fromArray().
   * @param \Drupal\ai\OperationType\GenericType\FileBaseInterface[] $files
   *   Files judged with the state, in order.
   *
   * @throws \InvalidArgumentException
   *   When state, instructions or criteria contain invalid JSON data, or a
   *   file is empty or has no MIME type.
   */
  final public function __construct(
    private string|array $state,
    array $questions = [],
    array $files = [],
  ) {
    $this->setQuestions($questions);
    $this->setFiles($files);
    $this->validate();
  }

  /**
   * Creates an input from an array with "state", "questions" and "files" keys.
   *
   * Each file is a FileBaseInterface or an array with "base64" (plain or a
   * data URL), "mime_type" and optionally "filename", as toArray() returns.
   *
   * @param array $values
   *   The values.
   *
   * @return static
   *   The input.
   *
   * @throws \InvalidArgumentException
   *   When the array is malformed.
   */
  public static function fromArray(array $values): static {
    if (!array_key_exists('state', $values)) {
      throw new \InvalidArgumentException('A decision input requires a "state" key.');
    }
    $state = $values['state'];
    if (!is_string($state) && !is_array($state)) {
      throw new \InvalidArgumentException('The decision state must be a string or an array.');
    }
    $questions = $values['questions'] ?? [];
    if (!is_array($questions)) {
      throw new \InvalidArgumentException('The decision questions must be an array keyed by question id.');
    }
    $files = $values['files'] ?? [];
    if (!is_array($files)) {
      throw new \InvalidArgumentException('The decision files must be a list.');
    }
    return new static($state, $questions, array_map(self::fileFromValue(...), array_values($files)));
  }

  /**
   * Creates an input from a JSON string with "state" and "questions" keys.
   *
   * The string form lists files without their contents, so file entries
   * without "base64" are dropped; attach those files with setFiles().
   *
   * @param string $json
   *   The JSON string, as produced by toString().
   *
   * @return static
   *   The input.
   *
   * @throws \InvalidArgumentException
   *   When the string is not a JSON object or is malformed.
   */
  public static function fromString(string $json): static {
    $decoded = json_decode($json, TRUE);
    if (!is_array($decoded)) {
      throw new \InvalidArgumentException('A decision input string must be a JSON object with "state" and "questions" keys.');
    }
    if (isset($decoded['files']) && is_array($decoded['files'])) {
      $decoded['files'] = array_values(array_filter($decoded['files'], static fn (mixed $file): bool => !is_array($file) || array_key_exists('base64', $file)));
    }
    return static::fromArray($decoded);
  }

  /**
   * Gets the state.
   *
   * @return string|array
   *   The state.
   */
  public function getState(): string|array {
    return $this->state;
  }

  /**
   * Sets the state.
   *
   * @param string|array $state
   *   The state.
   *
   * @throws \InvalidArgumentException
   *   When state contains invalid JSON data, objects or resources.
   */
  public function setState(string|array $state): void {
    JsonValueValidation::validate($state);
    $this->state = $state;
  }

  /**
   * Gets the questions keyed by id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\QuestionInterface[]
   *   The questions.
   */
  public function getQuestions(): array {
    return $this->questions;
  }

  /**
   * Replaces all questions.
   *
   * @param array $questions
   *   Questions keyed by id, as objects or array definitions.
   *
   * @throws \InvalidArgumentException
   *   When a question definition is invalid.
   */
  public function setQuestions(array $questions): void {
    $this->questions = [];
    foreach ($questions as $id => $question) {
      $this->addQuestion((string) $id, $question);
    }
  }

  /**
   * Adds or replaces one question.
   *
   * @param string $id
   *   The question id.
   * @param \Drupal\ai\OperationType\Decision\Value\QuestionInterface|array $question
   *   The question object or an array definition.
   *
   * @return static
   *   This input, for chaining.
   *
   * @throws \InvalidArgumentException
   *   When the id is empty or the definition is invalid.
   */
  public function addQuestion(string $id, QuestionInterface|array $question): static {
    if (trim($id) === '') {
      throw new \InvalidArgumentException('A question id must not be empty.');
    }
    if (is_array($question)) {
      $question = QuestionFactory::fromArray($question);
    }
    JsonValueValidation::validate($question->toArray());
    $this->questions[$id] = $question;
    return $this;
  }

  /**
   * Gets the files, in order.
   *
   * @return \Drupal\ai\OperationType\GenericType\FileBaseInterface[]
   *   The files.
   */
  public function getFiles(): array {
    return $this->files;
  }

  /**
   * Replaces all files.
   *
   * @param \Drupal\ai\OperationType\GenericType\FileBaseInterface[] $files
   *   The files, in order.
   *
   * @throws \InvalidArgumentException
   *   When an entry is not a file, is empty or has no MIME type.
   */
  public function setFiles(array $files): void {
    foreach ($files as $file) {
      if (!$file instanceof FileBaseInterface) {
        throw new \InvalidArgumentException('Decision files must implement FileBaseInterface.');
      }
      self::validateFile($file);
    }
    $this->files = array_values($files);
  }

  /**
   * Adds a file after the existing ones.
   *
   * @param \Drupal\ai\OperationType\GenericType\FileBaseInterface $file
   *   The file.
   *
   * @return static
   *   This input, for chaining.
   *
   * @throws \InvalidArgumentException
   *   When the file is empty or has no MIME type.
   */
  public function addFile(FileBaseInterface $file): static {
    self::validateFile($file);
    $this->files[] = $file;
    return $this;
  }

  /**
   * Replaces all files with one file, or removes them.
   *
   * @param \Drupal\ai\OperationType\GenericType\FileBaseInterface|null $file
   *   The file, or NULL to remove every file.
   *
   * @throws \InvalidArgumentException
   *   When the file is empty or has no MIME type.
   */
  public function setFile(?FileBaseInterface $file): void {
    $this->setFiles($file === NULL ? [] : [$file]);
  }

  /**
   * Gets the first file.
   *
   * @return \Drupal\ai\OperationType\GenericType\FileBaseInterface|null
   *   The first file, or NULL when there are none.
   */
  public function getFile(): ?FileBaseInterface {
    return $this->files[0] ?? NULL;
  }

  /**
   * Rechecks content before execution, including mutable custom questions.
   *
   * @throws \InvalidArgumentException
   *   When state or question content cannot be inspected as plain JSON data,
   *   or a file is empty or has no MIME type.
   */
  public function validate(): void {
    JsonValueValidation::validate($this->contentArray());
    foreach ($this->files as $file) {
      self::validateFile($file);
    }
  }

  /**
   * Whether at least one question is set.
   *
   * @return bool
   *   TRUE when there are questions.
   */
  public function hasQuestions(): bool {
    return $this->questions !== [];
  }

  /**
   * {@inheritdoc}
   *
   * Returns the request as JSON so prompt logging and moderation see both
   * the state and the questions. Files are listed by name, MIME type and
   * size only, never their contents. fromString() reverses it, except that
   * files must be attached again.
   */
  public function toString(): string {
    $values = [
      'state' => $this->state,
      'questions' => (object) array_map(static fn (QuestionInterface $question) => $question->jsonSerialize(), $this->questions),
    ];
    if ($this->files !== []) {
      $values['files'] = array_map(static fn (FileBaseInterface $file): array => [
        'filename' => $file->getFilename(),
        'mime_type' => $file->getMimeType(),
        'bytes' => strlen($file->getBinary()),
      ], $this->files);
    }
    $encoded = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
    return $encoded === FALSE ? '' : $encoded;
  }

  /**
   * Magic string conversion.
   */
  public function __toString(): string {
    return $this->toString();
  }

  /**
   * {@inheritdoc}
   *
   * Files, when present, are listed in order under "files", each with its
   * "filename", "mime_type" and "base64" contents.
   */
  public function toArray(): array {
    $values = $this->contentArray();
    if ($this->files !== []) {
      $values['files'] = array_map(static fn (FileBaseInterface $file): array => [
        'filename' => $file->getFilename(),
        'mime_type' => $file->getMimeType(),
        'base64' => base64_encode($file->getBinary()),
      ], $this->files);
    }
    return $values;
  }

  /**
   * Gets the state and questions: the JSON content that guardrails inspect.
   *
   * @return array
   *   An array with "state" and "questions" keys.
   */
  private function contentArray(): array {
    return [
      'state' => $this->state,
      'questions' => array_map(static fn (QuestionInterface $question) => $question->toArray(), $this->questions),
    ];
  }

  /**
   * Rejects a file that cannot be sent: empty, or without a MIME type.
   *
   * @throws \InvalidArgumentException
   *   When the file is empty or has no MIME type.
   */
  private static function validateFile(FileBaseInterface $file): void {
    if ($file->getBinary() === '') {
      throw new \InvalidArgumentException(sprintf('Decision file "%s" is empty.', $file->getFilename()));
    }
    if (trim($file->getMimeType()) === '') {
      throw new \InvalidArgumentException(sprintf('Decision file "%s" has no MIME type.', $file->getFilename()));
    }
  }

  /**
   * Builds a file from a FileBaseInterface or a toArray() file entry.
   *
   * @throws \InvalidArgumentException
   *   When the entry has no valid base64 contents.
   */
  private static function fileFromValue(mixed $value): FileBaseInterface {
    if ($value instanceof FileBaseInterface) {
      return $value;
    }
    if (!is_array($value) || !isset($value['base64']) || !is_string($value['base64'])) {
      throw new \InvalidArgumentException('Each decision file must be a file object or an array with "base64" contents; attach files listed without contents with setFiles().');
    }
    $mime_type = is_string($value['mime_type'] ?? NULL) ? $value['mime_type'] : '';
    $base64 = $value['base64'];
    if (preg_match('/^data:([^;,]*);base64,/', $base64, $matches)) {
      $mime_type = $mime_type !== '' ? $mime_type : $matches[1];
      $base64 = substr($base64, strlen($matches[0]));
    }
    $binary = base64_decode($base64, TRUE);
    if ($binary === FALSE) {
      throw new \InvalidArgumentException('A decision file has invalid base64 contents.');
    }
    $filename = is_string($value['filename'] ?? NULL) ? $value['filename'] : '';
    return str_starts_with($mime_type, 'image/')
      ? new ImageFile($binary, $mime_type, $filename)
      : new GenericFile($binary, $mime_type, $filename);
  }

}
