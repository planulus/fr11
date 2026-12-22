<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Traits;

/**
 * Feeds markup that runs script to explorers, and checks it shows as text.
 *
 * Model output, provider responses, user input, imported JSON and tool
 * output are all untrusted, so every explorer has to print them as text.
 */
trait XssAssertionsTrait {

  /**
   * Markup that runs script when a page prints it unescaped.
   *
   * @return string[]
   *   The payloads.
   */
  protected static function xssPayloads(): array {
    return [
      '<script>alert(1)</script>',
      '<img src=x onerror=alert(1)>',
      '"><svg onload=alert(1)>',
    ];
  }

  /**
   * A URL that runs script where it becomes a link or a source.
   */
  protected static function xssUrl(): string {
    return 'javascript:alert(1)';
  }

  /**
   * Returns one line with every payload and the URL.
   *
   * @param string $prefix
   *   Text before the payloads, so tests can tell runs apart.
   *
   * @return string
   *   The text.
   */
  protected static function xssText(string $prefix = 'XSS'): string {
    return $prefix . ' ' . implode(' ', static::xssPayloads()) . ' ' . static::xssUrl();
  }

  /**
   * Asserts that no payload made it into the page as markup.
   *
   * The raw HTML must not hold a payload unescaped, and the DOM must not
   * have script with the payload, event handler attributes or javascript:
   * URLs.
   */
  protected function assertNoXss(): void {
    $html = $this->getSession()->getPage()->getContent();
    foreach (static::xssPayloads() as $payload) {
      $this->assertStringNotContainsString($payload, $html, sprintf('The page prints "%s" unescaped.', $payload));
    }
    $session = $this->assertSession();
    $session->elementNotExists('xpath', '//script[contains(., "alert(1)")]');
    $session->elementNotExists('xpath', '//*[@onerror or @onload]');
    $lower = 'translate(normalize-space(.), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")';
    foreach (['href', 'src', 'action', 'formaction', 'data', 'poster'] as $attribute) {
      $session->elementNotExists('xpath', sprintf('//*[@%s[starts-with(%s, "javascript:")]]', $attribute, $lower));
    }
  }

  /**
   * Asserts that an element shows every payload as text.
   *
   * @param string $css
   *   The CSS selector of the element.
   * @param string[]|null $payloads
   *   The texts to find, every payload and the URL by default.
   */
  protected function assertXssShownAsText(string $css, ?array $payloads = NULL): void {
    $text = $this->assertSession()->elementExists('css', $css)->getText();
    foreach ($payloads ?? [...static::xssPayloads(), static::xssUrl()] as $payload) {
      $this->assertStringContainsString($payload, $text, sprintf('"%s" does not show "%s" as text.', $css, $payload));
    }
  }

}
