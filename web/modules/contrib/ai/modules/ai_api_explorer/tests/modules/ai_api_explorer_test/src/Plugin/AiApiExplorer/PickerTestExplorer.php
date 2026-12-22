<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiApiExplorer;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\file\Entity\File;

/**
 * Takes an image with the input picker, to test it without a provider.
 */
#[AiApiExplorer(
  id: 'picker_test',
  title: new TranslatableMarkup('Picker test'),
  description: new TranslatableMarkup('Picks an image and reports what it got, to test the input picker.'),
)]
final class PickerTestExplorer extends AiApiExplorerPluginBase {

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
    $form = $this->buildLayout($form, 'picker-results');
    $source = $this->getSourceFromRequest();
    $form['setup']['image'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Source image'),
      '#media_type' => 'image',
      '#extensions' => 'png jpg jpeg',
      '#default_value' => $source ? $source['file']->id() : NULL,
      '#required' => TRUE,
    ];
    $form['setup']['mask'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Mask'),
      '#media_type' => 'image',
      '#extensions' => 'png',
      '#media' => FALSE,
    ];
    $form['setup']['source_run'] = [
      '#type' => 'value',
      '#value' => $source ? $source['run']->id() : NULL,
    ];
    $form['setup']['actions']['run'] = $this->runButton($this->t('Inspect'), 'picker-results');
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
    $value = $form_state->getValue('image');
    $file = File::load($value['fid']);
    $mask = $form_state->getValue('mask')['fid'] ?? NULL;
    $this->executeRun($form_state, [
      'label' => $file->getFilename(),
      'input' => ['fid' => (int) $file->id(), 'source' => $value['source'], 'mask' => $mask],
      'source' => $form_state->getValue('source_run'),
    ], function () use ($file): array {
      $operation_file = ExplorerFile::toOperationFile($file);
      return [
        'output' => [
          'class' => get_class($operation_file),
          'mime' => $operation_file->getMimeType(),
          'size' => strlen($operation_file->getBinary()),
        ],
        'files' => [$file],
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
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $build['text'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => sprintf('%s %s %d from %s, mask %s', $output['class'] ?? '', $output['mime'] ?? '', $output['size'] ?? 0, $run->getInput()['source'] ?? '', $run->getInput()['mask'] ?? 'none'),
      '#attributes' => ['class' => ['aie-output']],
    ];
    foreach ($run->getFiles() as $file) {
      $build['source'] = $this->useAsSourceLink('picker_test', $run, $file);
    }
    return $build;
  }

}
