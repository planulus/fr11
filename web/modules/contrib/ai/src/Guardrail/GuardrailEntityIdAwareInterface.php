<?php

declare(strict_types=1);

namespace Drupal\ai\Guardrail;

/**
 * Interface for guardrails that need the ID of their config entity.
 *
 * A guardrail plugin only receives its settings. Several guardrail entities can
 * use the same plugin, so a plugin that reports which guardrail acted, for
 * example in a log message, needs the entity ID.
 */
interface GuardrailEntityIdAwareInterface {

  /**
   * Sets the ID of the guardrail entity this plugin belongs to.
   *
   * @param string|null $guardrail_entity_id
   *   The guardrail entity ID, or NULL if the entity has no ID yet.
   */
  public function setGuardrailEntityId(?string $guardrail_entity_id): void;

}
