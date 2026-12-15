<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use League\CommonMark\CommonMarkConverter;
use Drupal\Component\Utility\UrlHelper;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Converts a markdown string to safe HTML.
 *
 * Uses league/commonmark when available (install via `composer require
 * league/commonmark`). Falls back to a regex-based converter that handles
 * the standard markdown patterns produced by LLMs.
 *
 * Output is XSS-safe in both paths:
 * - CommonMark: escapes raw HTML in input by default.
 * - Regex fallback: the whole input is htmlspecialchars-encoded before any
 *   pattern runs, so every text node it emits is encoded; link and image
 *   URLs are additionally sanitized via
 *   UrlHelper::stripDangerousProtocols().
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "markdown_to_html",
  label: new TranslatableMarkup("Markdown to HTML"),
  description: "Convert markdown text to safe HTML, preserving headings, links, and basic formatting",
  version: "1.0.0"
)]
class MarkdownToHtml extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $text = $params->getString('text');
    $strip_h1 = $params->getBool('strip_h1', FALSE);

    if ($strip_h1) {
      $text = preg_replace('/^#\s+.+\r?\n?/m', '', $text, 1) ?? $text;
    }

    $html = $this->convert($text);

    return [
      'html' => $html,
      'raw' => $params->getString('text'),
    ];
  }

  /**
   * Converts markdown to HTML using CommonMark if available, regex otherwise.
   *
   * @param string $markdown
   *   Markdown text.
   *
   * @return string
   *   Safe HTML string.
   */
  private function convert(string $markdown): string {
    if (class_exists('League\CommonMark\CommonMarkConverter')) {
      $converter = new CommonMarkConverter([
        'html_input' => 'escape',
        'allow_unsafe_links' => FALSE,
      ]);
      // league/commonmark is only suggested, not required, so under
      // standalone analysis convert() has no known return type. Its
      // RenderedContentInterface is Stringable; narrow on that rather than
      // on the class, which may not be resolvable.
      $rendered = $converter->convert($markdown);
      if (!$rendered instanceof \Stringable) {
        throw new \RuntimeException('Unexpected result from the CommonMark converter.');
      }
      return (string) $rendered;
    }

    return $this->regexConvert($markdown);
  }

  /**
   * Regex-based markdown-to-HTML for standard LLM output patterns.
   *
   * Covers: fenced code blocks, headings (H1–H6), bold, italic, inline code,
   * unordered lists, ordered lists, blockquotes, links, images, horizontal
   * rules, and paragraphs.
   *
   * Text content is HTML-escaped to prevent XSS. Link URLs are sanitized.
   *
   * The escaping happens **once, up front**, before any pattern runs, rather
   * than at each point that emits text. That ordering is what makes the rest
   * of the method safe to reason about: from the escape onwards, every "<"
   * in the buffer is one this method itself emitted, so no later pass has to
   * tell author markup apart from converter output — in particular the
   * paragraph arm, which leaves a block alone when it already starts with a
   * tag, can no longer be walked past by a block the author opened with a
   * tag. It also means no arm may call htmlspecialchars() a second time, or
   * the entities would be encoded twice ("&amp;lt;").
   *
   * ENT_NOQUOTES is deliberate: quotes are harmless in a text node and
   * CommonMark leaves them there too. The three places that put a value into
   * a double-quoted attribute (link href, image src, image alt) escape the
   * quote characters themselves via escapeAttributeValue().
   *
   * @param string $text
   *   Markdown text.
   *
   * @return string
   *   HTML string.
   */
  private function regexConvert(string $text): string {
    // Normalize line endings.
    $text = str_replace("\r\n", "\n", $text);

    // Escape everything before any pattern runs. See the docblock: this is
    // the single point where author text becomes safe, and every arm below
    // therefore works on already-escaped text.
    $text = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

    // Fenced code blocks (process before others to protect content).
    $code_blocks = [];
    $text = preg_replace_callback(
      '/^```(\w*)\n(.*?)^```/ms',
      function (array $m) use (&$code_blocks): string {
        $placeholder = "\x02CODE" . count($code_blocks) . "\x03";
        // The language is matched as \w* — no quote can reach the attribute.
        $attr = $m[1] !== '' ? " class=\"language-{$m[1]}\"" : '';
        $code_blocks[$placeholder] = "<pre><code{$attr}>{$m[2]}</code></pre>";
        return $placeholder;
      },
      $text
    ) ?? $text;

    // --- Headings ---
    $text = preg_replace_callback(
      '/^(#{1,6})\s+(.+)$/m',
      function (array $m): string {
        $level = strlen($m[1]);
        $content = trim($m[2]);
        return "<h{$level}>{$content}</h{$level}>";
      },
      $text
    ) ?? $text;

    // --- Blockquotes ---
    // The quote marker is matched as "&gt;" because the up-front escape has
    // already run. That is exact rather than approximate: an author who
    // typed the entity "&gt;" literally now carries "&amp;gt;" here, so only
    // a real ">" marker matches.
    $text = preg_replace_callback(
      '/^((?:&gt;\s?.+\n?)+)/m',
      function (array $m): string {
        $inner = preg_replace('/^&gt;\s?/m', '', $m[1]) ?? $m[1];
        return '<blockquote>' . trim($inner) . '</blockquote>';
      },
      $text
    ) ?? $text;

    // --- Unordered lists ---
    $text = preg_replace_callback(
      '/^((?:[*\-+]\s.+\n?)+)/m',
      function (array $m): string {
        $items = preg_replace('/^[*\-+]\s(.+)/m', '<li>$1</li>', trim($m[1])) ?? $m[1];
        return "<ul>\n{$items}\n</ul>";
      },
      $text
    ) ?? $text;

    // --- Ordered lists ---
    $text = preg_replace_callback(
      '/^((?:\d+\.\s.+\n?)+)/m',
      function (array $m): string {
        $items = preg_replace('/^\d+\.\s(.+)/m', '<li>$1</li>', trim($m[1])) ?? $m[1];
        return "<ol>\n{$items}\n</ol>";
      },
      $text
    ) ?? $text;

    // --- Horizontal rules ---
    $text = preg_replace('/^[-*_]{3,}\s*$/m', '<hr>', $text) ?? $text;

    // --- Inline: images (before links) ---
    $text = preg_replace_callback(
      '/!\[([^\]]*)\]\(([^)]+)\)/',
      function (array $m): string {
        $alt = $this->escapeAttributeValue($m[1]);
        $src = $this->escapeAttributeValue(UrlHelper::stripDangerousProtocols($m[2]));
        return "<img src=\"{$src}\" alt=\"{$alt}\">";
      },
      $text
    ) ?? $text;

    // --- Inline: links ---
    $text = preg_replace_callback(
      '/\[([^\]]+)\]\(([^)]+)\)/',
      function (array $m): string {
        $href = $this->escapeAttributeValue(UrlHelper::stripDangerousProtocols(trim($m[2])));
        return "<a href=\"{$href}\">{$m[1]}</a>";
      },
      $text
    ) ?? $text;

    // --- Inline: bold + italic (***text***) ---
    $text = preg_replace('/\*{3}(.+?)\*{3}/', '<strong><em>$1</em></strong>', $text) ?? $text;
    // --- Inline: bold (**text** or __text__) ---
    $text = preg_replace('/(\*{2}|_{2})(.+?)\1/', '<strong>$2</strong>', $text) ?? $text;
    // --- Inline: italic (*text* or _text_) ---
    $text = preg_replace('/(\*|_)(.+?)\1/', '<em>$2</em>', $text) ?? $text;
    // --- Inline: code (`code`) ---
    $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text) ?? $text;

    // Paragraphs: blank-line-separated blocks not already wrapped in tags.
    $blocks = preg_split('/\n{2,}/', $text) ?: [];
    $text = implode("\n\n", array_map(function (string $block): string {
      $block = trim($block);
      if ($block === '') {
        return '';
      }
      // Skip blocks that are already HTML tags or placeholders.
      if (preg_match('/^<[a-zA-Z\/\x02]/', $block)) {
        return $block;
      }
      return '<p>' . $block . '</p>';
    }, $blocks));

    // --- Restore fenced code blocks ---
    foreach ($code_blocks as $placeholder => $html) {
      $text = str_replace($placeholder, $html, $text);
    }

    return $text;
  }

  /**
   * Escapes a value that is about to be put in a double-quoted attribute.
   *
   * Callers hand this values taken out of the buffer regexConvert() has
   * already escaped with ENT_NOQUOTES, so "&", "<" and ">" are encoded and a
   * second htmlspecialchars() call would encode them twice. Only the quote
   * characters are still literal at this point, and only those are handled
   * here — which is exactly what stops a value ending its own attribute and
   * opening an event handler.
   *
   * @param string $value
   *   An already-escaped value, minus its quotes.
   *
   * @return string
   *   The value, safe to interpolate between double quotes.
   */
  private function escapeAttributeValue(string $value): string {
    return str_replace(['"', "'"], ['&quot;', '&#039;'], $value);
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Markdown Text',
          'description' => 'The markdown text to convert to HTML',
          'default' => '',
        ],
        'strip_h1' => [
          'type' => 'boolean',
          'title' => 'Strip H1',
          'description' => 'Remove the first H1 heading — useful when the title is stored separately',
          'default' => FALSE,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'html' => [
          'type' => 'string',
          'description' => 'Safe HTML output',
        ],
        'raw' => [
          'type' => 'string',
          'description' => 'Original markdown input unchanged',
        ],
      ],
    ];
  }

}
