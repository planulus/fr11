<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Traits;

/**
 * Finds the name the site stored for an uploaded file.
 *
 * On Drupal 12, quotes, angle brackets and parentheses in the name of an
 * uploaded file reach the site as underscores. Tests that upload such a file
 * compare the page with the stored name rather than with the name they sent.
 */
trait StoredFileNameTrait {

  /**
   * Returns the stored name of the newest file uploaded as the given name.
   *
   * @param string $sent
   *   The name the test uploaded the file as.
   *
   * @return string
   *   The name of the file entity: the sent name, or the sent name with some
   *   characters replaced by underscores.
   */
  protected function storedFileName(string $sent): string {
    $pattern = '';
    foreach (mb_str_split($sent) as $char) {
      $quoted = preg_quote($char, '/');
      $pattern .= preg_match('/[\p{L}\p{N} .-]/u', $char) ? $quoted : "(?:$quoted|_)";
    }
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $storage->resetCache();
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('fid', 'DESC')->execute();
    foreach ($storage->loadMultiple($ids) as $file) {
      if (preg_match('/^' . $pattern . '$/u', $file->getFilename())) {
        return $file->getFilename();
      }
    }
    $this->fail(sprintf('No file was stored for "%s".', $sent));
  }

}
