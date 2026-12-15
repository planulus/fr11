<?php

declare(strict_types=1);

namespace Drupal\webprofiler\StringTranslation;

/**
 * Records the strings a translation manager translates, and those it does not.
 *
 * The class using it extends \Drupal\Core\StringTranslation\TranslationManager.
 */
trait TraceableTranslationTrait {

  /**
   * List of translated strings.
   *
   * @var string[]
   */
  protected array $translated = [];

  /**
   * List of untranslated strings.
   *
   * @var string[]
   */
  protected array $untranslated = [];

  /**
   * {@inheritdoc}
   *
   * @param string $string
   *   A string containing the English text to translate.
   * @param array<mixed> $options
   *   An associative array of additional options. See t() for allowed keys.
   */
  protected function doTranslate($string, array $options = []): string {
    // If a NULL langcode has been provided, unset it.
    if (!isset($options['langcode']) && \array_key_exists('langcode', $options)) {
      unset($options['langcode']);
    }

    // Merge in options defaults.
    $options = $options + [
      'langcode' => $this->defaultLangcode,
      'context' => '',
    ];
    $translation = $this->getStringTranslation($options['langcode'], $string, $options['context']);

    if ((bool) $translation) {
      $this->translated[$string] = $translation;
    }
    else {
      $this->untranslated[$string] = $string;
    }

    return $translation === FALSE ? $string : $translation;
  }

  /**
   * Return the list of translated strings.
   *
   * @return string[]
   *   The list of translated strings.
   */
  public function getTranslated(): array {
    return $this->translated;
  }

  /**
   * Return the list of untranslated strings.
   *
   * @return string[]
   *   The list of untranslated strings.
   */
  public function getUntranslated(): array {
    return $this->untranslated;
  }

}
