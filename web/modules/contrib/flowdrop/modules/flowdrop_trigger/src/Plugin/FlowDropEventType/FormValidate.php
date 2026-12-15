<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Plugin\FlowDropEventType;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_trigger\Attribute\FlowDropEventType;
use Drupal\flowdrop_trigger\Enum\EventCategory;
use Drupal\flowdrop_trigger\Enum\TriggerExecutionMode;
use Drupal\flowdrop_trigger\FlowDropEventTypeInterface;
use Drupal\flowdrop_trigger\Plugin\FlowDropEventTypeBase;

/**
 * Event type for form validation events.
 *
 * Triggers when a form is being validated.
 * This event fires during form validation, before submission. The run only
 * observes: nothing turns its result into a form error, so a workflow cannot
 * reject a submission.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropEventType(
  id: "form.validate",
  label: new TranslatableMarkup("Form Validate"),
  description: new TranslatableMarkup("Runs when a form is being validated. The run only observes and cannot reject the submission."),
  category: EventCategory::Form,
  defaultOrchestrator: OrchestratorHelperInterface::SYNCHRONOUS,
  defaultExecutionMode: TriggerExecutionMode::Sync,
  supportedEntityTypes: [],
  observeOnly: TRUE,
)]
class FormValidate extends FlowDropEventTypeBase implements FlowDropEventTypeInterface {

  /**
   * {@inheritdoc}
   */
  public function getCategory(): EventCategory {
    return EventCategory::Form;
  }

  /**
   * {@inheritdoc}
   */
  public function extractTriggerData(
    ?EntityInterface $entity,
    ?EntityInterface $originalEntity = NULL,
    array $context = [],
  ): array {
    return $this->formPayload("validate", $context);
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "form_ids" => [
          "type" => "array",
          "title" => "Form IDs",
          "description" => "Only trigger for these form IDs (empty = all)",
          "items" => ["type" => "string"],
          "default" => [],
        ],
      ],
    ];
  }

}
