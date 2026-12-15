<?php

declare(strict_types=1);

namespace Drupal\webprofiler\StringTranslation;

/**
 * A translation manager that records the strings it translates.
 */
interface TraceableTranslationInterface {

  /**
   * Return the list of translated strings.
   *
   * @return string[]
   *   The list of translated strings.
   */
  public function getTranslated(): array;

  /**
   * Return the list of untranslated strings.
   *
   * @return string[]
   *   The list of untranslated strings.
   */
  public function getUntranslated(): array;

}
