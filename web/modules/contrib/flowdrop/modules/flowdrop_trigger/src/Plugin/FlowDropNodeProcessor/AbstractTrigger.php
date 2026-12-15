<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TriggerNodeProcessorInterface;

/**
 * Abstract base class for Trigger nodes.
 *
 * This class provides common functionality for all trigger types
 * and defines the contract that trigger implementations must follow.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
abstract class AbstractTrigger extends AbstractFlowDropNodeProcessor implements TriggerNodeProcessorInterface {

  /**
   * {@inheritdoc}
   *
   * The event arrives on the `event` input (SCH-47), filled by the firing.
   * A trigger that did not fire never gets here: its required `event` has
   * nothing to resolve and the runtime skips it (CFG-21).
   */
  public function process(ParameterBagInterface $params): array {
    return [
      'data' => $this->eventPayload($params),
    ];
  }

  /**
   * The event payload this run was fired with.
   *
   * @param \Drupal\flowdrop\DTO\ParameterBagInterface $params
   *   The resolved parameters.
   *
   * @return array<string, mixed>
   *   The payload, or [] when the event is not an object.
   */
  protected function eventPayload(ParameterBagInterface $params): array {
    $event = $params->get(ReservedName::PORT_EVENT);
    if (!is_array($event)) {
      return [];
    }
    $payload = [];
    foreach ($event as $key => $value) {
      $payload[(string) $key] = $value;
    }
    return $payload;
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "data" => [
          "type" => "object",
          "description" => "The processed trigger data",
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        // The reserved event input (SCH-47). Its gate flags live on the node
        // type (connectable, required, when_missing: skip, not configurable);
        // this is only its shape.
        ReservedName::PORT_EVENT => [
          "type" => "object",
          "title" => "Event",
          "description" => "What happened outside the workflow. Filled only by the start of a run: the trigger firing, or a simulated firing.",
        ],
      ],
    ];
  }

}
