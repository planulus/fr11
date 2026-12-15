<?php

declare(strict_types=1);

namespace Drupal\webprofiler\StringTranslation;

use Drupal\Core\StringTranslation\TranslationManager;

/**
 * Wrap the string_translation service to collect translation data.
 */
class TranslationManagerWrapper extends TranslationManager implements TraceableTranslationInterface {

  use TraceableTranslationTrait;

}
