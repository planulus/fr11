<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Traits;

use Behat\Mink\Element\NodeElement;
use Drupal\ai\AiProviderInterface;
use Drupal\ai_api_explorer\CodeExample\CodeExample;

/**
 * Assertions for the PHP examples explorers show.
 */
trait CodeExampleAssertionsTrait {

  /**
   * Returns the code of a code panel with its line breaks.
   *
   * @param \Behat\Mink\Element\NodeElement $element
   *   The pre element, or an element that contains it.
   *
   * @return string
   *   The code.
   */
  protected function codeFromElement(NodeElement $element): string {
    $pre = $element->getTagName() === 'pre' ? $element : $element->find('css', 'pre');
    // Without a code panel there is no code to check, which must not pass as
    // an empty example.
    $this->assertNotNull($pre, 'No code panel found.');
    return html_entity_decode(strip_tags($pre->getHtml()), ENT_QUOTES | ENT_HTML5);
  }

  /**
   * Asserts that an example is valid PHP and calls only existing methods.
   *
   * @param string $code
   *   The example, without the PHP opening tag.
   * @param array $variable_classes
   *   Classes or interfaces keyed by variable name, without the dollar sign.
   *   Every method called on one of these variables must exist on it. The
   *   $provider of an example is also an AI provider, so methods such as
   *   setConfiguration() are allowed on it too.
   */
  protected function assertValidCodeExample(string $code, array $variable_classes = []): void {
    $error = CodeExample::parseError($code);
    $this->assertNull($error, "The example is not valid PHP: $error\n$code");
    preg_match_all('/\$(\w+)->(\w+)\(/', $code, $matches, PREG_SET_ORDER);
    foreach ($matches as [, $variable, $method]) {
      if (isset($variable_classes[$variable])) {
        $classes = (array) $variable_classes[$variable];
        if ($variable === 'provider') {
          $classes[] = AiProviderInterface::class;
        }
        $exists = array_filter($classes, fn (string $class) => method_exists($class, $method));
        $this->assertNotEmpty($exists, sprintf('The example calls %s::%s(), which does not exist.', $classes[0], $method));
      }
    }
    // Every class the example instantiates is imported or fully qualified.
    preg_match_all('/new (\\\\?[A-Z]\w*)\(/', $code, $news);
    foreach ($news[1] as $class) {
      if (!str_starts_with($class, '\\')) {
        $this->assertMatchesRegularExpression('/(^|\s)use [A-Za-z0-9_\\\\]+\\\\' . preg_quote($class, '/') . ';/', $code, "The example uses $class without importing it.");
      }
    }
  }

}
