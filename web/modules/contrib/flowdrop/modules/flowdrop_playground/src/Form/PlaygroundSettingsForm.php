<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flowdrop_playground\Constants\NoticeLevel;

/**
 * Settings form for FlowDrop Playground configuration.
 *
 * Edits the three keys of flowdrop_playground.settings: auto_run (console
 * default), persist_job_logs and notice_level (what the Playground's
 * observers post into a session).
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class PlaygroundSettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   The editable config names.
   */
  protected function getEditableConfigNames(): array {
    return ["flowdrop_playground.settings"];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return "flowdrop_playground_settings_form";
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config("flowdrop_playground.settings");

    // Execution Settings.
    $form["execution"] = [
      "#type" => "details",
      "#title" => $this->t("Execution"),
      "#open" => TRUE,
      "#tree" => TRUE,
    ];

    $form["execution"]["auto_run"] = [
      "#type" => "checkbox",
      "#title" => $this->t("Auto-run workflows that take no message"),
      "#description" => $this->t("When enabled, a workflow whose interface declares no <code>message</code> turn port (a form-only or Run workflow) executes automatically when the playground page loads. A workflow that takes a message always waits for the person. Disable this to require users to click the Run button."),
      "#default_value" => $config->get("auto_run") ?? FALSE,
    ];

    // Reporting: what the Playground's observers post into a session.
    $form["reporting"] = [
      "#type" => "details",
      "#title" => $this->t("Reporting"),
      "#description" => $this->t("Rows the Playground posts into a session besides the conversation. Changes apply to new rows only."),
      "#open" => TRUE,
      "#tree" => TRUE,
    ];

    $form["reporting"]["persist_job_logs"] = [
      "#type" => "checkbox",
      "#title" => $this->t("Post a log row per finished job"),
      "#description" => $this->t("One row per node run, iterations included. Hiding log rows in the Playground does not stop them being written; turn this off to stop writing them."),
      "#default_value" => $config->get("persist_job_logs") ?? TRUE,
    ];

    $form["reporting"]["notice_level"] = [
      "#type" => "radios",
      "#title" => $this->t("Notices"),
      "#options" => [
        NoticeLevel::Full->value => $this->t("All: the started notice and every outcome notice"),
        NoticeLevel::OutcomeOnly->value => $this->t("Outcomes only: completed, failed, paused, cancelled, no output, stopped, reset and timeout"),
        NoticeLevel::None->value => $this->t("None"),
      ],
      "#default_value" => NoticeLevel::fromConfig($config->get("notice_level"))->value,
    ];

    /** @var array<string, mixed> $form */
    $form = parent::buildForm($form, $form_state);
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @param-out array<mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config("flowdrop_playground.settings")
      ->set("auto_run", (bool) $form_state->getValue(["execution", "auto_run"]))
      ->set("persist_job_logs", (bool) $form_state->getValue(["reporting", "persist_job_logs"]))
      ->set("notice_level", NoticeLevel::fromConfig($form_state->getValue(["reporting", "notice_level"]))->value)
      ->save();

    parent::submitForm($form, $form_state);
  }

}
