<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Run;

/**
 * Cuts a decoded value down to a size a payload or a prompt can carry.
 *
 * Run data (a run's inputs, a node's input and output) is user and model
 * content of any size. Everything that publishes it, over HTTP or to the
 * Assistant, passes it through here first, so the bound lives in one place
 * and a cut always says so: a long string ends in a note naming how much was
 * dropped, a long list or map ends in an entry naming how many were dropped,
 * and a value still too large afterwards becomes a description of its keys.
 *
 * @internal
 */
final class BoundedValue {

  /**
   * Shrinks a value and fits it in a byte budget.
   *
   * @param mixed $value
   *   The decoded value.
   * @param int $maxBytes
   *   The most the JSON encoding of the result may take.
   * @param int $maxString
   *   The longest string kept whole, in characters.
   * @param int $maxItems
   *   The most entries of a list or map kept.
   * @param int $maxDepth
   *   The deepest nesting kept; deeper values are replaced by a note.
   * @param bool $truncated
   *   Set to TRUE when anything was cut; never reset to FALSE here.
   *
   * @return mixed
   *   The bounded value.
   */
  public static function fit(mixed $value, int $maxBytes, int $maxString, int $maxItems, int $maxDepth, bool &$truncated): mixed {
    $shrunk = self::shrink($value, $maxString, $maxItems, $maxDepth, $truncated);
    $encoded = json_encode($shrunk, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $size = $encoded === FALSE ? PHP_INT_MAX : strlen($encoded);
    if ($size <= $maxBytes) {
      return $shrunk;
    }
    $truncated = TRUE;
    $note = sprintf('[value too large to show: %s bytes, cap %d]', $encoded === FALSE ? 'unknown' : (string) $size, $maxBytes);
    if (is_array($shrunk) && !array_is_list($shrunk)) {
      return ['_truncated' => $note, 'keys' => array_slice(array_map('strval', array_keys($shrunk)), 0, $maxItems)];
    }
    return $note;
  }

  /**
   * Cuts strings, lists, maps and depth; a cut is always marked.
   *
   * @param mixed $value
   *   The value.
   * @param int $maxString
   *   The longest string kept whole, in characters.
   * @param int $maxItems
   *   The most entries of a list or map kept.
   * @param int $maxDepth
   *   The deepest nesting kept.
   * @param bool $truncated
   *   Set to TRUE when anything was cut.
   *
   * @return mixed
   *   The shrunk value.
   */
  public static function shrink(mixed $value, int $maxString, int $maxItems, int $maxDepth, bool &$truncated): mixed {
    if (is_string($value)) {
      return self::text($value, $maxString, $truncated);
    }
    if (is_object($value)) {
      $value = get_object_vars($value);
    }
    if (!is_array($value)) {
      return is_scalar($value) || $value === NULL ? $value : '[unprintable value]';
    }
    if ($maxDepth <= 0) {
      $truncated = TRUE;
      return '[nested data omitted]';
    }
    $isList = array_is_list($value);
    $out = [];
    $kept = 0;
    foreach ($value as $key => $item) {
      if ($kept >= $maxItems) {
        $truncated = TRUE;
        $dropped = count($value) - $kept;
        if ($isList) {
          $out[] = sprintf('[%d more items omitted]', $dropped);
        }
        else {
          $out['_omitted'] = sprintf('%d more keys omitted', $dropped);
        }
        break;
      }
      $shrunk = self::shrink($item, $maxString, $maxItems, $maxDepth - 1, $truncated);
      if ($isList) {
        $out[] = $shrunk;
      }
      else {
        $out[(string) $key] = $shrunk;
      }
      $kept++;
    }
    return $out;
  }

  /**
   * Cuts a string to a length in characters, marking the cut.
   *
   * @param string $text
   *   The text.
   * @param int $max
   *   The most characters kept.
   * @param bool $truncated
   *   Set to TRUE when the text was cut.
   *
   * @return string
   *   The text, or its head plus a note naming the characters dropped.
   */
  public static function text(string $text, int $max, bool &$truncated): string {
    $length = mb_strlen($text);
    if ($length <= $max) {
      return $text;
    }
    $truncated = TRUE;
    return mb_substr($text, 0, $max) . sprintf(' … [%d more characters]', $length - $max);
  }

}
