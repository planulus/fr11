<?php

/**
 * @file
 * Bootstrap for unit tests that avoids the Mink dependency.
 *
 * The core bootstrap at web/core/tests/bootstrap.php tries to alias
 * Behat\Mink\Element\DocumentElement which fails when Mink is not
 * installed.  Unit tests do not need Mink, so this file replicates
 * the autoloader setup without the problematic class_alias call.
 */

declare(strict_types=1);

use PHPUnit\Runner\Version;

$loader = require dirname(__DIR__, 5) . '/vendor/autoload.php';

// Register Drupal core test namespaces.
$core_tests = dirname(__DIR__, 4) . '/core/tests';
$loader->add('Drupal\\Tests', $core_tests);
$loader->add('Drupal\\TestTools', $core_tests);

// PHPUnit 12 compatibility: Drupal core only ships a PhpUnit11 compatibility
// trait.  The trait is empty, so aliasing the PhpUnit11 version for PhpUnit12
// is safe and avoids "class not found" errors.
$major = (int) explode('.', Version::id())[0];
if ($major >= 12 && !class_exists('Drupal\TestTools\PhpUnitCompatibility\PhpUnit12\TestCompatibilityTrait', FALSE)) {
  class_alias(
    'Drupal\TestTools\PhpUnitCompatibility\PhpUnit11\TestCompatibilityTrait',
    'Drupal\TestTools\PhpUnitCompatibility\PhpUnit12\TestCompatibilityTrait',
  );
}

// Discover extension namespaces from core and custom modules.
$roots = [
  dirname(__DIR__, 4) . '/core/modules',
  dirname(__DIR__, 4) . '/modules',
];

foreach ($roots as $root) {
  if (!is_dir($root)) {
    continue;
  }
  $iterator = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($root, \RecursiveDirectoryIterator::FOLLOW_SYMLINKS),
  );
  foreach ($iterator as $file) {
    if (!str_contains($file->getPathname(), '.info.yml')) {
      continue;
    }
    $extension = substr($file->getFilename(), 0, -9);
    $dir = $file->getPathInfo()->getRealPath();
    if (is_dir($dir . '/src')) {
      $loader->addPsr4('Drupal\\' . $extension . '\\', [$dir . '/src']);
    }
    if (is_dir($dir . '/tests/src')) {
      $loader->addPsr4('Drupal\\Tests\\' . $extension . '\\', [$dir . '/tests/src']);
    }
  }
}

// Set sane locale and timezone.
setlocale(LC_ALL, 'C.UTF-8', 'C');
mb_internal_encoding('utf-8');
mb_language('uni');
date_default_timezone_set('Australia/Sydney');
