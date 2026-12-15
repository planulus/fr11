<?php

/**
 * @file
 * PHPStan configuration for the Drush 13 command classes.
 *
 * Drush 15 removed the Drush 13 command API, among it the DrushCommands base
 * class of the classes in the src/Drush/Commands directories. Without it those
 * classes cannot be loaded, and PHPStan reports that they extend an unknown
 * class, an error that it refuses to ignore. They are therefore excluded from
 * the analysis only when that base class does not exist. With Drush 13 they
 * are analyzed as usual.
 *
 * Without Drush 13, Drupal core's console commands in the src/Command
 * directories provide the same commands.
 */

declare(strict_types=1);

use Drush\Commands\DrushCommands;

if (class_exists(DrushCommands::class)) {
  return [];
}

return [
  'parameters' => [
    'excludePaths' => [
      // A pattern that starts with a wildcard is matched against the absolute
      // path as is, without resolving it relative to this file first.
      'analyseAndScan' => [
        '*/src/Drush/Commands/*',
      ],
    ],
  ],
];
