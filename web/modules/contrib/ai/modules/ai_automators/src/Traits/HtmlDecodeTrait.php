<?php

namespace Drupal\ai_automators\Traits;

/**
 * Trait for decoding HTML entities in values exchanged with the AI model.
 *
 * @package Drupal\ai_automators\Traits
 */
trait HtmlDecodeTrait {

  /**
   * Decodes HTML entities in a label returned by the AI model.
   *
   * LLMs sometimes encode characters in their output (e.g. &amp; → &). Call
   * this before comparing model output to allowed-values lists so that
   * "Latin America &amp; Caribbean" still matches "Latin America & Caribbean".
   *
   * @param string $value
   *   The raw value from the AI response.
   *
   * @return string
   *   The value with all HTML entities decoded.
   */
  protected function decodeLabel(string $value): string {
    return html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
  }

  /**
   * Converts a stored HTML field value to the plain text sent to the AI model.
   *
   * Field values stored by CKEditor keep their entities, and strip_tags()
   * leaves them behind, so the prompt would receive entity soup instead of
   * the field's text.
   *
   * @param string $value
   *   The field value, possibly containing markup and entities.
   *
   * @return string
   *   The value with tags stripped and all HTML entities decoded.
   */
  protected function stripTagsAndDecode(string $value): string {
    return $this->decodeLabel(strip_tags($value));
  }

}
