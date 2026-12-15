<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Unit\Constants;

use Drupal\flowdrop_ui_components\Constants\LibraryDefaultSettings;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * LibraryDefaultSettings reads the defaults the library build wrote.
 *
 * @group flowdrop_ui_components
 */
#[Group('flowdrop_ui_components')]
#[CoversClass(LibraryDefaultSettings::class)]
class LibraryDefaultSettingsTest extends UnitTestCase {

  /**
   * The bundled build file has every settings group and the known defaults.
   */
  public function testReadsTheBundledDefaults(): void {
    $settings = LibraryDefaultSettings::all();

    $this->assertSame(['theme', 'editor', 'ui', 'behavior', 'api'], array_keys($settings));
    $this->assertSame('light', $settings['theme']['preference']);
    $this->assertSame('graphite', $settings['ui']['theme']);
    $this->assertIsArray($settings['editor']['zoomTiers']);
  }

  /**
   * A missing file is a loud failure, not an empty document.
   */
  public function testMissingFileThrows(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('npm run build');
    LibraryDefaultSettings::all('/nonexistent/library-defaults.json');
  }

  /**
   * A file that is not a JSON object is rejected.
   */
  public function testInvalidFileThrows(): void {
    $file = tempnam(sys_get_temp_dir(), 'fd-defaults');
    $this->assertIsString($file);
    file_put_contents($file, 'not json');
    try {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('not a JSON object');
      LibraryDefaultSettings::all($file);
    }
    finally {
      unlink($file);
    }
  }

}
