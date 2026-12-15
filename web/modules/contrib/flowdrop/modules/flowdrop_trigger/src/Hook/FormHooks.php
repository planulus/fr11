<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Hook;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\flowdrop_trigger\Service\EventFilterService;
use Drupal\flowdrop_trigger\Service\TriggerManagerInterface;

/**
 * Implements form hooks for FlowDrop ecosystem.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class FormHooks {

  /**
   * Constructs a new FormHooks object.
   */
  public function __construct(
    readonly protected TriggerManagerInterface $triggerManager,
    readonly protected AccountProxyInterface $currentUser,
    readonly protected EventFilterService $eventFilter,
  ) {}

  /**
   * Implements hook_form_alter().
   *
   * Adds the form submit and validate handlers, each only when its event is
   * enabled in the form settings and the form ID passes the allow and exclude
   * lists. That is a config read, so a site with form events off (the
   * default) pays nothing per form. The settings' cache tag goes on the form,
   * so changing them rebuilds a cached form. TriggerManager keeps its own
   * check at run time.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  #[Hook("form_alter")]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    $handlers = [
      "form.submit" => ["#submit", "handleFormSubmit"],
      "form.validate" => ["#validate", "handleFormValidate"],
    ];
    $tags = [];
    foreach ($handlers as $eventType => [$key, $method]) {
      $tags = Cache::mergeTags($tags, $this->eventFilter->getFormEventCacheTags($eventType));
      if (!$this->eventFilter->isFormEventAllowed($eventType, $form_id)) {
        continue;
      }
      // Appended last, so it runs after the form's own handlers. A string in
      // service:method notation, not [$this, $method]: an AJAX form goes into
      // the form cache with its handlers, and this object's dependencies do
      // not serialize. self::class is the hook service's id.
      $existing = $form[$key] ?? [];
      $existing = is_array($existing) ? $existing : [];
      $existing[] = self::class . ":" . $method;
      $form[$key] = $existing;
    }

    $cache = $form["#cache"] ?? [];
    $cache = is_array($cache) ? $cache : [];
    $existingTags = $cache["tags"] ?? [];
    $cache["tags"] = Cache::mergeTags(
      is_array($existingTags) ? array_values(array_filter($existingTags, "is_string")) : [],
      $tags,
    );
    $form["#cache"] = $cache;
  }

  /**
   * Form submit handler that triggers workflows.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function handleFormSubmit(array &$form, FormStateInterface $form_state): void {
    $formId = $form_state->getFormObject()->getFormId();

    // Build context for form event.
    $context = $this->buildFormContext($form, $form_state, $formId);

    // Trigger form.submit event.
    $this->triggerManager->processFormEvent("form.submit", $formId, $context);
  }

  /**
   * Form validate handler that triggers workflows.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function handleFormValidate(array &$form, FormStateInterface $form_state): void {
    // A partial pass (an AJAX change on a select, "Add another item",
    // Cancel) is not a submission. Core decides that before it runs the
    // form-level handlers and stores the outcome on the form state: NULL
    // means full validation. The triggering element alone does not tell,
    // since core also limits a non-button AJAX pass that sets no
    // #limit_validation_errors, and ignores the limit on a button that
    // submits without #submit handlers of its own.
    if ($form_state->getLimitValidationErrors() !== NULL) {
      return;
    }

    $formId = $form_state->getFormObject()->getFormId();

    // Build context for form event.
    $context = $this->buildFormContext($form, $form_state, $formId);

    // Trigger form.validate event.
    $this->triggerManager->processFormEvent("form.validate", $formId, $context);
  }

  /**
   * Builds the context of a form event.
   *
   * Only what the form decided and who acted: the processed values, the name
   * of the element that submitted it, the acting user's id, and on an entity
   * form the entity (for its reference and conditions). The event type
   * plugin turns this into the payload a run stores.
   *
   * @param array<string, mixed> $form
   *   The form (unused).
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $formId
   *   The form ID.
   *
   * @return array<string, mixed>
   *   The context.
   */
  protected function buildFormContext(array $form, FormStateInterface $form_state, string $formId): array {
    $element = $form_state->getTriggeringElement();
    $elementName = is_array($element) ? ($element["#name"] ?? NULL) : NULL;
    $context = [
      "form_id" => $formId,
      "form_values" => $form_state->getValues(),
      "triggering_element" => is_string($elementName) ? $elementName : NULL,
      "actor_uid" => (int) $this->currentUser->id(),
    ];

    // Extract the entity when the form is an entity form.
    $formObject = $form_state->getFormObject();
    if ($formObject instanceof EntityFormInterface) {
      $entity = $formObject->getEntity();
      $context["entity"] = $entity;
      $context["entity_type"] = $entity->getEntityTypeId();
      $context["entity_id"] = $entity->id();
      $context["bundle"] = $entity->bundle();
    }

    return $context;
  }

}
