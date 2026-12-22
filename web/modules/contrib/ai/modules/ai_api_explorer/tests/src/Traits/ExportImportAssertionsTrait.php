<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Traits;

use Drupal\Component\Serialization\Json;

/**
 * Helps test Export JSON and Import JSON.
 *
 * @see \Drupal\ai_api_explorer\ExplorerRunExport
 */
trait ExportImportAssertionsTrait {

  /**
   * Returns the export of a run card that is on the page.
   *
   * @param string|null $selector
   *   A CSS selector for the card, or NULL for the first export on the page.
   *
   * @return array
   *   The export, decoded.
   */
  protected function exportedRun(?string $selector = NULL): array {
    $css = $selector === NULL ? '[data-aie-export]' : $selector . ' [data-aie-export]';
    $button = $this->assertSession()->elementExists('css', $css);
    $export = Json::decode((string) $button->getAttribute('data-aie-export'));
    $this->assertIsArray($export, 'The export is JSON.');
    $this->assertStringEndsWith('.json', (string) $button->getAttribute('data-aie-export-name'));
    return $export;
  }

  /**
   * Submits the import dialog of the explorer form that is open.
   *
   * @param array|string $json
   *   The file contents, as an array to encode or as text.
   * @param bool $settings
   *   Whether to take the provider from the file.
   */
  protected function importExport(array|string $json, bool $settings = TRUE): void {
    $this->submitForm([
      'explorer_import' => is_string($json) ? $json : Json::encode($json),
      'explorer_import_settings' => $settings,
    ], 'Import');
  }

  /**
   * Asserts that the explorer offers Export JSON and Import JSON.
   *
   * @param string $path
   *   The explorer path.
   */
  protected function assertImportOffered(string $path): void {
    $this->drupalGet($path);
    $session = $this->assertSession();
    $session->elementExists('css', '[data-aie-dialog-open^="aie-import-"]');
    $session->elementExists('css', 'dialog[id^="aie-import-"] [data-aie-import-file]');
    $session->fieldExists('explorer_import');
    $session->buttonExists('Import');
  }

  /**
   * Asserts the files every explorer must refuse, with the reason.
   *
   * @param string $path
   *   The explorer path.
   * @param string $format
   *   The format name of this explorer.
   */
  protected function assertBadImportsRejected(string $path, string $format): void {
    $session = $this->assertSession();
    // A file made for another explorer.
    $other_explorer = Json::encode(['format' => 'ai_api_explorer_chat', 'version' => 1, 'input' => ['messages' => []]]);
    // A file from a version this site does not know.
    $newer_version = Json::encode(['format' => $format, 'version' => 99, 'input' => ['text' => 'x']]);
    // The right explorer, but nothing in it.
    $no_input = Json::encode(['format' => $format, 'version' => 1, 'input' => []]);
    $cases = [
      $other_explorer => 'This file is for another explorer: its format is "ai_api_explorer_chat".',
      $newer_version => 'This file was written by a newer AI API Explorer: it uses version 99, and this site reads version 1.',
      // Not JSON at all.
      '{"input": ' => 'The JSON is not valid: Syntax error',
      $no_input => 'The JSON has no input. Use a file made with Export JSON.',
    ];
    foreach ($cases as $json => $error) {
      $this->drupalGet($path);
      $this->importExport($json);
      $session->pageTextContains($error);
    }
  }

}
