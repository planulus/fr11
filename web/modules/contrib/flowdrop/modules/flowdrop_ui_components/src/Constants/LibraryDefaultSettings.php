<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ui_components\Constants;

/**
 * DEFAULT_SETTINGS of the bundled FlowDrop library, read from the build.
 *
 * `npm run build` in `lib/flowdrop` writes `build/library-defaults.json` from
 * the library's exported `DEFAULT_SETTINGS`, so there is no hand-kept copy to
 * re-sync after a library bump. Used by the UI Settings form's "Load library
 * defaults" helper button so site builders can see the full settings shape
 * without leaving the admin UI.
 *
 * The file is read server-side only and is not part of any Drupal asset
 * library.
 *
 * @internal Not part of the public API.
 */
final class LibraryDefaultSettings {

  /**
   * Path of the generated defaults, relative to the module directory.
   */
  public const BUILD_FILE = 'lib/flowdrop/build/library-defaults.json';

  /**
   * Return the full default-settings document.
   *
   * @param string|null $path
   *   Override of the file to read; NULL reads the bundled build output.
   *
   * @return array<string, array<string, mixed>>
   *   The settings, keyed by setting group.
   *
   * @throws \RuntimeException
   *   When the file is missing or is not a JSON object. A missing file means
   *   the library build was not run; failing loudly beats offering an empty
   *   document that the site builder would save as "defaults".
   */
  public static function all(?string $path = NULL): array {
    $path ??= dirname(__DIR__, 2) . '/' . self::BUILD_FILE;
    $json = is_readable($path) ? file_get_contents($path) : FALSE;
    if ($json === FALSE) {
      throw new \RuntimeException(sprintf('The library defaults file "%s" is missing; run "npm run build" in lib/flowdrop.', $path));
    }
    $data = json_decode($json, TRUE);
    if (!is_array($data) || $data === []) {
      throw new \RuntimeException(sprintf('The library defaults file "%s" is not a JSON object.', $path));
    }
    /** @var array<string, array<string, mixed>> $data */
    return $data;
  }

}
