<?php

declare(strict_types=1);

namespace Drupal\ai_json_schema_test\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * A form with a JSON schema field that offers "Create with AI".
 */
final class SchemaForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_json_schema_test_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['schema'] = [
      '#type' => 'ai_json_schema',
      '#title' => $this->t('Schema'),
      '#ai_generate' => TRUE,
      '#ai_generate_answer' => '{"name": "Tent", "weight_kg": 2}',
    ];
    $form['plain'] = [
      '#type' => 'ai_json_schema',
      '#title' => $this->t('Plain schema'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

}
