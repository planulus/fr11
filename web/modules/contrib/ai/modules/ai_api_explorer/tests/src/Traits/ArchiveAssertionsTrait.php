<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Traits;

use Drupal\file\Entity\File;

/**
 * Helps test Export and Import as .tar.gz.
 *
 * @see \Drupal\ai_api_explorer\ExplorerRunArchive
 */
trait ArchiveAssertionsTrait {

  /**
   * Presses Export and writes the archive that comes back to a file.
   *
   * @return string
   *   The path of the downloaded archive.
   */
  protected function exportArchive(): string {
    $this->submitForm([], 'Export');
    $headers = $this->getSession()->getResponseHeaders();
    $disposition = '';
    foreach ($headers as $name => $values) {
      if (strtolower((string) $name) === 'content-disposition') {
        $disposition = implode(' ', (array) $values);
      }
    }
    $this->assertStringContainsString('attachment;', $disposition, 'The archive is sent as a download.');
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
    file_put_contents($path, $this->getSession()->getPage()->getContent());
    return $path;
  }

  /**
   * Uploads an archive in the import dialog and imports it.
   *
   * Without JavaScript the file field has its own Upload button, so this
   * takes two submits, as any managed file does.
   *
   * @param string $path
   *   The archive to import.
   * @param string $field
   *   The name of the file field, for an explorer that names it otherwise.
   */
  protected function importArchive(string $path, string $field = 'explorer_import_archive'): void {
    $this->submitForm(['files[' . $field . ']' => $path], $field . '_upload_button');
    $this->submitForm([], 'Import');
  }

  /**
   * Returns the file the input picker shows as chosen.
   *
   * @param string $wrapper
   *   A CSS selector for the picker.
   *
   * @return \Drupal\file\Entity\File
   *   The file.
   */
  protected function chosenArchiveFile(string $wrapper): File {
    $checked = $this->getSession()->getPage()->find('css', $wrapper . ' .aie-file__choices input:checked');
    $this->assertNotNull($checked, 'The picker has a chosen file.');
    $value = (string) $checked->getValue();
    $this->assertStringStartsWith('recent:', $value, 'The chosen file came from the archive.');
    $file = File::load((int) substr($value, strlen('recent:')));
    $this->assertInstanceOf(File::class, $file);
    return $file;
  }

  /**
   * Asserts that the explorer offers Export and Import as an archive.
   *
   * @param string $path
   *   The explorer path.
   */
  protected function assertArchiveImportOffered(string $path): void {
    $this->drupalGet($path);
    $session = $this->assertSession();
    $opener = $session->elementExists('css', '[data-aie-dialog-open^="aie-import-"]');
    $this->assertSame('Import archive', trim($opener->getText()), 'The header names the import it opens.');
    $session->fieldExists('files[explorer_import_archive]');
    $session->buttonExists('Import');
  }

}
