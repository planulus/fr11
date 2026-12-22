<?php

declare(strict_types=1);

namespace Drupal\ai_prompt_test\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Provides a form with two AI Prompt elements for testing.
 */
class AiPromptElementTestForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_prompt_test_element_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['ai_prompt_test.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('ai_prompt_test.settings');

    // Nest the elements, so the element names built from #parents are tested
    // with more than one AI Prompt element in the same form.
    $form['prompts'] = [
      '#type' => 'container',
      '#tree' => TRUE,
    ];
    $form['prompts']['tags'] = [
      '#type' => 'ai_prompt',
      '#title' => $this->t('Tags prompt'),
      '#prompt_types' => ['test_tags'],
      '#required' => TRUE,
      '#default_value' => $config->get('tags_prompt'),
      '#parents' => ['prompts', 'tags'],
    ];
    $form['prompts']['vocabulary'] = [
      '#type' => 'ai_prompt',
      '#title' => $this->t('Vocabulary prompt'),
      '#prompt_types' => ['test_vocabulary'],
      '#required' => TRUE,
      '#default_value' => $config->get('vocabulary_prompt'),
      '#parents' => ['prompts', 'vocabulary'],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('ai_prompt_test.settings')
      ->set('tags_prompt', $form_state->getValue(['prompts', 'tags']))
      ->set('vocabulary_prompt', $form_state->getValue(['prompts', 'vocabulary']))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
