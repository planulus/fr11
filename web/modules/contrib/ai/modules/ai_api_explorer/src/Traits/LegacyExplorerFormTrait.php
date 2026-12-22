<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Traits;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ai\AiProviderInterface;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\GenericType\FileBaseInterface;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\Plugin\ProviderProxy;

/**
 * The explorer API of AI 1.5.0, kept for explorers built on it.
 *
 * @internal
 *   Part of \Drupal\ai_api_explorer\AiApiExplorerPluginBase, split out
 *   for readability. Explorers extend that class instead of using this
 *   trait.
 */
trait LegacyExplorerFormTrait {

  /**
   * {@inheritDoc}
   */
  public function getCodeExampleTemplate(): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Code Example'),
      '#open' => FALSE,
      '#attributes' => [
        '#class' => [
          'ai-code-wrapper',
        ],
      ],
      'code' => [
        '#type' => 'html_tag',
        '#tag' => 'code',
        '#value' => '',
        '#attributes' => [
          'style' => 'display: block; white-space: pre-wrap; padding: 20px;',
        ],
      ],
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function getFormTemplate(array $form, string $ajax_id, string $layout = 'two_columns'): array {
    // The explorers of this module use buildLayout(); the styling of this
    // older layout only loads for explorers that still use it.
    $form['#attached']['library'][] = 'ai_api_explorer/explorer';
    $form['left'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => [
          ($layout == 'two_columns') ? 'ai-left-side' : 'ai-three-info',
        ],
      ],
    ];

    if ($layout !== 'two_columns') {
      $form['middle'] = [
        '#type' => 'container',
        '#attributes' => [
          'id' => $ajax_id,
          'class' => [
            'ai-three-middle',
          ],
        ],
      ];
    }

    $form['right'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => [
          ($layout == 'two_columns') ? 'ai-right-side' : 'ai-three-info',
        ],
      ],
    ];

    if ($layout == 'two_columns') {
      $form['right']['#attributes']['id'] = $ajax_id;
      $response_element = &$form['right'];
    }
    else {
      $response_element = &$form['middle'];
    }

    $response_element['response'] = [
      '#type' => 'inline_template',
      '#template' => '{{ ai_response }}',
      '#weight' => 1000,
      '#context' => [
        'ai_response' => [
          'heading' => [
            '#type' => 'html_tag',
            '#tag' => 'h2',
            '#value' => $this->t('Response will appear here.'),
          ],
        ],
      ],
    ];

    $form['markup_end'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => [
          'ai-break',
        ],
      ],
      '#weight' => 1001,
    ];

    return $form;
  }

  /**
   * {@inheritDoc}
   */
  public function generateFile(string $type = 'audio'): FileBaseInterface|null {
    $return = NULL;

    $files = $this->getRequest()->files->all();
    if ($file = reset($files)) {

      if ($type == 'audio') {
        $file = (array_key_exists('file', $file)) ? $file['file'] : NULL;
      }
      else {
        $file = (array_key_exists($type, $file)) ? $file[$type] : NULL;
      }

      if ($file) {
        $mime_type = $file->getMimeType();
        $raw_file = file_get_contents($file->getPathname());
        $file_name = $file->getClientOriginalName();

        // If mimetype is application/octet-stream, we need to guess the type.
        if ($mime_type == 'application/octet-stream') {
          // Get the file extension from the filename.
          $extension = pathinfo($file_name, PATHINFO_EXTENSION);
          // Guess the mime type based on the extension.
          $mime_type = match ($extension) {
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
          };
        }

        if ($type == 'audio') {
          $return = new AudioFile($raw_file, $mime_type, $file_name);
        }
        elseif ($type == 'image') {
          $return = new ImageFile($raw_file, $mime_type, $file_name);
        }
      }
    }

    return $return;
  }

  /**
   * {@inheritDoc}
   */
  public function addProviderCodeExample(AiProviderInterface|ProviderProxy $provider):string {
    // HTML with line breaks: the values are escaped, as they come from the
    // form.
    $code = '$config = [<br>';
    foreach ($provider->getConfiguration() as $key => $value) {
      $key = Html::escape((string) $key);
      if (is_string($value)) {
        $code .= '&nbsp;&nbsp;"' . $key . '" => "' . Html::escape($value) . '",<br>';
      }
      elseif (is_array($value)) {
        $code .= '&nbsp;&nbsp;"' . $key . '" => ' . Html::escape(var_export($value, TRUE)) . ',<br>';
      }
      else {
        $code .= '&nbsp;&nbsp;"' . $key . '" => ' . Html::escape((string) $value) . ',<br>';
      }
    }
    $code .= '];<br><br>';

    return $code;
  }

  /**
   * Ajax callback accounting for the different form structure.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return mixed
   *   The correct section of the form.
   *
   * @see \Drupal\ai\Service\AiProviderFormHelper::loadModelsAjaxCallback
   */
  public static function loadModelsAjaxCallback(array &$form, FormStateInterface $form_state): mixed {
    $prefix = $form_state->getTriggeringElement()['#ajax']['data-prefix'];
    $form_state->setRebuild();
    return $form['left'][$prefix . 'ajax_prefix'];
  }

}
