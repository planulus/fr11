<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\CodeExample;

/**
 * Builds the PHP that reproduces an explorer run.
 *
 * Lines are templates where @0, @1 and so on are replaced by the exported
 * arguments, so values from the user never end up in the code unescaped:
 *
 * @code
 * $code = (new CodeExample())
 *   ->use(TranslateTextInput::class)
 *   ->provider('google_translate')
 *   ->line('$input = new TranslateTextInput(@0, @1, @2);', $text, NULL, 'de')
 *   ->line('$output = $provider->translateText($input, @0, @1);', 'nmt', ['my_module']);
 * print $code->render();
 * @endcode
 */
final class CodeExample {

  /**
   * Classes to import, keyed by name.
   *
   * @var string[]
   */
  private array $uses = [];

  /**
   * The lines of code.
   *
   * @var string[]
   */
  private array $lines = [];

  /**
   * Imports a class.
   *
   * @param string ...$classes
   *   Fully qualified class names.
   *
   * @return $this
   */
  public function use(string ...$classes): self {
    foreach ($classes as $class) {
      $this->uses[ltrim($class, '\\')] = ltrim($class, '\\');
    }
    return $this;
  }

  /**
   * Adds a line of code.
   *
   * @param string $template
   *   The line, with @0, @1 and so on where the arguments go.
   * @param mixed ...$arguments
   *   Values to export into the line.
   *
   * @return $this
   */
  public function line(string $template, mixed ...$arguments): self {
    $indent = strlen($template) - strlen(ltrim($template, ' '));
    $line = preg_replace_callback('/@(\d+)/', function (array $match) use ($arguments, $indent, $template): string {
      $index = (int) $match[1][0];
      if (!array_key_exists($index, $arguments)) {
        throw new \InvalidArgumentException(sprintf('No argument for @%d.', $index));
      }
      $export = PhpExporter::export($arguments[$index], intdiv($indent, 2));
      // After a minus, a negative number would make "--", the decrement
      // operator: "1-@0" with -1 has to read "1-(-1)".
      $offset = $match[0][1];
      if (str_starts_with($export, '-') && $offset > 0 && $template[$offset - 1] === '-') {
        $export = '(' . $export . ')';
      }
      return $export;
    }, $template, flags: PREG_OFFSET_CAPTURE);
    $this->lines[] = $line;
    return $this;
  }

  /**
   * Adds a comment line.
   *
   * Line breaks become spaces, and a closing PHP tag is broken up, so text
   * from a run cannot end the comment and turn the rest of the code into
   * HTML.
   *
   * @param string $text
   *   The comment, without the slashes.
   *
   * @return $this
   */
  public function comment(string $text): self {
    $this->lines[] = '// ' . str_replace(["\r\n", "\r", "\n", '?>'], [' ', ' ', ' ', '? >'], $text);
    return $this;
  }

  /**
   * Adds an empty line.
   *
   * @return $this
   */
  public function blank(): self {
    $this->lines[] = '';
    return $this;
  }

  /**
   * Adds the lines that load a provider and set its configuration.
   *
   * @param string $provider_id
   *   The provider plugin ID.
   * @param array $configuration
   *   The provider configuration, such as the temperature.
   * @param string $variable
   *   The variable name, without the dollar sign.
   *
   * @return $this
   */
  public function provider(string $provider_id, array $configuration = [], string $variable = 'provider'): self {
    $this->line('$' . $variable . " = \\Drupal::service('ai.provider')->createInstance(@0);", $provider_id);
    if ($configuration) {
      $this->line('$' . $variable . '->setConfiguration(@0);', $configuration);
    }
    return $this;
  }

  /**
   * Adds the lines that read a file into a file object for the input.
   *
   * @param string $class
   *   The file class, ImageFile or AudioFile.
   * @param string $filename
   *   The file name, used as a placeholder path.
   * @param string $mime_type
   *   The MIME type of the file.
   * @param string $variable
   *   The variable name, without the dollar sign.
   *
   * @return $this
   */
  public function file(string $class, string $filename, string $mime_type, string $variable = 'file'): self {
    $this->use($class);
    $short = substr(strrchr('\\' . ltrim($class, '\\'), '\\'), 1);
    $this->comment('Point this at your own file.');
    $this->line('$' . $variable . ' = new ' . $short . '(file_get_contents(@0), @1, @2);', 'path/to/' . $filename, $mime_type, $filename);
    return $this;
  }

  /**
   * Renders the code.
   *
   * @return string
   *   The use statements, an empty line and the lines of code.
   */
  public function render(): string {
    $uses = $this->uses;
    sort($uses);
    $head = $uses ? implode("\n", array_map(fn (string $class) => 'use ' . $class . ';', $uses)) . "\n\n" : '';
    return $head . implode("\n", $this->lines) . "\n";
  }

  /**
   * Checks that code is valid PHP.
   *
   * @param string $code
   *   Code as render() returns it, without the opening tag.
   *
   * @return string|null
   *   NULL when it parses, or the parse error.
   */
  public static function parseError(string $code): ?string {
    try {
      token_get_all('<?php ' . $code, TOKEN_PARSE);
      return NULL;
    }
    catch (\ParseError $error) {
      return $error->getMessage() . ' on line ' . $error->getLine();
    }
  }

}
