<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer;

use Drupal\Component\Serialization\Json;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Reads and names the JSON files that Export JSON writes.
 *
 * The file holds the format, the version, the title, the input of the run,
 * the provider settings and, when the run succeeded, the response. Every
 * explorer writes the same shape, so one reader serves them all.
 */
final class ExplorerRunExport {

  /**
   * The version this module writes, and the newest one it can read.
   */
  public const VERSION = 1;

  /**
   * The prefix of every format name.
   */
  private const PREFIX = 'ai_api_explorer_';

  /**
   * Returns the format name of an explorer.
   *
   * The plugin IDs end in _generator or _explorer, which the format leaves
   * out: decision_generator is written as ai_api_explorer_decision.
   *
   * @param string $plugin_id
   *   The explorer plugin ID.
   *
   * @return string
   *   The format name used in the file.
   */
  public static function format(string $plugin_id): string {
    foreach (['_generator', '_explorer'] as $suffix) {
      if (str_ends_with($plugin_id, $suffix)) {
        $plugin_id = substr($plugin_id, 0, -strlen($suffix));
        break;
      }
    }
    return self::PREFIX . $plugin_id;
  }

  /**
   * Reads an exported run, checking that it belongs to this explorer.
   *
   * A file without a format is taken as the input on its own, so the JSON
   * that an explorer's own input looks like can be pasted as well.
   *
   * @param string $json
   *   The JSON that was pasted or read from a file.
   * @param string $format
   *   The format name this explorer expects, from self::format().
   *
   * @return array
   *   An array with the 'input' and the 'settings' of the run.
   *
   * @throws \InvalidArgumentException
   *   When the JSON cannot be read, belongs to another explorer, was written
   *   by a newer version, or carries no input.
   */
  public static function read(string $json, string $format): array {
    $data = Json::decode($json);
    if (!is_array($data)) {
      // Text that is valid JSON but holds a number or a string parses
      // without an error, so saying it is not valid would name no reason.
      throw new \InvalidArgumentException((string) (json_last_error() === JSON_ERROR_NONE
        ? new TranslatableMarkup('The JSON is not an object. Use a file made with Export JSON.')
        : new TranslatableMarkup('The JSON is not valid: @error', ['@error' => json_last_error_msg()])));
    }
    if (isset($data['format']) && $data['format'] !== $format) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('This file is for another explorer: its format is "@format".', [
        '@format' => is_scalar($data['format']) ? (string) $data['format'] : '?',
      ]));
    }
    if (isset($data['format']) && isset($data['version']) && (!is_int($data['version']) || $data['version'] > self::VERSION)) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('This file was written by a newer AI API Explorer: it uses version @version, and this site reads version @current.', [
        '@version' => is_scalar($data['version']) ? (string) $data['version'] : '?',
        '@current' => self::VERSION,
      ]));
    }
    // Without a format the whole file is the input, so an input array on its
    // own can be pasted too.
    $input = isset($data['format']) ? ($data['input'] ?? NULL) : $data;
    if (!is_array($input) || $input === []) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The JSON has no input. Use a file made with Export JSON.'));
    }
    $settings = isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : [];
    return ['input' => $input, 'settings' => $settings];
  }

}
