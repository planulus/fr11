<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiApiExplorer;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;

/**
 * Reverses text without a provider, to test the run history.
 *
 * The text "fail" makes the run fail.
 */
#[AiApiExplorer(
  id: 'run_history_test',
  title: new TranslatableMarkup('Run history test'),
  description: new TranslatableMarkup('Reverses text, to test how explorers keep runs.'),
)]
final class RunHistoryTestExplorer extends AiApiExplorerPluginBase {

  /**
   * {@inheritdoc}
   */
  public function isActive(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, 'run-history-results');
    $defaults = $this->getEditedRunInput();
    $form['setup']['text'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Text'),
      '#default_value' => $defaults['text'] ?? 'hello',
      '#required' => TRUE,
    ];
    $form['setup']['with_file'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Save the result as a file'),
      '#default_value' => $defaults['with_file'] ?? FALSE,
    ];
    $form['setup']['actions']['run'] = $this->runButton($this->t('Reverse'), 'run-history-results');
    $form['results'] = $this->buildRunResults($form['results'], $form_state);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    $text = (string) $form_state->getValue('text');
    $with_file = (bool) $form_state->getValue('with_file');
    $this->executeRun($form_state, [
      'label' => $text,
      'model' => 'reverse',
      'input' => ['text' => $text, 'with_file' => $with_file],
    ], function (ExplorerRunInterface $run) use ($text, $with_file): array {
      if ($text === 'fail') {
        throw new \RuntimeException('Asked to fail.');
      }
      $files = $with_file ? [$this->runManager()->saveFile(strrev($text), 'reversed.txt', 'text/plain')] : [];
      return [
        'output' => ['text' => strrev($text)],
        'usage' => ['input' => strlen($text), 'output' => strlen($text)],
        'files' => $files,
      ];
    });
  }

  /**
   * {@inheritdoc}
   */
  public function getResponse(array &$form, FormStateInterface $form_state): array {
    return $this->resultsResponse($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    return (new CodeExample())
      ->line('$reversed = strrev(@0);', $run->getInput()['text'] ?? '')
      ->render();
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $build['text'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $run->getOutput()['text'] ?? '',
      '#attributes' => ['class' => ['aie-output']],
    ];
    foreach ($run->getFiles() as $delta => $file) {
      $build['file_' . $delta] = [
        '#type' => 'html_tag',
        '#tag' => 'a',
        '#value' => $file->getFilename(),
        '#attributes' => [
          'href' => $this->runManager()->fileUrl($file),
          'class' => ['run-file'],
        ],
      ];
    }
    return $build;
  }

}
