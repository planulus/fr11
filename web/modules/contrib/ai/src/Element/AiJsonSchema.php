<?php

namespace Drupal\ai\Element;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Attribute\FormElement;
use Drupal\Core\Render\Element\FormElementBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Provides a form element for editing JSON schemas with CodeMirror.
 *
 * The element renders a CodeMirror 6 editor with JSON language support
 * (syntax highlighting, linting) and syncs the editor content to a hidden
 * textarea for normal form submission.
 *
 * Usage example:
 * @code
 *   $form['json_schema'] = [
 *     '#type' => 'ai_json_schema',
 *     '#title' => t('JSON Schema'),
 *     '#default_value' => '{}',
 *     '#description' => t('Enter a valid JSON schema.'),
 *     // Optional: offer "Create with AI", starting from the last answer.
 *     '#ai_generate' => TRUE,
 *     '#ai_generate_answer' => $last_answer,
 *   ];
 * @endcode
 */
#[FormElement('ai_json_schema')]
class AiJsonSchema extends FormElementBase {

  /**
   * {@inheritdoc}
   */
  public function getInfo() {
    $class = static::class;
    return [
      '#input' => TRUE,
      '#process' => [
        [$class, 'processElement'],
      ],
      '#theme_wrappers' => ['form_element'],
      // Whether to offer "Create with AI", which writes the schema from a
      // plain description with the default chat model.
      '#ai_generate' => FALSE,
      // An answer the host can offer as a start for "Create with AI", such
      // as the last answer in a chat.
      '#ai_generate_answer' => '',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function valueCallback(&$element, $input, FormStateInterface $form_state) {
    if ($input !== FALSE && $input !== NULL) {
      return $input;
    }
    return $element['#default_value'] ?? '';
  }

  /**
   * Process callback to build the CodeMirror editor element.
   *
   * @param array $element
   *   The form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The processed form element.
   */
  public static function processElement(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    $element_id = Html::getUniqueId('ai-json-schema');
    $default_value = $element['#default_value'] ?? '';

    // Build the form input name from parents.
    $name_parts = $element['#parents'];
    $name = array_shift($name_parts);
    if ($name_parts) {
      $name .= '[' . implode('][', $name_parts) . ']';
    }

    // Hidden input that carries the actual form value.
    // Rendered as raw html_tag to avoid render bubbling issues.
    $element['value'] = [
      '#type' => 'html_tag',
      '#tag' => 'input',
      '#attributes' => [
        'type' => 'hidden',
        'name' => $name,
        'value' => $default_value,
        'data-ai-json-schema-textarea' => $element_id,
      ],
      '#value' => '',
    ];

    // Visible textarea as a graceful fallback.
    // JS will hide this and show the CodeMirror editor instead.
    $escaped_value = Html::escape($default_value);
    $element['fallback'] = [
      '#type' => 'html_tag',
      '#tag' => 'textarea',
      '#value' => $escaped_value,
      '#attributes' => [
        'data-ai-json-schema-fallback' => $element_id,
        'rows' => 10,
        'class' => ['ai-json-schema-fallback'],
      ],
    ];

    // Container where CodeMirror will mount.
    // The data-drupal-ck-style-fence attribute opts the editor's descendants
    // out of core's off-canvas dialog style reset (#drupal-off-canvas-wrapper
    // *{ all: revert; } in core/misc/dialog/off-canvas/css/reset.css). Without
    // it, CodeMirror's runtime-injected styles are reverted and the editor
    // renders broken when the element is shown inside an off-canvas dialog.
    $element['editor'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#attributes' => [
        'data-ai-json-schema-editor' => $element_id,
        'data-drupal-ck-style-fence' => '',
        'class' => ['ai-json-schema-editor-wrapper'],
        'style' => 'display: none;',
      ],
    ];

    // Attach the library.
    $element['#attached']['library'][] = 'ai/json_schema_editor';

    if (!empty($element['#ai_generate'])) {
      $answer = (string) ($element['#ai_generate_answer'] ?? '');
      $query = ['target' => $element_id];
      if (trim($answer) !== '') {
        $query['answer'] = 1;
      }
      $url = Url::fromRoute('ai.json_schema_generate', [], ['query' => $query]);
      $access = $url->access(NULL, TRUE);
      CacheableMetadata::createFromRenderArray($element)->addCacheableDependency($access)->applyTo($element);
      if ($access->isAllowed()) {
        $element['#wrapper_attributes']['class'][] = 'ai-json-schema--generate';
        $element['generate'] = [
          '#type' => 'link',
          '#title' => new TranslatableMarkup('Create with AI'),
          '#url' => $url,
          '#attributes' => [
            'class' => ['use-ajax', 'button', 'button--small', 'ai-json-schema-generate-button'],
            'data-ai-json-schema-generate' => $element_id,
            'data-dialog-type' => 'modal',
            'data-dialog-options' => json_encode([
              'width' => 640,
              'title' => (string) new TranslatableMarkup('Create a schema with AI'),
              // Full width at the bottom of the screen on phones.
              'classes' => ['ui-dialog' => 'ai-json-schema-generate-dialog'],
            ]),
          ],
          // Shown next to the label, before the editor.
          '#weight' => -10,
          '#attached' => ['library' => ['core/drupal.dialog.ajax', 'ai/json_schema_generate']],
        ];
        if (isset($query['answer'])) {
          // Read by the dialog when people start from the last answer.
          $element['generate']['#attributes']['data-ai-json-schema-answer'] = $answer;
        }
      }
    }

    return $element;
  }

}
