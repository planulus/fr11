<?php

declare(strict_types=1);

namespace Drupal\webprofiler\StringTranslation;

use Drupal\locale\TranslationManager;

/**
 * Wrap the string_translation service of Locale to collect translation data.
 *
 * Locale replaces the class of the string_translation service on Drupal 11.5
 * and later, to pick plural forms from the plural formula of each language.
 */
class LocaleTranslationManagerWrapper extends TranslationManager implements TraceableTranslationInterface {

  use TraceableTranslationTrait;

}
