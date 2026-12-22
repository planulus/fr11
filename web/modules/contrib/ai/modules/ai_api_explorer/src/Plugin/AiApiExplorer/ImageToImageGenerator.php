<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ImageToImage\ImageToImageInput;
use Drupal\ai\Utility\CastUtility;
use Drupal\ai\Utility\ConstraintOptionsUtility;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;

/**
 * Edits, cuts out, fills or upscales an image and compares it with the source.
 */
#[AiApiExplorer(
  id: 'image_to_image_generator',
  title: new TranslatableMarkup('Image to Image Explorer'),
  description: new TranslatableMarkup('Edit, clean up or upscale an image you already have, then compare the result with the original.'),
  operation_types: ['image_to_image'],
)]
final class ImageToImageGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'image-to-image-results';

  /**
   * The prompt field of each task.
   */
  private const PROMPT_FIELDS = [
    'edit' => 'edit_prompt',
    'nobg' => 'nobg_prompt',
    'fill' => 'fill_prompt',
    'upscale' => 'upscale_prompt',
  ];

  /**
   * The provider settings each task sets when the model has them.
   */
  private const TASK_SETTINGS = [
    'edit' => ['input_fidelity'],
    'nobg' => ['background', 'output_format'],
    'fill' => [],
    'upscale' => ['scale', 'creativity'],
  ];

  /**
   * The model capability each task relies on, where there is one.
   */
  private const TASK_CAPABILITIES = [
    'nobg' => 'image_to_image_remove_background',
    'fill' => 'image_to_image_inpaint',
    'upscale' => 'image_to_image_upscale',
  ];

  /**
   * Setting values to try for a choice, in the words providers use.
   */
  private const SETTING_VALUES = [
    'background' => [
      'transparent' => ['transparent'],
      'white' => ['opaque', 'white'],
    ],
  ];

  /**
   * File extensions of the image types providers return.
   */
  private const EXTENSIONS = [
    'image/png' => 'png',
    'image/jpeg' => 'jpg',
    'image/webp' => 'webp',
    'image/gif' => 'gif',
    'image/avif' => 'avif',
  ];

  /**
   * The output formats to pick from, by their names.
   */
  private const FORMATS = [
    'png' => 'PNG',
    'webp' => 'WebP',
    'jpeg' => 'JPEG',
  ];

  /**
   * The largest painted mask the explorer reads, in bytes.
   */
  private const MAX_MASK_BYTES = 20 * 1024 * 1024;

  /**
   * The icon of each task, from the ai_api_explorer icon pack.
   */
  private const TASK_ICONS = [
    'edit' => 'wand-sparkles',
    'nobg' => 'scissors',
    'fill' => 'brush',
    'upscale' => 'expand',
  ];

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $source = $defaults ? NULL : $this->getSourceFromRequest();
    $task = in_array($defaults['task'] ?? NULL, array_keys(self::PROMPT_FIELDS), TRUE) ? $defaults['task'] : 'edit';
    $prompt = (string) ($defaults['prompt'] ?? '');

    $form['setup']['image'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Source image'),
      '#media_type' => 'image',
      '#operation_type' => 'image_to_image',
      '#default_value' => $defaults['fid'] ?? ($source ? $source['file']->id() : NULL),
      '#required' => TRUE,
      '#attributes' => ['data-aie-i2i-source' => ''],
    ];
    $form['setup']['source_run'] = [
      '#type' => 'value',
      '#value' => $source ? $source['run']->id() : NULL,
    ];
    $form['setup']['flatten'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Flatten transparency onto white'),
      '#description' => $this->t('Some models treat transparent pixels as the area to change and return a mostly empty image.'),
      '#default_value' => $defaults['flatten'] ?? TRUE,
    ];

    $form['setup']['task_title'] = ExplorerUi::sectionTitle($this->t('What do you want to do?'));
    $form['setup']['task'] = [
      '#type' => 'radios',
      '#title' => $this->t('Task'),
      '#title_display' => 'invisible',
      '#options' => $this->taskOptions(),
      '#default_value' => $task,
      '#attributes' => ['class' => ['aie-image-to-image__tasks']],
    ];
    $form['setup']['provider'] = $this->providerElement('image_to_image', $defaults['provider'] ?? $this->queryProvider(), [
      '#show_capabilities' => TRUE,
      '#capability_details_callback' => [self::class, 'modelDetails'],
    ]);

    $form['setup']['edit'] = $this->taskSection('edit', $this->t('Edit'));
    $form['setup']['edit']['edit_prompt'] = $this->promptField(
      $this->t('Describe the change'),
      $this->t('For example: make it night, add rain, keep the composition.'),
      $task === 'edit' ? $prompt : '',
      4,
    );
    $form['setup']['edit']['fidelity_setting'] = $this->settingWrapper('input_fidelity');
    $form['setup']['edit']['fidelity_setting']['fidelity'] = [
      '#type' => 'radios',
      '#title' => $this->t('Keep details from the source'),
      '#options' => ['low' => $this->t('Low'), 'high' => $this->t('High')],
      '#default_value' => $defaults['fidelity'] ?? 'high',
      '#description' => $this->t('High keeps faces, logos and text closer to the original.'),
      '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
    ];

    $form['setup']['nobg'] = $this->taskSection('nobg', $this->t('Background'));
    $form['setup']['nobg']['background_setting'] = $this->settingWrapper('background');
    $form['setup']['nobg']['background_setting']['background'] = [
      '#type' => 'radios',
      '#title' => $this->t('Replace it with'),
      '#options' => ['transparent' => $this->t('Transparency'), 'white' => $this->t('White')],
      '#default_value' => $defaults['background'] ?? 'transparent',
      '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
    ];
    $form['setup']['nobg']['format_setting'] = $this->settingWrapper('output_format');
    $form['setup']['nobg']['format_setting']['format'] = [
      '#type' => 'radios',
      '#title' => $this->t('Format'),
      '#options' => self::FORMATS,
      '#default_value' => $defaults['format'] ?? 'png',
      '#description' => $this->t('JPEG cannot store transparency, so it is off for a transparent background.'),
      '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
    ];
    $form['setup']['nobg']['nobg_prompt'] = $this->promptField(
      $this->t('Extra instructions (optional)'),
      $this->t('For example: keep the shadow under the mug.'),
      $task === 'nobg' ? $prompt : '',
      2,
    ) + ['#wrapper_attributes' => ['data-aie-i2i-optional-prompt' => '']];

    $form['setup']['fill'] = $this->taskSection('fill', $this->t('Area to fill'));
    $form['setup']['fill']['mask_card'] = $this->maskCard();
    $form['setup']['fill']['mask_data'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Painted mask'),
      '#maxlength' => NULL,
      '#default_value' => $task === 'fill' ? $this->maskDataUrl((int) ($defaults['mask_fid'] ?? 0)) : '',
      '#attributes' => [
        'data-aie-i2i-mask-data' => '',
        'tabindex' => '-1',
        'autocomplete' => 'off',
      ],
      '#wrapper_attributes' => [
        'class' => ['aie-sr'],
        'aria-hidden' => 'true',
      ],
    ];
    $form['setup']['fill']['mask_upload'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'aie-i2i-mask-upload',
        'class' => ['aie-image-to-image__mask-upload'],
        'hidden' => 'hidden',
      ],
      'mask' => [
        '#type' => 'ai_api_explorer_file',
        '#title' => $this->t('Mask'),
        '#media_type' => 'image',
        '#extensions' => 'png',
        '#recent' => FALSE,
        '#media' => FALSE,
        '#description' => $this->t('A PNG the size of the source image. Transparent pixels mark the area to fill.'),
        '#attributes' => ['data-aie-i2i-mask-file' => ''],
      ],
    ];
    $form['setup']['fill']['fill_prompt'] = $this->promptField(
      $this->t('What should appear there?'),
      $this->t('Describe what goes in the painted area.'),
      $task === 'fill' ? $prompt : '',
      4,
    );

    $form['setup']['upscale'] = $this->taskSection('upscale', $this->t('Upscale'));
    $form['setup']['upscale']['scale_setting'] = $this->settingWrapper('scale');
    $form['setup']['upscale']['scale_setting']['scale'] = [
      '#type' => 'radios',
      '#title' => $this->t('Scale'),
      '#options' => ['2' => '2×', '4' => '4×'],
      '#default_value' => (string) ($defaults['scale'] ?? '4'),
      '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
    ];
    $form['setup']['upscale']['scale_setting']['dims'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => '',
      '#attributes' => [
        'class' => ['aie-image-to-image__dims'],
        'data-aie-i2i-dims' => '',
        'aria-live' => 'polite',
        'hidden' => 'hidden',
      ],
    ];
    $form['setup']['upscale']['creativity_setting'] = $this->settingWrapper('creativity');
    $form['setup']['upscale']['creativity_setting']['creativity'] = [
      '#type' => 'range',
      '#title' => $this->t('Creativity'),
      '#min' => 0,
      '#max' => 100,
      '#step' => 5,
      '#default_value' => (int) ($defaults['creativity'] ?? 30),
      '#description' => Markup::create('<span>' . Html::escape((string) $this->t('Faithful')) . '</span><span>' . Html::escape((string) $this->t('Adds detail')) . '</span>'),
      '#wrapper_attributes' => ['class' => ['aie-image-to-image__range']],
    ];
    $form['setup']['upscale']['upscale_prompt'] = $this->promptField(
      $this->t('Describe the image (optional)'),
      $this->t('Helps the model invent believable detail, for example: ceramic mug, linen, morning light.'),
      $task === 'upscale' ? $prompt : '',
      2,
    ) + ['#wrapper_attributes' => ['data-aie-i2i-optional-prompt' => '']];
    $form['setup']['#element_validate'][] = [self::class, 'validateRun'];

    $buttons = [
      'edit' => [$this->t('Edit image'), $this->t('Editing the image')],
      'nobg' => [$this->t('Remove background'), $this->t('Removing the background')],
      'fill' => [$this->t('Fill the painted area'), $this->t('Filling the area')],
      'upscale' => [$this->t('Upscale'), $this->t('Upscaling')],
    ];
    foreach ($buttons as $key => [$label, $running]) {
      // One button per task, so each says what it does. They share a name,
      // and the task radios decide what runs.
      $form['setup']['actions']['run_' . $key] = $this->runButton($label, self::RESULTS, $running) + [
        '#states' => ['visible' => [':input[name="task"]' => ['value' => $key]]],
      ];
      // Retry presses the button of the picked task, see the script.
      $form['setup']['actions']['run_' . $key]['#attributes']['data-aie-i2i-run'] = $key;
    }
    $last = $this->runManager()->getRuns($this->getPluginId(), $form_state, 1);
    $duration = $last && $last[0]->getDuration() !== NULL ? ExplorerUi::duration($last[0]->getDuration()) : NULL;
    $form['setup']['actions']['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $duration ? $this->t('The last run took @duration.', ['@duration' => $duration]) : '',
      '#attributes' => [
        'class' => ['aie-image-to-image__hint'],
        'data-aie-i2i-last' => '',
      ] + ($duration ? [] : ['hidden' => 'hidden']),
    ];

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Pick an image and a task, then run it. Before and after show up here.'));
    return $form;
  }

  /**
   * Checks the task fields and reads the painted mask.
   *
   * Only for the run button, so picking a model does not show errors.
   */
  public static function validateRun(array &$element, FormStateInterface $form_state, array &$complete_form): void {
    if (($form_state->getTriggeringElement()['#name'] ?? '') !== 'aie_run') {
      return;
    }
    $task = self::taskValue($form_state);
    $prompt = trim((string) $form_state->getValue(self::PROMPT_FIELDS[$task]));
    if ($task === 'edit' && $prompt === '') {
      $form_state->setErrorByName('edit_prompt', new TranslatableMarkup('Describe the change.'));
    }
    if ($task === 'fill' && $prompt === '') {
      $form_state->setErrorByName('fill_prompt', new TranslatableMarkup('Describe what should appear in the painted area.'));
    }
    if ($task === 'nobg' && $form_state->getValue('background') === 'transparent' && $form_state->getValue('format') === 'jpeg') {
      $form_state->setErrorByName('format', new TranslatableMarkup('JPEG cannot store transparency. Pick PNG or WebP, or a white background.'));
    }
    if ($task !== 'fill') {
      return;
    }

    $mask = NULL;
    $data = trim((string) $form_state->getValue('mask_data'));
    if ($data !== '') {
      $prefix = 'data:image/png;base64,';
      $binary = str_starts_with($data, $prefix) ? base64_decode(substr($data, strlen($prefix)), TRUE) : FALSE;
      $info = is_string($binary) && strlen($binary) <= self::MAX_MASK_BYTES ? @getimagesizefromstring($binary) : FALSE;
      if (!$info || $info['mime'] !== 'image/png') {
        $form_state->setErrorByName('mask_data', new TranslatableMarkup('The painted mask could not be read. Paint it again.'));
        return;
      }
      $form_state->setTemporaryValue('aie_i2i_mask', $binary);
      $mask = [$info[0], $info[1]];
    }
    elseif ($fid = (int) (((array) $form_state->getValue('mask'))['fid'] ?? 0)) {
      $file = File::load($fid);
      $info = $file instanceof FileInterface ? @getimagesize($file->getFileUri()) : FALSE;
      $mask = $info ? [$info[0], $info[1]] : NULL;
    }
    else {
      $form_state->setErrorByName('mask_data', new TranslatableMarkup('Paint the area to fill, or upload a mask.'));
      return;
    }

    // Providers reject a mask of another size, after a paid upload.
    $image = File::load((int) (((array) $form_state->getValue('image'))['fid'] ?? 0));
    $size = $image instanceof FileInterface ? @getimagesize($image->getFileUri()) : FALSE;
    if ($mask && $size && ($mask[0] !== $size[0] || $mask[1] !== $size[1])) {
      $form_state->setErrorByName('mask_data', new TranslatableMarkup('The mask is @mask but the image is @image. Paint the mask again or upload one of the same size.', [
        '@mask' => $mask[0] . ' × ' . $mask[1],
        '@image' => $size[0] . ' × ' . $size[1],
      ]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    $task = self::taskValue($form_state);
    $file = File::load((int) (((array) $form_state->getValue('image'))['fid'] ?? 0));
    if (!$file instanceof FileInterface) {
      return;
    }
    $provider_value = (array) $form_state->getValue('provider');
    $flatten = (bool) $form_state->getValue('flatten');
    $prompt = trim((string) $form_state->getValue(self::PROMPT_FIELDS[$task]));
    $choices = [
      'fidelity' => (string) $form_state->getValue('fidelity'),
      'background' => (string) $form_state->getValue('background'),
      'format' => (string) $form_state->getValue('format'),
      'scale' => (int) $form_state->getValue('scale'),
      'creativity' => max(0, min(100, (int) $form_state->getValue('creativity'))),
    ];
    $settings = $this->taskSettings($task, $choices);
    $text = $this->promptText($task, $prompt, $choices['background']);
    [$mask, $mask_from] = $task === 'fill' ? $this->maskFile($form_state) : [NULL, NULL];

    $this->executeRun($form_state, [
      'label' => $text !== '' ? $text : $file->getFilename(),
      'input' => [
        'task' => $task,
        'fid' => (int) $file->id(),
        'flatten' => $flatten,
        'prompt' => $prompt,
        'mask_fid' => $mask ? (int) $mask->id() : NULL,
        // A mask is no image to pick as the input of another run.
        'hidden_fids' => $mask ? [(int) $mask->id()] : [],
        'provider' => $provider_value,
      ] + $choices,
      'source' => $form_state->getValue('source_run'),
      // The source and mask stay with the run, also a failed one, so Edit
      // and Retry find them.
      'files' => array_values(array_filter([$file, $mask])),
    ], function (ExplorerRunInterface $run) use ($task, $file, $provider_value, $flatten, $text, $settings, $mask, $mask_from): array {
      [$provider, $provider_id, $model_id, $configuration] = $this->createProviderFromValue($provider_value, 'image_to_image');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      [$applied, $skipped] = $this->resolveSettings($provider->getAvailableConfiguration('image_to_image', $model_id), $settings);
      $provider->setConfiguration(array_merge($configuration, $applied));

      $image = ExplorerFile::toOperationFile($file);
      if (!$image instanceof ImageFile) {
        // The run card shows these messages to the user, so they are
        // translated.
        $message = (string) $this->t('Pick an image file.');
        throw new \RuntimeException($message);
      }
      $source_size = @getimagesizefromstring($image->getBinary());
      $flattened = $flatten && self::hasTransparency($image->getBinary());
      $input = new ImageToImageInput($flattened ? self::flatten($image) : $image);

      $sent = NULL;
      if ($text === '' && $provider->requiresImageToImagePrompt($model_id)) {
        $message = (string) $this->t('This model needs a prompt. Describe the image or the change.');
        throw new \RuntimeException($message);
      }
      if ($text !== '' && $provider->hasImageToImagePrompt($model_id)) {
        $input->setPrompt($text);
        $sent = $text;
      }
      elseif ($text !== '') {
        $skipped[] = 'prompt';
      }
      if ($mask && !$provider->hasImageToImageMask($model_id)) {
        $message = (string) $this->t('This model cannot take a mask. Pick a model that can fill an area.');
        throw new \RuntimeException($message);
      }
      if (!$mask && $provider->requiresImageToImageMask($model_id)) {
        $message = (string) $this->t('This model needs a mask. Pick "Fill an area" and paint the area to change.');
        throw new \RuntimeException($message);
      }
      if ($mask) {
        $input->setMask(new ImageFile((string) file_get_contents($mask->getFileUri()), 'image/png', $mask->getFilename()));
      }

      $output = $provider->imageToImage($input, $model_id, ['ai_api_explorer']);
      $images = [];
      $files = [];
      foreach (array_values($output->getNormalized()) as $delta => $result) {
        if (!$result instanceof ImageFile || $result->getBinary() === '') {
          continue;
        }
        $binary = $result->getBinary();
        $info = @getimagesizefromstring($binary);
        // A type the data does not prove is kept only for known image
        // formats: the file is served with it, so it must not be HTML or SVG.
        $claimed = (string) $result->getMimeType();
        $mime = $info ? (string) $info['mime'] : (isset(self::EXTENSIONS[$claimed]) ? $claimed : 'image/png');
        $saved = $this->runManager()->saveFile($binary, $this->resultFilename($file, $task, $applied, $mime, $delta), $mime);
        $files[] = $saved;
        $images[] = [
          'fid' => (int) $saved->id(),
          'width' => $info ? (int) $info[0] : 0,
          'height' => $info ? (int) $info[1] : 0,
          'mime' => $mime,
          'transparent' => self::hasTransparency($binary),
        ];
      }
      if (!$images) {
        $message = (string) $this->t('The provider returned no image.');
        throw new \RuntimeException($message);
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'images' => $images,
          'source' => [
            'fid' => (int) $file->id(),
            'width' => $source_size ? (int) $source_size[0] : 0,
            'height' => $source_size ? (int) $source_size[1] : 0,
          ],
          'prompt' => $sent,
          'settings' => $applied,
          'skipped' => $skipped,
          'flattened' => $flattened,
          'mask' => $mask_from,
        ],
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
   * Describes what the selected model takes, under the model select.
   *
   * The script reads the data attribute to show only the settings the model
   * has.
   *
   * @param array $element
   *   The provider element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $context
   *   The selection summary with the provider instance.
   *
   * @return array
   *   The render array.
   */
  public static function modelDetails(array $element, FormStateInterface $form_state, array $context): array {
    $provider = $context['provider'] ?? NULL;
    $model_id = (string) ($context['model_id'] ?? '');
    if (!is_object($provider) || $model_id === '' || !in_array('image_to_image', $provider->getSupportedOperationTypes(), TRUE)) {
      return [];
    }
    $prompt = $provider->requiresImageToImagePrompt($model_id) ? 'required' : ($provider->hasImageToImagePrompt($model_id) ? 'optional' : 'none');
    $mask = $provider->requiresImageToImageMask($model_id) ? 'required' : ($provider->hasImageToImageMask($model_id) ? 'optional' : 'none');
    $keys = array_merge(...array_values(self::TASK_SETTINGS));
    $settings = array_values(array_intersect($keys, array_keys($provider->getAvailableConfiguration('image_to_image', $model_id))));
    // Models list what they can do; a task the model does not list is
    // worth a word before a paid run.
    $declared = array_keys((array) ($context['supported'] ?? []));
    $tasks = [];
    foreach (self::TASK_CAPABILITIES as $task => $capability) {
      $tasks[$task] = in_array($capability, $declared, TRUE);
    }
    $text = [
      'required' => new TranslatableMarkup('Prompt required.'),
      'optional' => new TranslatableMarkup('Prompt optional.'),
      'none' => new TranslatableMarkup('No prompt.'),
    ][$prompt] . ' ' . [
      'required' => new TranslatableMarkup('Mask required.'),
      'optional' => new TranslatableMarkup('Mask optional.'),
      'none' => new TranslatableMarkup('No mask.'),
    ][$mask];
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $text,
      '#attributes' => [
        'class' => ['aie-image-to-image__caps'],
        'data-aie-i2i-caps' => (string) json_encode([
          'prompt' => $prompt,
          'mask' => $mask,
          'settings' => $settings,
          'tasks' => $tasks,
        ]),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunResults(array $results, FormStateInterface $form_state, string|TranslatableMarkup|null $empty_text = NULL): array {
    $results = parent::buildRunResults($results, $form_state, $empty_text);
    if (!empty($results['head']['actions'])) {
      // One switch for every run, so runs are easy to compare in one view.
      $results['head']['actions'] = [
        'view' => ExplorerUi::viewSwitch('i2i-compare', $this->t('Compare view'), [
          'slider' => $this->t('Slider'),
          'side' => $this->t('Side by side'),
        ]),
      ] + $results['head']['actions'];
    }
    if (!empty($results['head']['actions'])) {
      $results['tip'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => Markup::create(ExplorerUi::icon('compare', 14) . Html::escape((string) $this->t('Drag across a result to compare. Use as source to keep editing a result.'))),
        '#attributes' => ['class' => ['aie-note']],
        '#weight' => 99,
      ];
    }
    return $results;
  }

  /**
   * {@inheritdoc}
   */
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|array|null {
    $output = $run->getOutput();
    if ($run->getStatus() !== ExplorerRunStatus::Error && array_key_exists('prompt', $output) && $output['prompt'] === NULL) {
      return [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $this->t('No prompt'),
        '#attributes' => ['class' => ['aie-image-to-image__no-prompt']],
      ];
    }
    return parent::runTitle($run);
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $task = (string) ($run->getInput()['task'] ?? 'edit');
    $scale = $run->getOutput()['settings']['scale'] ?? NULL;
    if ($task === 'upscale' && $scale) {
      return $this->t('Upscale @scale×', ['@scale' => $scale]);
    }
    return $this->taskLabels()[$task] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = [];
    if ($model = $this->modelLabel($run->getProvider(), $run->getModel())) {
      $meta[] = $model;
    }
    $output = $run->getOutput();
    $image = $output['images'][0] ?? NULL;
    if ($image && !empty($image['width'])) {
      $source = $output['source'] ?? [];
      $after = $image['width'] . ' × ' . $image['height'];
      $before = !empty($source['width']) ? $source['width'] . ' × ' . $source['height'] : $after;
      $meta[] = $before === $after ? $after : (string) $this->t('@before to @after', [
        '@before' => $before,
        '@after' => $after,
      ]);
    }
    if ($image) {
      $format = $this->formatLabel((string) $image['mime']);
      $meta[] = !empty($image['transparent']) ? (string) $this->t('@format, transparent', ['@format' => $format]) : $format;
    }
    if (($output['mask'] ?? NULL) === 'painted') {
      $meta[] = (string) $this->t('Painted mask');
    }
    elseif (($output['mask'] ?? NULL) === 'upload') {
      $meta[] = (string) $this->t('Uploaded mask');
    }
    if (!empty($output['flattened'])) {
      $meta[] = (string) $this->t('Flattened onto white');
    }
    if ($run->getDuration() !== NULL) {
      $meta[] = ExplorerUi::duration($run->getDuration());
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    $actions = [];
    $file = $this->resultFiles($run)[0][1] ?? NULL;
    if ($file && $run->getStatus() !== ExplorerRunStatus::Error) {
      $actions['source'] = $this->useAsSourceLink($this->getPluginId(), $run, $file);
      $actions['download'] = [
        '#type' => 'html_tag',
        '#tag' => 'a',
        '#value' => ExplorerUi::icon('download', 15),
        '#attributes' => [
          'href' => $this->runManager()->fileUrl($file),
          'download' => $file->getFilename(),
          'class' => ['aie-icon-btn'],
          'aria-label' => (string) $this->t('Download the result'),
          'title' => (string) $this->t('Download the result'),
        ],
      ];
    }
    return $actions + parent::runActions($run);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $source = $this->runFile($run, (int) ($output['source']['fid'] ?? 0));
    $source_url = $source ? $this->runManager()->fileUrl($source) : NULL;
    $title = (string) ($output['prompt'] ?? '') ?: (string) ($this->taskLabels()[$run->getInput()['task'] ?? 'edit'] ?? '');
    // The setup panel says how long the newest run took.
    $build = [
      'duration' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => '',
        '#attributes' => [
          'data-aie-i2i-duration' => ExplorerUi::duration($run->getDuration()),
          'hidden' => 'hidden',
        ],
      ],
    ];
    foreach ($this->resultFiles($run) as $delta => [$item, $file]) {
      if (!$file) {
        $build['image_' . $delta] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Result @number was deleted.', ['@number' => $delta + 1]),
          '#attributes' => ['class' => ['aie-image-to-image__gone']],
        ];
        continue;
      }
      $url = $this->runManager()->fileUrl($file);
      $alt = ($output['prompt'] ?? NULL) !== NULL
        ? (string) $this->t('Result of: @prompt', ['@prompt' => $output['prompt']])
        : (string) $this->t('Result from @file', ['@file' => $source ? $source->getFilename() : $file->getFilename()]);
      // The template escapes the alt text, so it gets the plain text.
      $alt = Html::decodeEntities($alt);
      if ($delta === 0 && $source_url) {
        $build['compare'] = ExplorerUi::compare($source_url, $url, [
          'alt' => $alt,
          'width' => (int) $item['width'] ?: NULL,
          'height' => (int) $item['height'] ?: NULL,
          'transparent' => !empty($item['transparent']),
        ]);
        $build['detail'] = $this->detailView($run, $item, $file, $source);
        continue;
      }
      $build['image_' . $delta] = ExplorerUi::image($url, $alt, [
        'width' => (int) $item['width'] ?: NULL,
        'height' => (int) $item['height'] ?: NULL,
        'filename' => $file->getFilename(),
        'title' => $title,
        'transparent' => !empty($item['transparent']),
        'details' => [
          (string) $this->t('Size') => $item['width'] ? $item['width'] . ' × ' . $item['height'] : '',
          (string) $this->t('Format') => $this->formatLabel((string) $item['mime']),
        ],
        'actions' => [
          'source' => $this->useAsSourceLink($this->getPluginId(), $run, $file),
        ],
      ]);
    }
    $labels = [
      'input_fidelity' => $this->t('keep details'),
      'background' => $this->t('background'),
      'output_format' => $this->t('format'),
      'scale' => $this->t('scale'),
      'creativity' => $this->t('creativity'),
      'prompt' => $this->t('prompt'),
    ];
    $skipped = array_map(fn ($key) => (string) ($labels[$key] ?? $key), (array) ($output['skipped'] ?? []));
    if ($skipped) {
      $build['skipped'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Not sent, because this model has no such setting: @settings.', ['@settings' => implode(', ', $skipped)]),
        '#attributes' => ['class' => ['aie-image-to-image__skipped']],
      ];
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $output = $run->getOutput();
    $source = $this->runFile($run, (int) ($output['source']['fid'] ?? $input['fid'] ?? 0));
    $source_name = $source ? $source->getFilename() : 'image.png';
    $code = (new CodeExample())
      ->use(ImageToImageInput::class)
      ->file(ImageFile::class, $source_name, $source ? (string) $source->getMimeType() : 'image/png', 'image');
    if (!empty($output['flattened'])) {
      $code->comment('The explorer flattened the transparency of this image onto white before sending it.');
    }
    $code->line('$input = new ImageToImageInput($image);');
    $mask = $this->runFile($run, (int) ($input['mask_fid'] ?? 0));
    if ($mask) {
      $code->blank()
        ->comment('Transparent pixels of the mask mark the area to change.')
        ->file(ImageFile::class, $mask->getFilename(), 'image/png', 'mask')
        ->line('$input->setMask($mask);');
    }
    if (($output['prompt'] ?? NULL) !== NULL) {
      $code->line('$input->setPrompt(@0);', (string) $output['prompt']);
    }
    $first = $this->resultFiles($run)[0][1] ?? NULL;
    $name = $first ? $first->getFilename() : 'result.png';
    $extension = pathinfo($name, PATHINFO_EXTENSION) ?: 'png';
    $base = preg_replace('/(-\d+)?\.' . preg_quote($extension, '/') . '$/', '', $name) . '-';
    return $code
      ->blank()
      ->provider($run->getProvider(), array_merge($this->runProviderConfiguration($run), (array) ($output['settings'] ?? [])))
      ->line('$output = $provider->imageToImage($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->line('foreach ($output->getNormalized() as $delta => $result) {')
      ->line('  $file = $result->getAsFileEntity(@0, @1 . $delta . @2);', 'public://ai-images/', $base, '.' . $extension)
      ->line('}')
      ->blank()
      ->comment('The response exactly as the provider sent it.')
      ->line('$raw = $output->getRawOutput();')
      ->render();
  }

  /**
   * Returns the task picked in the form.
   */
  private static function taskValue(FormStateInterface $form_state): string {
    $task = (string) $form_state->getValue('task');
    return isset(self::PROMPT_FIELDS[$task]) ? $task : 'edit';
  }

  /**
   * Returns the labels of the tasks.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   Labels keyed by task.
   */
  private function taskLabels(): array {
    return [
      'edit' => $this->t('Edit with a prompt'),
      'nobg' => $this->t('Remove background'),
      'fill' => $this->t('Fill an area'),
      'upscale' => $this->t('Upscale'),
    ];
  }

  /**
   * Returns the task choices as cards with an icon and a description.
   *
   * @return \Drupal\Core\Render\Markup[]
   *   Option labels keyed by task.
   */
  private function taskOptions(): array {
    $descriptions = [
      'edit' => $this->t('Change style, light or content'),
      'nobg' => $this->t('Cut out the subject'),
      'fill' => $this->t('Paint a mask and describe what goes there'),
      'upscale' => $this->t('More pixels and sharper detail'),
    ];
    $options = [];
    foreach ($this->taskLabels() as $task => $label) {
      $options[$task] = Markup::create(
        '<span class="aie-image-to-image__task-icon">' . ExplorerUi::icon(self::TASK_ICONS[$task]) . '</span>'
        . '<span class="aie-image-to-image__task-title">' . Html::escape((string) $label) . '</span>'
        . '<span class="aie-image-to-image__task-desc">' . Html::escape((string) $descriptions[$task]) . '</span>'
      );
    }
    return $options;
  }

  /**
   * Builds the section of a task, shown while the task is picked.
   */
  private function taskSection(string $task, TranslatableMarkup $title): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-image-to-image__section'],
        'data-aie-i2i-task' => $task,
      ],
      '#states' => ['visible' => [':input[name="task"]' => ['value' => $task]]],
      'title' => ExplorerUi::sectionTitle($title),
    ];
  }

  /**
   * Builds the wrapper of a setting the script hides when the model lacks it.
   */
  private function settingWrapper(string $key): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-image-to-image__setting'],
        'data-aie-i2i-setting' => $key,
      ],
    ];
  }

  /**
   * Builds a prompt textarea.
   */
  private function promptField(TranslatableMarkup $title, TranslatableMarkup $placeholder, string $value, int $rows): array {
    return [
      '#type' => 'textarea',
      '#title' => $title,
      '#placeholder' => $placeholder,
      '#default_value' => $value,
      '#rows' => $rows,
    ];
  }

  /**
   * Builds the mask card: preview, state and the buttons to paint or upload.
   */
  private function maskCard(): array {
    $paint_icon = ExplorerUi::icon(self::TASK_ICONS['fill'], 14);
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-image-to-image__mask'],
        'data-aie-i2i-mask' => '',
      ],
      'preview' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => '',
        '#attributes' => [
          'class' => ['aie-image-to-image__mask-preview'],
          'data-aie-i2i-mask-preview' => '',
          'hidden' => 'hidden',
        ],
      ],
      'meta' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-image-to-image__mask-meta']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'strong',
          '#value' => $this->t('Nothing painted yet'),
          '#attributes' => ['data-aie-i2i-mask-title' => ''],
        ],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $this->t('Paint over the part you want to change.'),
          '#attributes' => ['data-aie-i2i-mask-text' => ''],
        ],
        'actions' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['aie-image-to-image__mask-actions']],
          'paint' => [
            '#type' => 'html_tag',
            '#tag' => 'button',
            '#value' => Markup::create($paint_icon . '<span class="aie-btn__label" data-aie-i2i-paint-label>' . Html::escape((string) $this->t('Paint mask')) . '</span>'),
            '#attributes' => [
              'type' => 'button',
              'class' => ['aie-btn', 'aie-btn--sm'],
              'data-aie-i2i-paint' => '',
              'hidden' => 'hidden',
            ],
          ],
          'upload' => ExplorerUi::toggleButton($this->t('Upload a mask'), 'aie-i2i-mask-upload', 'upload'),
        ],
      ],
    ];
  }

  /**
   * Returns a stored mask as a data URL, so the editor can show it again.
   */
  private function maskDataUrl(int $fid): string {
    $file = $fid ? File::load($fid) : NULL;
    if (!$file instanceof FileInterface || !is_readable($file->getFileUri())) {
      return '';
    }
    return 'data:image/png;base64,' . base64_encode((string) file_get_contents($file->getFileUri()));
  }

  /**
   * Returns the mask to send: the painted one, saved, or an uploaded one.
   *
   * @return array
   *   The file or NULL, and "painted" or "upload".
   */
  private function maskFile(FormStateInterface $form_state): array {
    $binary = $form_state->getTemporaryValue('aie_i2i_mask');
    if (is_string($binary) && $binary !== '') {
      return [$this->runManager()->saveFile($binary, 'mask.png', 'image/png'), 'painted'];
    }
    $file = File::load((int) (((array) $form_state->getValue('mask'))['fid'] ?? 0));
    return $file instanceof FileInterface ? [$file, 'upload'] : [NULL, NULL];
  }

  /**
   * Returns the provider settings a task sets, from the form choices.
   *
   * @param string $task
   *   The task.
   * @param array $choices
   *   The fidelity, background, format, scale and creativity choices.
   *
   * @return array
   *   Choices keyed by provider setting.
   */
  private function taskSettings(string $task, array $choices): array {
    $all = [
      'input_fidelity' => $choices['fidelity'],
      'background' => $choices['background'],
      'output_format' => $choices['format'],
      'scale' => $choices['scale'],
      'creativity' => $choices['creativity'],
    ];
    return array_intersect_key($all, array_flip(self::TASK_SETTINGS[$task]));
  }

  /**
   * Turns task choices into the provider configuration the model has.
   *
   * @param array $schema
   *   The configuration the model offers.
   * @param array $settings
   *   Choices keyed by provider setting.
   *
   * @return array
   *   The configuration to set, and the settings the model does not have.
   */
  private function resolveSettings(array $schema, array $settings): array {
    $applied = [];
    $skipped = [];
    foreach ($settings as $key => $value) {
      $definition = $schema[$key] ?? NULL;
      if (!is_array($definition)) {
        $skipped[] = $key;
        continue;
      }
      $constraints = (array) ($definition['constraints'] ?? []);
      if ($key === 'creativity') {
        // The form uses 0 to 100; providers use their own range.
        $min = (float) ($constraints['min'] ?? 0);
        $max = (float) ($constraints['max'] ?? 1);
        $value = round($min + ($max - $min) * $value / 100, 2);
      }
      $candidates = self::SETTING_VALUES[$key][(string) $value] ?? [$value];
      if (isset($constraints['options']) && is_array($constraints['options'])) {
        $match = NULL;
        foreach ($candidates as $candidate) {
          foreach (ConstraintOptionsUtility::getAllowedValues($constraints['options'], $definition['type'] ?? NULL) as $option) {
            if ((string) $option === (string) $candidate) {
              $match = $option;
              break 2;
            }
          }
        }
        if ($match === NULL) {
          $skipped[] = $key;
          continue;
        }
        $value = $match;
      }
      else {
        $value = reset($candidates);
      }
      $applied[$key] = CastUtility::typeCast((string) ($definition['type'] ?? 'string'), $value);
    }
    return [$applied, $skipped];
  }

  /**
   * Returns the prompt a task sends.
   *
   * Removing the background always says what to do, so it also works with
   * models that only take a prompt.
   */
  private function promptText(string $task, string $prompt, string $background): string {
    if ($task !== 'nobg') {
      return $prompt;
    }
    $text = $prompt !== '' ? $prompt : 'Remove the background and keep only the main subject.';
    if (!preg_match('/[.!?]$/u', $text)) {
      $text .= '.';
    }
    return $text . ($background === 'white' ? ' Put the subject on a plain white background.' : ' Make the background transparent.');
  }

  /**
   * Returns the file name of a result.
   */
  private function resultFilename(FileInterface $source, string $task, array $applied, string $mime, int $delta): string {
    $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo($source->getFilename(), PATHINFO_FILENAME))), '-') ?: 'image';
    $suffix = match ($task) {
      'nobg' => 'cutout',
      'fill' => 'fill',
      'upscale' => isset($applied['scale']) ? $applied['scale'] . 'x' : 'upscaled',
      default => 'edit',
    };
    return $base . '-' . $suffix . ($delta ? '-' . ($delta + 1) : '') . '.' . (self::EXTENSIONS[$mime] ?? 'png');
  }

  /**
   * Returns the label of an image type, such as "PNG".
   */
  private function formatLabel(string $mime): string {
    $extension = self::EXTENSIONS[$mime] ?? (string) preg_replace('/^image\//', '', $mime);
    return $extension === 'jpg' ? 'JPEG' : ($extension === 'webp' ? 'WebP' : strtoupper($extension));
  }

  /**
   * Returns the results of a run with their files.
   *
   * @return array
   *   Pairs of the stored image and its file, or NULL when it is gone.
   */
  private function resultFiles(ExplorerRunInterface $run): array {
    $pairs = [];
    foreach ((array) ($run->getOutput()['images'] ?? []) as $item) {
      $item = (array) $item + ['width' => 0, 'height' => 0, 'mime' => 'image/png'];
      $pairs[] = [$item, $this->runFile($run, (int) ($item['fid'] ?? 0))];
    }
    return $pairs;
  }

  /**
   * Builds the same detail of the source and an upscaled result.
   *
   * Both show the middle of the image at the size of the result, so the
   * source is enlarged and the result is at its own pixels. Each opens full
   * size in the shared image viewer.
   */
  private function detailView(ExplorerRunInterface $run, array $item, FileInterface $file, FileInterface $source): array {
    $source_size = $run->getOutput()['source'] ?? [];
    $width = (int) $item['width'];
    if (($run->getInput()['task'] ?? '') !== 'upscale' || !$width || empty($source_size['width']) || $width <= (int) $source_size['width']) {
      return [];
    }
    $factor = round($width / (int) $source_size['width'], 1);
    $figure = fn (FileInterface $image, string $alt, TranslatableMarkup $caption, array $size, float $scale, ?bool $transparent) => [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-image-to-image__detail-item'],
        // The CSS shows the middle of the image at this scale.
        'style' => '--aie-i2i-scale: ' . $scale . ';',
      ],
      'image' => ExplorerUi::image($this->runManager()->fileUrl($image), $alt, [
        'filename' => $image->getFilename(),
        'uri' => $image->getFileUri(),
        'transparent' => $transparent,
        // Full size shows the whole image, so its file name.
        'title' => $image->getFilename(),
        'details' => [(string) $this->t('Size') => $size['width'] . ' × ' . $size['height']],
      ]),
      'caption' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $caption,
        '#attributes' => ['class' => ['aie-image-to-image__detail-caption']],
      ],
    ];
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-image-to-image__detail-wrap']],
      'title' => ExplorerUi::sectionTitle($this->t('Detail at 100%')),
      'figures' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-image-to-image__detail']],
        'source' => $figure($source, (string) $this->t('Middle of the source, enlarged @factor times', ['@factor' => $factor]), $this->t('Source, enlarged @factor×', ['@factor' => $factor]), $source_size, $factor, NULL),
        'result' => $figure($file, (string) $this->t('Middle of the upscaled result at its own pixels'), $this->t('Upscaled, actual pixels'), $item, 1, !empty($item['transparent'])),
      ],
    ];
  }

  /**
   * Returns the provider element value of the provider_id and model_id query.
   */
  private function queryProvider(): ?array {
    $query = $this->getRequest()->query;
    $provider_id = (string) $query->get('provider_id', '');
    $model_id = (string) $query->get('model_id', '');
    if ($provider_id === '' || $model_id === '') {
      return NULL;
    }
    return [
      'provider' => $provider_id,
      'model' => $model_id,
      'config' => [],
      'use_default' => FALSE,
    ];
  }

  /**
   * Whether an image has pixels that are not fully opaque.
   *
   * The image is first scaled down, so large images are quick to check.
   */
  private static function hasTransparency(string $binary): bool {
    // Formats without an alpha channel need no closer look.
    if (!ExplorerUi::hasAlpha($binary) || !function_exists('imagecreatefromstring')) {
      return FALSE;
    }
    $image = @imagecreatefromstring($binary);
    if (!$image) {
      return FALSE;
    }
    if (!imageistruecolor($image)) {
      if (imagecolortransparent($image) < 0) {
        return FALSE;
      }
      imagepalettetotruecolor($image);
    }
    $width = imagesx($image);
    $height = imagesy($image);
    $scale = min(1, 128 / max($width, $height));
    if ($scale < 1) {
      $small = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
      imagealphablending($small, FALSE);
      imagesavealpha($small, TRUE);
      imagecopyresampled($small, $image, 0, 0, 0, 0, imagesx($small), imagesy($small), $width, $height);
      $image = $small;
    }
    for ($y = 0; $y < imagesy($image); $y++) {
      for ($x = 0; $x < imagesx($image); $x++) {
        if ((imagecolorat($image, $x, $y) >> 24) & 0x7F) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Returns a copy of an image with its transparency flattened onto white.
   */
  private static function flatten(ImageFile $file): ImageFile {
    $image = imagecreatefromstring($file->getBinary());
    if (!$image) {
      return $file;
    }
    if (!imageistruecolor($image)) {
      imagepalettetotruecolor($image);
    }
    $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
    imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
    imagealphablending($flat, TRUE);
    imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
    ob_start();
    imagepng($flat);
    $binary = (string) ob_get_clean();
    return new ImageFile($binary, 'image/png', pathinfo($file->getFilename(), PATHINFO_FILENAME) . '.png');
  }

  /**
   * {@inheritdoc}
   */
  protected function supportsArchiveExport(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  protected function archiveFileKeys(): array {
    return ['fid' => 'image', 'mask_fid' => 'image'];
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    return self::importPlainValues($input, ['provider', 'hidden_fids']);
  }

  /**
   * {@inheritdoc}
   *
   * The painted mask is posted as a data URL in mask_data, worked out from
   * mask_fid, so it is cleared too. Otherwise a mask painted before the
   * import would stay on top of the imported one.
   */
  protected function importFormKeys(array $input): array {
    return [...parent::importFormKeys($input), 'mask_data'];
  }

}
