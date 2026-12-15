<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormValidatorInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\Hook\FormHooks;
use Drupal\flowdrop_trigger\Service\TriggerManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests when FormHooks attaches its handlers and when a validate pass fires.
 *
 * Form events are off by default, so a form must not carry the handlers (and
 * pay for building a form context) unless the settings can let them fire. A
 * partial validation pass (AJAX, "Add another item") is not a submission and
 * must not reach the trigger manager; a full pass, failing or not, must.
 *
 * @group flowdrop
 * @group flowdrop_trigger
 */
#[Group('flowdrop')]
#[Group('flowdrop_trigger')]
class FormHooksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    "system",
    "user",
    "field",
    "options",
    "flowdrop",
    "flowdrop_node_category",
    "flowdrop_node_type",
    "flowdrop_orchestration",
    "flowdrop_workflow",
    "flowdrop_runtime",
    "flowdrop_pipeline",
    "flowdrop_trigger",
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(["flowdrop_trigger"]);
    $this->installEntitySchema("user");
  }

  /**
   * Writes the form event settings.
   *
   * @param array<string, mixed> $values
   *   The values to set.
   */
  protected function setFormSettings(array $values): void {
    $config = $this->config("flowdrop_trigger.settings.form");
    foreach ($values as $key => $value) {
      $config->set($key, $value);
    }
    $config->save();
  }

  /**
   * Runs formAlter() on an empty form that has one handler of its own.
   *
   * @param string $formId
   *   The form ID.
   *
   * @return array<string, mixed>
   *   The altered form.
   */
  protected function alter(string $formId = "contact_form"): array {
    $form = [
      "#submit" => ["own_submit"],
      "#validate" => ["own_validate"],
    ];
    $hooks = $this->container->get(FormHooks::class);
    $this->assertInstanceOf(FormHooks::class, $hooks);
    $hooks->formAlter($form, new FormState(), $formId);
    return $form;
  }

  /**
   * Whether the form carries the FlowDrop handler under a key.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param string $key
   *   Either "#submit" or "#validate".
   */
  protected function hasHandler(array $form, string $key): bool {
    $handlers = $form[$key] ?? [];
    $this->assertIsArray($handlers);
    foreach ($handlers as $handler) {
      if (is_string($handler) && str_starts_with($handler, FormHooks::class . ":")) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the cache tags of a form.
   *
   * @param array<string, mixed> $form
   *   The form.
   *
   * @return array<mixed>
   *   The tags.
   */
  protected function tags(array $form): array {
    $cache = $form["#cache"] ?? [];
    $this->assertIsArray($cache);
    $tags = $cache["tags"] ?? [];
    $this->assertIsArray($tags);
    return $tags;
  }

  /**
   * Returns the handlers of a form under a key.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param string $key
   *   Either "#submit" or "#validate".
   *
   * @return array<mixed>
   *   The handlers.
   */
  protected function handlers(array $form, string $key): array {
    $handlers = $form[$key] ?? [];
    $this->assertIsArray($handlers);
    return $handlers;
  }

  /**
   * With form events off (the default) no handler is attached.
   */
  public function testNoHandlersWhenFormEventsAreDisabled(): void {
    $form = $this->alter();

    $this->assertFalse($this->hasHandler($form, "#submit"));
    $this->assertFalse($this->hasHandler($form, "#validate"));
    $this->assertSame(["own_submit"], $form["#submit"]);
    $this->assertSame(["own_validate"], $form["#validate"]);
  }

  /**
   * The settings' cache tag is on the form even when nothing is attached.
   */
  public function testCacheTagIsPresentWhenDisabledAndWhenEnabled(): void {
    $form = $this->alter();
    $this->assertContains("config:flowdrop_trigger.settings.form", $this->tags($form));

    $this->setFormSettings(["enabled" => TRUE]);
    $form = $this->alter();
    $this->assertContains("config:flowdrop_trigger.settings.form", $this->tags($form));
  }

  /**
   * Existing cache tags on the form are kept.
   */
  public function testExistingCacheTagsAreKept(): void {
    $this->setFormSettings(["enabled" => TRUE]);
    $form = ["#cache" => ["tags" => ["node_list"]]];
    $hooks = $this->container->get(FormHooks::class);
    $this->assertInstanceOf(FormHooks::class, $hooks);
    $hooks->formAlter($form, new FormState(), "contact_form");

    $this->assertContains("node_list", $this->tags($form));
    $this->assertContains("config:flowdrop_trigger.settings.form", $this->tags($form));
  }

  /**
   * Enabled and allowed: both handlers are attached after the form's own.
   */
  public function testHandlersAttachedWhenEnabledAndAllowed(): void {
    $this->setFormSettings(["enabled" => TRUE]);
    $form = $this->alter();

    $this->assertTrue($this->hasHandler($form, "#submit"));
    $this->assertTrue($this->hasHandler($form, "#validate"));
    $this->assertSame("own_submit", $this->handlers($form, "#submit")[0]);
    $this->assertSame("own_validate", $this->handlers($form, "#validate")[0]);
  }

  /**
   * Allow and exclude lists decide per form id, wildcards included.
   *
   * @param array<string, mixed> $settings
   *   The settings to apply on top of enabled.
   * @param string $formId
   *   The form ID.
   * @param bool $expected
   *   Whether the handlers are attached.
   */
  #[DataProvider('formIdCases')]
  public function testFormIdListsDecideAttachment(array $settings, string $formId, bool $expected): void {
    $this->setFormSettings(["enabled" => TRUE] + $settings);
    $form = $this->alter($formId);

    $this->assertSame($expected, $this->hasHandler($form, "#submit"));
    $this->assertSame($expected, $this->hasHandler($form, "#validate"));
  }

  /**
   * Data provider for form id lists.
   *
   * @return array<string, array{array<string, mixed>, string, bool}>
   *   Settings, form id, expected attachment.
   */
  public static function formIdCases(): array {
    return [
      'excluded id' => [["excluded_form_ids" => ["search_form"]], "search_form", FALSE],
      'excluded wildcard' => [["excluded_form_ids" => ["search_*"]], "search_block_form", FALSE],
      'other id not excluded' => [["excluded_form_ids" => ["search_form"]], "contact_form", TRUE],
      'allowed id' => [["allowed_form_ids" => ["contact_form"]], "contact_form", TRUE],
      'not in the allow list' => [["allowed_form_ids" => ["contact_form"]], "user_login_form", FALSE],
      'allowed wildcard' => [["allowed_form_ids" => ["node_*_form"]], "node_page_form", TRUE],
      'exclusion beats allowance' => [
        ["allowed_form_ids" => ["node_*_form"], "excluded_form_ids" => ["node_page_form"]],
        "node_page_form",
        FALSE,
      ],
    ];
  }

  /**
   * An event type left out of allowed_event_types gets no handler.
   */
  public function testOnlyAllowedEventTypesGetHandlers(): void {
    $this->setFormSettings(["enabled" => TRUE, "allowed_event_types" => ["form.submit"]]);
    $form = $this->alter();

    $this->assertTrue($this->hasHandler($form, "#submit"));
    $this->assertFalse($this->hasHandler($form, "#validate"));
  }

  /**
   * Builds FormHooks around a trigger manager that records its calls.
   *
   * @param array<int, string> $calls
   *   Receives the event type of every processFormEvent() call.
   */
  protected function hooksWithRecordingManager(array &$calls): FormHooks {
    $manager = $this->createMock(TriggerManagerInterface::class);
    $manager->method("processFormEvent")->willReturnCallback(
      function (string $eventType) use (&$calls): void {
        $calls[] = $eventType;
      }
    );
    $filter = $this->container->get("flowdrop_trigger.event_filter");
    $this->assertInstanceOf("Drupal\\flowdrop_trigger\\Service\\EventFilterService", $filter);
    return new FormHooks($manager, $this->container->get("current_user"), $filter);
  }

  /**
   * Builds a form state for a validate pass.
   *
   * @param array<string, mixed>|null $triggeringElement
   *   The triggering element, if any.
   */
  protected function validateState(?array $triggeringElement): FormState {
    $formObject = $this->createMock(FormInterface::class);
    $formObject->method("getFormId")->willReturn("contact_form");
    $state = new FormState();
    $state->setFormObject($formObject);
    if ($triggeringElement !== NULL) {
      $state->setTriggeringElement($triggeringElement);
    }
    return $state;
  }

  /**
   * Runs core's form validation over a form carrying the validate handler.
   *
   * Core decides whether a pass is partial before it calls the form-level
   * handlers, so the handler is tested through FormValidator rather than
   * called directly with a hand-set form state.
   *
   * @param array<string, mixed>|null $triggeringElement
   *   The triggering element, if any.
   * @param bool $submitted
   *   Whether submit handlers will run (a button press, not an AJAX change).
   *
   * @return array<int, string>
   *   The event types that reached the trigger manager.
   */
  protected function validateThroughCore(?array $triggeringElement, bool $submitted): array {
    $calls = [];
    $hooks = $this->hooksWithRecordingManager($calls);
    $form = [
      "#validate" => [[$hooks, "handleFormValidate"]],
    ];
    $state = $this->validateState($triggeringElement);
    // setSubmitted() takes no argument: it only ever turns the flag on.
    if ($submitted) {
      $state->setSubmitted();
    }

    $validator = $this->container->get("form_validator");
    $this->assertInstanceOf(FormValidatorInterface::class, $validator);
    $validator->validateForm("contact_form", $form, $state);

    return $calls;
  }

  /**
   * A partial validation pass does not reach the trigger manager.
   *
   * @param array<string, mixed> $element
   *   The triggering element.
   * @param bool $submitted
   *   Whether submit handlers will run.
   */
  #[DataProvider('partialPasses')]
  public function testPartialValidationDoesNotFire(array $element, bool $submitted): void {
    $this->assertSame([], $this->validateThroughCore($element, $submitted));
  }

  /**
   * Data provider for partial passes.
   *
   * @return array<string, array{array<string, mixed>, bool}>
   *   Triggering element, submitted.
   */
  public static function partialPasses(): array {
    return [
      'AJAX change on a select without a limit' => [["#name" => "country", "#type" => "select"], FALSE],
      'button limited to some elements' => [
        ["#name" => "add_more", "#limit_validation_errors" => [["field_x"]], "#submit" => ["add_more_submit"]],
        TRUE,
      ],
      'button limited to none' => [
        ["#name" => "cancel", "#limit_validation_errors" => [], "#submit" => ["cancel_submit"]],
        TRUE,
      ],
    ];
  }

  /**
   * A full validation pass reaches the trigger manager.
   *
   * @param array<string, mixed>|null $element
   *   The triggering element, if any.
   * @param bool $submitted
   *   Whether submit handlers will run.
   */
  #[DataProvider('fullPasses')]
  public function testFullValidationFires(?array $element, bool $submitted): void {
    $this->assertSame(["form.validate"], $this->validateThroughCore($element, $submitted));
  }

  /**
   * Data provider for full validation.
   *
   * @return array<string, array{array<string, mixed>|null, bool}>
   *   Triggering element, submitted.
   */
  public static function fullPasses(): array {
    return [
      'no triggering element' => [NULL, TRUE],
      'plain submit button' => [["#name" => "op"], TRUE],
      'limit explicitly FALSE means full validation' => [["#name" => "op", "#limit_validation_errors" => FALSE], TRUE],
      'limited button without #submit runs the form submit, so core validates fully' => [
        ["#name" => "op", "#limit_validation_errors" => [["field_x"]]],
        TRUE,
      ],
    ];
  }

  /**
   * A full validation pass still fires when the form already has errors.
   */
  public function testFailingFullValidationStillFires(): void {
    $calls = [];
    $hooks = $this->hooksWithRecordingManager($calls);
    $form = [];
    $state = $this->validateState(["#name" => "op"]);
    $state->setErrorByName("title", "Title is required.");

    $hooks->handleFormValidate($form, $state);

    $this->assertSame(["form.validate"], $calls);
  }

}
