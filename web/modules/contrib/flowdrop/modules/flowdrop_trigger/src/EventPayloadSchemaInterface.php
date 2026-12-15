<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger;

/**
 * An event type that declares the shape of the payload it delivers.
 *
 * The event type plugin is the boundary between a live Drupal event and a
 * run: what extractTriggerData() returns is the payload a firing delivers on
 * the trigger node's `event` input, and it is stored with the run. It must
 * be plain data (scalars and arrays of them, nothing that changes when
 * encoded as JSON and decoded again), and this schema says what it holds.
 *
 * A separate interface, not a method on FlowDropEventTypeInterface, so an
 * event type that implements that interface directly keeps working; the
 * runtime treats an event type without a schema as delivering an object.
 *
 * @api
 */
interface EventPayloadSchemaInterface {

  /**
   * The JSON Schema of the payload this event type delivers.
   *
   * @return array<string, mixed>
   *   An object schema; `additionalProperties` is allowed.
   */
  public function getPayloadSchema(): array;

}
