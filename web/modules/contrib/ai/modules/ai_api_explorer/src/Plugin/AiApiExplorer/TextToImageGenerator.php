<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\PrependCommand;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\Container;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\TextToImage\TextToImageInput;
use Drupal\ai\Utility\ConstraintOptionsUtility;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;
use Drupal\media\MediaTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Generates images from a prompt.
 */
#[AiApiExplorer(
  id: 'text_to_image_generator',
  title: new TranslatableMarkup('Text to Image Explorer'),
  description: new TranslatableMarkup('Generate images from a prompt, compare runs side by side and copy the PHP that makes the same call.'),
  operation_types: ['text_to_image'],
)]
final class TextToImageGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'text-to-image-results';

  /**
   * The ID of the wrapper of the last run hint, which AJAX responses replace.
   */
  private const LAST = 'text-to-image-last';

  /**
   * The ID of the image settings, which follow the selected model.
   */
  private const IMAGE = 'text-to-image-image';

  /**
   * Provider configuration keys that hold the size.
   */
  private const SIZE_KEYS = ['size'];

  /**
   * Provider configuration keys that hold the quality.
   */
  private const QUALITY_KEYS = ['quality'];

  /**
   * Provider configuration keys that hold the image format.
   */
  private const FORMAT_KEYS = ['output_format'];

  /**
   * Provider configuration keys that hold the number of images.
   */
  private const COUNT_KEYS = ['n'];

  /**
   * The most images one run asks for when the provider sets no limit.
   */
  private const MAX_COUNT = 10;

  /**
   * Image formats: file extension, MIME type and label, by format option.
   */
  private const FORMATS = [
    'png' => ['png', 'image/png', 'PNG'],
    'jpeg' => ['jpg', 'image/jpeg', 'JPEG'],
    'jpg' => ['jpg', 'image/jpeg', 'JPEG'],
    'webp' => ['webp', 'image/webp', 'WebP'],
    'gif' => ['gif', 'image/gif', 'GIF'],
    'avif' => ['avif', 'image/avif', 'AVIF'],
  ];

  /**
   * The options of each model, for this request.
   *
   * @var array
   */
  private static array $modelOptions = [];

  /**
   * The module handler.
   */
  protected ModuleHandlerInterface $moduleHandler;

  /**
   * The entity type manager, for media types.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->moduleHandler = $container->get('module_handler');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $query = $this->getRequest()->query;

    $form['setup']['prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Prompt'),
      '#placeholder' => $this->t('Describe the image: subject, style, lighting and composition.'),
      '#default_value' => $defaults['prompt'] ?? (string) $query->get('input', ''),
      '#rows' => 4,
      '#required' => TRUE,
      '#attributes' => ['data-aie-t2i-prompt' => ''],
    ];

    // Everything but the prompt, so phones can show it in a sheet.
    $form['setup']['settings'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-text-to-image__settings'],
        'data-aie-t2i-settings' => '',
        'aria-label' => (string) $this->t('Image settings'),
        'role' => 'group',
      ],
    ];
    $settings = &$form['setup']['settings'];
    $settings['provider_title'] = ExplorerUi::sectionTitle($this->t('Provider'));
    $settings['provider'] = $this->providerElement('text_to_image', $defaults['provider'] ?? NULL, [
      '#description' => $this->t('Sizes and options below follow what the model supports.'),
    ] + $this->ownedProviderSettings(
      array_merge(self::SIZE_KEYS, self::QUALITY_KEYS, self::FORMAT_KEYS, self::COUNT_KEYS),
      [['setup', 'settings', 'image']],
    ));

    // The sizes, quality, formats and number of images depend on the model,
    // so they are filled in when the form is processed, and replaced when
    // the model changes.
    $settings['image'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => self::IMAGE,
        'class' => ['aie-text-to-image__image'],
      ],
      '#process' => [
        [Container::class, 'processGroup'],
        [Container::class, 'processContainer'],
        [self::class, 'processImageSettings'],
      ],
      'title' => ExplorerUi::sectionTitle($this->t('Image')) + ['#weight' => 0],
      'size' => [
        '#type' => 'radios',
        '#title' => $this->t('Size'),
        '#options' => [],
        '#default_value' => $defaults['size'] ?? NULL,
        '#attributes' => ['class' => ['aie-text-to-image__sizes']],
        '#weight' => 1,
      ],
      'row' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-text-to-image__row']],
        '#weight' => 3,
        'count' => [
          '#type' => 'number',
          '#title' => $this->t('Images'),
          '#default_value' => $defaults['count'] ?? NULL,
          '#min' => 1,
          '#max' => self::MAX_COUNT,
          '#step' => 1,
          '#attributes' => [
            'class' => ['aie-text-to-image__count'],
            'data-aie-t2i-count' => '',
          ],
        ],
        'quality' => [
          '#type' => 'radios',
          '#title' => $this->t('Quality'),
          '#options' => [],
          '#default_value' => $defaults['quality'] ?? NULL,
          '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
        ],
      ],
      'format' => [
        '#type' => 'radios',
        '#title' => $this->t('Format'),
        '#options' => [],
        '#default_value' => $defaults['format'] ?? NULL,
        '#description' => $this->t('Files get the extension that matches the format.'),
        '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
        '#weight' => 4,
      ],
    ];
    unset($settings);
    $this->buildMediaSave($form);

    $runs = $this->runManager()->getRuns($this->getPluginId(), $form_state);
    $form['setup']['actions']['run'] = $this->runButton($this->t('Generate'), self::RESULTS, $this->t('Generating images'));
    $form['setup']['foot'] = $this->lastRunHint($runs);
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.text_to_image';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Generated images show up here, newest first.'));
    $form['results'] = $this->addResultsView($form['results'], $runs);
    return $form;
  }

  /**
   * Adds the hidden button that saves a result image as media.
   *
   * The "Save to media" button of each image fills in the image and the
   * media type and presses it.
   *
   * @param array $form
   *   The form.
   */
  private function buildMediaSave(array &$form): void {
    $form['setup']['media'] = [
      '#type' => 'container',
      '#attributes' => ['hidden' => 'hidden'],
      '#access' => (bool) $this->imageMediaTypes(),
      // After the Generate button, so Enter in a field does not press it.
      '#weight' => 1002,
      'media_fid' => [
        '#type' => 'hidden',
        '#attributes' => ['data-aie-t2i-media-fid' => ''],
      ],
      'media_type' => [
        '#type' => 'hidden',
        '#attributes' => ['data-aie-t2i-media-type' => ''],
      ],
      'media_save' => [
        '#type' => 'submit',
        '#value' => $this->t('Save to media'),
        '#name' => 'aie_t2i_media',
        '#limit_validation_errors' => [['media_fid'], ['media_type']],
        '#submit' => ['::submitForm'],
        '#ajax' => [
          'callback' => $this->getAjaxResponseId(),
          'wrapper' => self::RESULTS,
          'progress' => ['type' => 'none'],
        ],
        '#attributes' => ['data-aie-t2i-media-save' => ''],
      ],
    ];
  }

  /**
   * Says why images cannot be saved as media, if they cannot.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The reason, or NULL when they can.
   */
  private function mediaUnavailable(): ?TranslatableMarkup {
    if (!$this->moduleHandler->moduleExists('media')) {
      return $this->t('Enable the Media module to save images as media.');
    }
    if (!$this->imageMediaTypes(FALSE)) {
      return $this->t('Add an image media type to save images as media.');
    }
    if (!$this->imageMediaTypes()) {
      return $this->t('You may not create image media.');
    }
    return NULL;
  }

  /**
   * Returns the media types that hold images.
   *
   * @param bool $creatable
   *   Whether to return only the types the user may create media of.
   *
   * @return array
   *   Media type labels keyed by ID; empty without the Media module.
   */
  protected function imageMediaTypes(bool $creatable = TRUE): array {
    if (!$this->moduleHandler->moduleExists('media')) {
      return [];
    }
    $types = [];
    $access = $this->entityTypeManager->getAccessControlHandler('media');
    foreach ($this->entityTypeManager->getStorage('media_type')->loadMultiple() as $id => $type) {
      if ($type instanceof MediaTypeInterface && $type->getSource()->getPluginId() === 'image' && (!$creatable || $access->createAccess($id))) {
        $types[$id] = (string) $type->label();
      }
    }
    return $types;
  }

  /**
   * Builds the hint under the Generate button: how long the last run took.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface[] $runs
   *   The user's runs, newest first.
   *
   * @return array
   *   The render array: a wrapper that AJAX responses replace, empty before
   *   the first successful run.
   */
  private function lastRunHint(array $runs): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['id' => self::LAST],
      '#weight' => 1001,
    ];
    foreach ($runs as $run) {
      if ($run->getStatus() === ExplorerRunStatus::Success && $run->getDuration() !== NULL) {
        $build['hint'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('The last run took @time.', ['@time' => ExplorerUi::duration($run->getDuration())]),
          '#attributes' => [
            'class' => ['aie-text-to-image__hint', 'aie-text-to-image__last'],
            'data-aie-t2i-last' => '',
          ],
        ];
        break;
      }
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function getAjaxResponseId(): string {
    return static::class . '::ajaxResults';
  }

  /**
   * The AJAX callback of the explorer's buttons.
   *
   * Replaces the results and the last run hint under the Generate button,
   * which is outside the results.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   The commands.
   */
  public static function ajaxResults(array &$form, FormStateInterface $form_state): AjaxResponse {
    $results = $form_state->getFormObject()->ajaxResponse($form, $form_state);
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#' . self::RESULTS, $results));
    $response->addCommand(new ReplaceCommand('#' . self::LAST, $form['setup']['foot']));
    // Drupal adds the status messages to a render array response, not to an
    // AjaxResponse.
    $response->addCommand(new PrependCommand('#' . self::RESULTS, ['#type' => 'status_messages']));
    return $response;
  }

  /**
   * Adds the image count and the Runs and Grid view switch to the results.
   *
   * @param array $results
   *   The results region.
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface[] $runs
   *   The user's runs, newest first.
   *
   * @return array
   *   The results region.
   */
  private function addResultsView(array $results, array $runs): array {
    $images = 0;
    foreach ($runs as $run) {
      if ($run->getStatus() === ExplorerRunStatus::Success) {
        $images += count((array) ($run->getOutput()['images'] ?? []));
      }
    }
    if (!$images) {
      return $results;
    }
    $results['head']['count']['#value'] = $this->t('@runs · @images', [
      '@runs' => $this->formatPlural(count($runs), '1 run', '@count runs'),
      '@images' => $this->formatPlural($images, '1 image', '@count images'),
    ]);
    $view = ExplorerUi::viewSwitch('t2i-results', $this->t('View'), [
      'runs' => $this->t('Runs'),
      'grid' => $this->t('Grid'),
    ], ['remember' => 'storage']);
    $results['head']['actions'] = ['view' => $view] + ($results['head']['actions'] ?? []);
    return $results;
  }

  /**
   * Fills the image settings with what the selected model offers.
   *
   * @param array $element
   *   The image settings container.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The image settings container.
   */
  public static function processImageSettings(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    [$provider_id, $model_id] = self::selectedProviderModel($complete_form['setup']['settings']['provider'], $form_state);
    $options = self::modelOptions($provider_id, $model_id);
    $element['#attributes']['data-aie-t2i-model'] = $model_id;
    $input = $form_state->getUserInput();
    $input_changed = FALSE;

    // Size: shape tiles.
    $size = &$element['size'];
    if ($options['size_options'] === []) {
      $size['#access'] = FALSE;
    }
    else {
      // Every size the provider lists for the model is offered. A provider
      // can list a size the model refuses, as ai_provider_openai does with
      // 1792x1024 and 1024x1792 for GPT Image models, or the model can fit
      // it to one it makes: the run shows the error or the size that came
      // back.
      $allowed = $options['size_options'];
      foreach ($options['size_options'] as $option) {
        [$shape, $label, $dims] = self::sizeInfo($option);
        $size['#options'][$option] = Markup::create(
          '<span class="aie-text-to-image__shape aie-text-to-image__shape--' . $shape . '" aria-hidden="true"></span>'
          . '<span class="aie-text-to-image__size-label">' . Html::escape((string) $label) . '</span>'
          . '<span class="aie-text-to-image__size-dims">' . Html::escape((string) $dims) . '</span>'
        );
      }
      $size['#default_value'] = self::pick($allowed, $size['#default_value'], $options['size_default']);
      $input_changed = self::fixInput($input, 'size', $allowed, $size['#default_value']) || $input_changed;
    }

    // Number of images: a stepper within the provider's limits.
    $count = &$element['row']['count'];
    if ($options['count_key'] === NULL) {
      $count['#access'] = FALSE;
    }
    else {
      $count['#min'] = $options['count_min'];
      $count['#max'] = $options['count_max'];
      $default = is_numeric($count['#default_value']) ? (int) $count['#default_value'] : $options['count_default'];
      $count['#default_value'] = max($options['count_min'], min($options['count_max'], $default));
      if (isset($input['count']) && (!is_numeric($input['count']) || (int) $input['count'] < $options['count_min'] || (int) $input['count'] > $options['count_max'])) {
        $input['count'] = (string) $count['#default_value'];
        $input_changed = TRUE;
      }
    }

    unset($size, $count);

    // Quality and format: segmented controls.
    foreach (['quality' => ['row', 'quality'], 'format' => ['format']] as $key => $parents) {
      $field = NestedArray::getValue($element, $parents);
      if ($options[$key . '_options'] === []) {
        $field['#access'] = FALSE;
      }
      else {
        foreach ($options[$key . '_options'] as $option) {
          $field['#options'][$option] = $key === 'format' ? self::formatLabel($option) : self::qualityLabel($option);
        }
        $field['#default_value'] = self::pick($options[$key . '_options'], $field['#default_value'], $options[$key . '_default']);
        $input_changed = self::fixInput($input, $key, $options[$key . '_options'], $field['#default_value']) || $input_changed;
      }
      NestedArray::setValue($element, $parents, $field);
    }

    if ($input_changed) {
      $form_state->setUserInput($input);
    }
    if (!$options['size_options'] && !$options['quality_options'] && !$options['format_options'] && $options['count_key'] === NULL) {
      $element['title']['#access'] = FALSE;
      $element['none'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $model_id === ''
          ? new TranslatableMarkup('Pick a model to see its image settings.')
          : new TranslatableMarkup('This model has no image settings to choose from.'),
        '#attributes' => ['class' => ['aie-text-to-image__hint']],
      ];
    }
    return $element;
  }

  /**
   * Replaces a submitted value the model does not offer with the default.
   *
   * A value can be left over from the model picked before, so the fields
   * that are replaced on a model change show the default instead of nothing.
   *
   * @param array $input
   *   The user input.
   * @param string $key
   *   The input key.
   * @param array $allowed
   *   The values the model offers.
   * @param mixed $default
   *   The default value.
   *
   * @return bool
   *   Whether the input changed.
   */
  private static function fixInput(array &$input, string $key, array $allowed, mixed $default): bool {
    if (isset($input[$key]) && !in_array($input[$key], $allowed, TRUE) && $default !== NULL) {
      $input[$key] = $default;
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Returns the first candidate that is allowed, or the first allowed value.
   *
   * @param array $allowed
   *   The allowed values.
   * @param mixed ...$candidates
   *   The candidates, best first.
   *
   * @return string|null
   *   The value, or NULL when nothing is allowed.
   */
  private static function pick(array $allowed, mixed ...$candidates): ?string {
    foreach ($candidates as $candidate) {
      if (is_string($candidate) && in_array($candidate, $allowed, TRUE)) {
        return $candidate;
      }
    }
    return isset($allowed[0]) ? (string) $allowed[0] : NULL;
  }

  /**
   * Returns the provider manager, for the static form callbacks.
   */
  private static function providerManager(): AiProviderPluginManager {
    return \Drupal::service('ai.provider');
  }

  /**
   * Returns the image settings a model offers.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return array
   *   With the keys size_key, size_options and size_default, the same three
   *   for quality and format, count_key, count_min, count_max and
   *   count_default.
   */
  private static function modelOptions(string $provider_id, string $model_id): array {
    $key = $provider_id . '__' . $model_id;
    if (isset(self::$modelOptions[$key])) {
      return self::$modelOptions[$key];
    }
    $schema = [];
    if ($provider_id !== '' && $model_id !== '') {
      try {
        $schema = self::providerManager()->createInstance($provider_id)->getAvailableConfiguration('text_to_image', $model_id);
      }
      catch (\Throwable) {
        // The run reports a broken provider; the form only loses its options.
      }
    }
    $options = [];
    foreach (['size' => self::SIZE_KEYS, 'quality' => self::QUALITY_KEYS, 'format' => self::FORMAT_KEYS] as $name => $keys) {
      $schema_key = self::schemaKey($schema, $keys);
      $options[$name . '_key'] = $schema_key;
      $options[$name . '_options'] = $schema_key ? array_map('strval', ConstraintOptionsUtility::getAllowedValues($schema[$schema_key]['constraints']['options'], $schema[$schema_key]['type'] ?? NULL)) : [];
      $options[$name . '_default'] = $schema_key ? (string) ($schema[$schema_key]['default'] ?? '') : '';
    }

    $count_key = NULL;
    foreach (self::COUNT_KEYS as $candidate) {
      if (isset($schema[$candidate]) && is_array($schema[$candidate])) {
        $count_key = $candidate;
        break;
      }
    }
    $constraints = $count_key ? (array) ($schema[$count_key]['constraints'] ?? []) : [];
    $options['count_key'] = $count_key;
    $options['count_min'] = max(1, (int) ($constraints['min'] ?? 1));
    $options['count_max'] = max($options['count_min'], (int) ($constraints['max'] ?? self::MAX_COUNT));
    $options['count_default'] = $count_key ? max($options['count_min'], (int) ($schema[$count_key]['default'] ?? 1)) : 1;
    return self::$modelOptions[$key] = $options;
  }

  /**
   * Returns the first of the keys that a schema has as a list of options.
   *
   * @param array $schema
   *   The configuration schema of a model.
   * @param string[] $keys
   *   The keys to look for.
   *
   * @return string|null
   *   The key, or NULL.
   */
  private static function schemaKey(array $schema, array $keys): ?string {
    foreach ($keys as $key) {
      if (!empty($schema[$key]['constraints']['options']) && is_array($schema[$key]['constraints']['options'])) {
        return $key;
      }
    }
    return NULL;
  }

  /**
   * Describes a size option.
   *
   * @param string $size
   *   The size option, such as "1024x1536", "16:9" or "auto".
   *
   * @return array
   *   The shape (auto, square, portrait, landscape, tall or wide), the label
   *   and the dimensions for people.
   */
  private static function sizeInfo(string $size): array {
    if (strtolower($size) === 'auto') {
      return ['auto', new TranslatableMarkup('Auto'), new TranslatableMarkup('Model picks')];
    }
    if (preg_match('/^(\d+)\s*[x×*]\s*(\d+)$/iu', $size, $match)) {
      $dims = $match[1] . '×' . $match[2];
    }
    elseif (preg_match('/^(\d+)\s*:\s*(\d+)$/', $size, $match)) {
      $dims = $match[1] . ':' . $match[2];
    }
    else {
      return ['square', $size, ''];
    }
    $ratio = max(1, (int) $match[1]) / max(1, (int) $match[2]);
    if (abs($ratio - 1) < 0.05) {
      return ['square', new TranslatableMarkup('Square'), $dims];
    }
    if ($ratio < 1) {
      return 1 / $ratio >= 1.6
        ? ['tall', new TranslatableMarkup('Tall'), $dims]
        : ['portrait', new TranslatableMarkup('Portrait'), $dims];
    }
    return $ratio >= 1.6
      ? ['wide', new TranslatableMarkup('Wide'), $dims]
      : ['landscape', new TranslatableMarkup('Landscape'), $dims];
  }

  /**
   * Returns a size option for a chip, such as "1024×1536" or "Auto".
   */
  private static function sizeChip(string $size): string {
    [$shape, $label, $dims] = self::sizeInfo($size);
    return $shape === 'auto' || $dims === '' ? (string) $label : (string) $dims;
  }

  /**
   * Returns the label of a quality, such as "Low" or "HD".
   */
  private static function qualityLabel(string $quality): string {
    return strlen($quality) <= 2 ? strtoupper($quality) : ucfirst($quality);
  }

  /**
   * Returns the label of a format, such as "JPEG".
   */
  private static function formatLabel(string $format): string {
    return self::FORMATS[strtolower($format)][2] ?? strtoupper($format);
  }

  /**
   * Returns the file extension and MIME type of a generated image.
   *
   * The image data decides: providers do not always name the format they
   * return, and a requested format may not be what comes back.
   *
   * @param \Drupal\ai\OperationType\GenericType\ImageFile $image
   *   The image.
   *
   * @return string[]
   *   The extension and the MIME type.
   */
  private static function imageType(ImageFile $image): array {
    $info = @getimagesizefromstring($image->getBinary());
    $candidates = [
      is_array($info) ? (string) ($info['mime'] ?? '') : '',
      strtolower(strtok($image->getMimeType(), ';') ?: ''),
    ];
    foreach ($candidates as $mime) {
      foreach (self::FORMATS as [$extension, $type]) {
        if ($mime === $type) {
          return [$extension, $type];
        }
      }
    }
    $extension = strtolower(pathinfo($image->getFilename(), PATHINFO_EXTENSION));
    if (isset(self::FORMATS[$extension])) {
      return [self::FORMATS[$extension][0], self::FORMATS[$extension][1]];
    }
    return ['png', 'image/png'];
  }

  /**
   * Returns the file name of a generated image, from the prompt.
   *
   * @param string $prompt
   *   The prompt.
   * @param int $delta
   *   The position of the image in the run.
   * @param int $count
   *   How many images the run made.
   * @param string $extension
   *   The file extension of the real format.
   *
   * @return string
   *   For example "watercolor-lighthouse-2.png".
   */
  private static function fileName(string $prompt, int $delta, int $count, string $extension): string {
    $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($prompt)), '-');
    $slug = substr($slug, 0, 40);
    $slug = str_contains($slug, '-') && strlen($slug) === 40 ? substr($slug, 0, (int) strrpos($slug, '-')) : $slug;
    return ($slug !== '' ? $slug : 'image') . ($count > 1 ? '-' . ($delta + 1) : '') . '.' . $extension;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (($form_state->getTriggeringElement()['#name'] ?? '') === 'aie_t2i_media') {
      $this->saveRunImageAsMedia($form_state);
      return;
    }
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    $prompt = (string) $form_state->getValue('prompt');
    $provider_value = (array) $form_state->getValue('provider');
    $settings = [
      'size' => (string) ($form_state->getValue('size') ?? ''),
      'quality' => (string) ($form_state->getValue('quality') ?? ''),
      'format' => (string) ($form_state->getValue('format') ?? ''),
      'count' => (int) ($form_state->getValue('count') ?: 1),
    ];

    $this->executeRun($form_state, [
      'label' => $prompt,
      'input' => [
        'prompt' => $prompt,
        'provider' => $provider_value,
      ] + $settings,
    ], function (ExplorerRunInterface $run) use ($prompt, $provider_value, $settings): array {
      [$provider_id, $model_id, $config] = $this->resolveProviderValue($provider_value, 'text_to_image');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $config = self::imageConfiguration($config, self::modelOptions($provider_id, $model_id), $settings);
      $provider = $this->providerManager->createInstance($provider_id);
      if ($config) {
        $provider->setConfiguration($config);
      }
      $output = $provider->textToImage(new TextToImageInput($prompt), $model_id, ['ai_api_explorer']);
      $images = array_values(array_filter($output->getNormalized(), fn ($image): bool => $image instanceof ImageFile && $image->getBinary() !== ''));
      if (!$images) {
        // The run card shows this message to the user, so it is translated.
        $message = (string) $this->t('The provider returned no images.');
        throw new \RuntimeException($message);
      }
      $items = [];
      $files = [];
      foreach ($images as $delta => $image) {
        [$extension, $mime] = self::imageType($image);
        $filename = self::fileName($prompt, $delta, count($images), $extension);
        $file = $this->runManager()->saveFile($image->getBinary(), $filename, $mime);
        $dimensions = @getimagesizefromstring($image->getBinary()) ?: [0, 0];
        $item = [
          'fid' => (int) $file->id(),
          'mime' => $mime,
          'width' => (int) $dimensions[0],
          'height' => (int) $dimensions[1],
          'bytes' => strlen($image->getBinary()),
        ];
        $files[] = $file;
        $items[] = $item;
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => ['images' => $items, 'config' => $config],
        'files' => $files,
      ];
    });
  }

  /**
   * Returns the provider configuration with the picked image settings.
   *
   * @param array $config
   *   The configuration from the provider element.
   * @param array $options
   *   The options of the model, from modelOptions().
   * @param array $settings
   *   The picked size, quality, format and count.
   *
   * @return array
   *   The configuration.
   */
  private static function imageConfiguration(array $config, array $options, array $settings): array {
    $config = array_diff_key($config, array_flip(array_merge(self::SIZE_KEYS, self::QUALITY_KEYS, self::FORMAT_KEYS, self::COUNT_KEYS)));
    $allowed = [
      'size' => $options['size_options'],
      'quality' => $options['quality_options'],
      'format' => $options['format_options'],
    ];
    foreach ($allowed as $name => $values) {
      if ($options[$name . '_key'] && in_array($settings[$name], $values, TRUE)) {
        $config[$options[$name . '_key']] = $settings[$name];
      }
    }
    if ($options['count_key']) {
      $config[$options['count_key']] = max($options['count_min'], min($options['count_max'], (int) $settings['count']));
    }
    return $config;
  }

  /**
   * Saves an image of one of the user's runs as media.
   *
   * The submit handler of the "Save to media" button of an image. The media
   * ID, or the error, is kept with the image in the run.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  private function saveRunImageAsMedia(FormStateInterface $form_state): void {
    $form_state->setRebuild();
    $fid = (int) $form_state->getValue('media_fid');
    $types = $this->imageMediaTypes();
    $media_type = (string) $form_state->getValue('media_type');
    $media_type = isset($types[$media_type]) ? $media_type : (string) array_key_first($types);
    if (!$fid || $media_type === '') {
      return;
    }
    // Only images of the user's own runs of this explorer.
    foreach ($this->runManager()->getRuns($this->getPluginId(), $form_state) as $run) {
      $output = $run->getOutput();
      foreach ((array) ($output['images'] ?? []) as $delta => $item) {
        if ((int) ($item['fid'] ?? 0) !== $fid) {
          continue;
        }
        $files = array_filter($run->getFiles(), fn (FileInterface $candidate): bool => (int) $candidate->id() === $fid);
        $file = reset($files);
        if (!$file || !empty($item['media'])) {
          return;
        }
        unset($item['media_error']);
        $output['images'][$delta] = $this->saveMedia($file, $media_type, (string) ($item['mime'] ?? $file->getMimeType())) + $item;
        $run->set('output', $output);
        // Runs kept while history is off are updated in the form state.
        if (!$run->isNew()) {
          $run->save();
        }
        return;
      }
    }
  }

  /**
   * Saves an image file as media.
   *
   * @param \Drupal\file\FileInterface $file
   *   The image file of the run.
   * @param string $media_type
   *   The media type ID.
   * @param string $mime
   *   The MIME type of the real format.
   *
   * @return array
   *   The media ID and type, or the error.
   */
  private function saveMedia(FileInterface $file, string $media_type, string $mime): array {
    // Run files can be in temporary storage and gone by now.
    $data = @file_get_contents($file->getFileUri());
    if ($data === FALSE || $data === '') {
      return ['media_error' => (string) $this->t('The image file of this run is gone.')];
    }
    try {
      $image = new ImageFile($data, $mime, $file->getFilename());
      $media = $image->getAsMediaEntity($media_type, '', $file->getFilename());
      return ['media' => (int) $media->id(), 'media_type' => $media_type];
    }
    catch (\Throwable $exception) {
      return ['media_error' => $exception->getMessage() ?: get_class($exception)];
    }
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
  protected function runMeta(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $images = (array) ($run->getOutput()['images'] ?? []);
    $meta = [];
    if ($model = $this->modelLabel($run->getProvider(), $run->getModel())) {
      $meta[] = $model;
    }
    // The size that came back, which can differ from the asked size.
    if (!empty($images[0]['width']) && !empty($images[0]['height'])) {
      $meta[] = $images[0]['width'] . '×' . $images[0]['height'];
    }
    elseif (($input['size'] ?? '') !== '') {
      $meta[] = self::sizeChip((string) $input['size']);
    }
    if (($input['quality'] ?? '') !== '') {
      $meta[] = self::qualityLabel((string) $input['quality']);
    }
    // The format that came back, which can differ from the asked format.
    $format = NULL;
    foreach (self::FORMATS as [, $mime, $label]) {
      if ($mime === ($images[0]['mime'] ?? NULL)) {
        $format = $label;
        break;
      }
    }
    if ($format === NULL && ($input['format'] ?? '') !== '') {
      $format = self::formatLabel((string) $input['format']);
    }
    if ($format !== NULL) {
      $meta[] = $format;
    }
    $count = $images ? count($images) : (int) ($input['count'] ?? 1);
    $meta[] = (string) $this->formatPlural($count, '1 image', '@count images');
    if ($run->getDuration() !== NULL) {
      $meta[] = ExplorerUi::duration($run->getDuration());
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $files = [];
    foreach ($run->getFiles() as $file) {
      $files[(int) $file->id()] = $file;
    }
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-text-to-image__shots']],
    ];
    $prompt = (string) ($run->getInput()['prompt'] ?? $run->label());
    $images = (array) ($run->getOutput()['images'] ?? []);
    if ($note = $this->fitNote((string) ($run->getInput()['size'] ?? ''), (array) ($images[0] ?? []))) {
      $build['fit'] = $note;
    }
    foreach ($images as $delta => $item) {
      $item = (array) $item;
      $file = $files[(int) ($item['fid'] ?? 0)] ?? NULL;
      if (!$file) {
        $build['image_' . $delta] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Image @number was deleted.', ['@number' => $delta + 1]),
          '#attributes' => ['class' => ['aie-text-to-image__gone']],
        ];
        continue;
      }
      $copy = ExplorerUi::copyButton($this->t('Copy prompt'), NULL, $prompt, FALSE);
      $copy['#attributes']['data-aie-copied'] = (string) $this->t('Prompt copied');
      $build['image_' . $delta] = ExplorerUi::image($this->runManager()->fileUrl($file), $prompt, [
        'width' => (int) ($item['width'] ?? 0) ?: NULL,
        'height' => (int) ($item['height'] ?? 0) ?: NULL,
        'filename' => $file->getFilename(),
        'uri' => $file->getFileUri(),
        'title' => $prompt,
        'title_label' => $this->t('Prompt'),
        'title_actions' => ['copy' => $copy],
        'details' => $this->imageDetails($run, $item, $file),
        'actions' => $this->imageActions($run, $item, $file),
      ]);
    }
    return $build;
  }

  /**
   * Says when a model made another shape than the one asked for.
   *
   * A provider can list a size the model does not make, and the model may
   * fit it to one it can make. Only the image that came back tells.
   *
   * @param string $size
   *   The asked size, such as "1792x1024".
   * @param array $item
   *   The first image, from the run output.
   *
   * @return array|null
   *   The note, or NULL when the shape is what was asked or unknown.
   */
  private function fitNote(string $size, array $item): ?array {
    $width = (int) ($item['width'] ?? 0);
    $height = (int) ($item['height'] ?? 0);
    if (!$width || !$height || !preg_match('/^(\d+)\s*[x×*]\s*(\d+)$/iu', $size, $match) || !(int) $match[2]) {
      return NULL;
    }
    if (abs(((int) $match[1] / (int) $match[2]) - ($width / $height)) < 0.02) {
      return NULL;
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => Markup::create(ExplorerUi::icon('info', 13) . Html::escape((string) $this->t('Asked for @asked; the model made @made.', [
        '@asked' => self::sizeChip($size),
        '@made' => $width . '×' . $height,
      ]))),
      '#attributes' => ['class' => ['aie-text-to-image__hint', 'aie-text-to-image__fit']],
    ];
  }

  /**
   * Returns the facts shown next to a full size image.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   * @param array $item
   *   The image, from the run output.
   * @param \Drupal\file\FileInterface $file
   *   The image file.
   *
   * @return array
   *   Values keyed by label.
   */
  private function imageDetails(ExplorerRunInterface $run, array $item, FileInterface $file): array {
    $input = $run->getInput();
    $details = [
      (string) $this->t('Model') => $run->getModel(),
      (string) $this->t('Size') => !empty($item['width']) ? $item['width'] . ' × ' . $item['height'] : '',
      (string) $this->t('Quality') => ($input['quality'] ?? '') !== '' ? self::qualityLabel((string) $input['quality']) : '',
      (string) $this->t('Format') => self::formatLabel((string) pathinfo($file->getFilename(), PATHINFO_EXTENSION)),
      (string) $this->t('File size') => (string) ByteSizeMarkup::create((int) ($item['bytes'] ?? $file->getSize())),
      (string) $this->t('Generated') => $this->formatRunTime($run),
      (string) $this->t('Took') => ExplorerUi::duration($run->getDuration()),
    ];
    return array_filter($details, fn ($value): bool => $value !== '');
  }

  /**
   * Returns the actions shown next to a full size image.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   * @param array $item
   *   The image, from the run output.
   * @param \Drupal\file\FileInterface $file
   *   The image file.
   *
   * @return array
   *   Render arrays.
   */
  private function imageActions(ExplorerRunInterface $run, array $item, FileInterface $file): array {
    $actions = [];
    $actions['source'] = $this->useAsSourceLink('image_to_image_generator', $run, $file);
    $actions += $this->mediaActions($item, $file);
    if (!$run->isNew()) {
      $actions['settings'] = ExplorerUi::linkButton($this->t('Use these settings'), Url::fromRoute('<current>', [], ['query' => ['run' => $run->uuid()]])->toString(), 'retry', ['aie-btn--ghost']);
    }
    return array_filter($actions);
  }

  /**
   * Returns the media actions of an image: save it, or open the media.
   *
   * @param array $item
   *   The image, from the run output.
   * @param \Drupal\file\FileInterface $file
   *   The image file.
   *
   * @return array
   *   Render arrays.
   */
  private function mediaActions(array $item, FileInterface $file): array {
    $media_on = $this->moduleHandler->moduleExists('media');
    if (!empty($item['media']) && $media_on) {
      $link = ExplorerUi::linkButton($this->t('Open the media'), Url::fromRoute('entity.media.edit_form', ['media' => $item['media']])->toString(), 'image');
      $link['#attributes']['data-aie-t2i-media-saved'] = $file->id();
      return ['media' => $link];
    }
    $button = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => Markup::create(ExplorerUi::icon('image', 14) . '<span class="aie-btn__label">' . Html::escape((string) $this->t('Save to media')) . '</span>'),
      '#attributes' => [
        'type' => 'button',
        'class' => ['aie-btn'],
      ],
    ];
    $actions = [];
    if ($reason = $this->mediaUnavailable()) {
      $button['#attributes']['disabled'] = 'disabled';
      $button['#attributes']['aria-describedby'] = 'aie-t2i-media-' . $file->id();
      $actions['media'] = $button;
      $actions['media_hint'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $reason,
        '#attributes' => [
          'id' => 'aie-t2i-media-' . $file->id(),
          'class' => ['aie-text-to-image__hint'],
        ],
      ];
      return $actions;
    }
    // The button presses the hidden form button; without the script it
    // would do nothing, so it shows once the script runs.
    $button['#attributes']['data-aie-t2i-media'] = $file->id();
    $button['#attributes']['hidden'] = 'hidden';
    $types = $this->imageMediaTypes();
    if (count($types) > 1) {
      $options = '';
      foreach ($types as $id => $label) {
        $options .= '<option value="' . Html::escape((string) $id) . '">' . Html::escape($label) . '</option>';
      }
      $actions['media_type'] = [
        '#type' => 'html_tag',
        '#tag' => 'select',
        '#value' => Markup::create($options),
        '#attributes' => [
          'class' => ['form-select', 'aie-text-to-image__media-type'],
          'aria-label' => (string) $this->t('Media type'),
          'data-aie-t2i-media-type-for' => $file->id(),
          'hidden' => 'hidden',
        ],
      ];
    }
    $actions['media'] = $button;
    if (!empty($item['media_error'])) {
      $actions['media_error'] = [
        '#type' => 'container',
        // text_to_image.js opens the preview again when it finds this.
        '#attributes' => ['data-aie-t2i-media-failed' => $file->id()],
        'notice' => ExplorerUi::notice($this->t('Saving as media failed'), (string) $item['media_error'], 'error'),
      ];
    }
    return $actions;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $output = $run->getOutput();
    $config = is_array($output['config'] ?? NULL) ? $output['config'] : $this->runProviderConfiguration($run);
    $files = $run->getFiles();
    $first = reset($files);
    $extension = $first ? strtolower(pathinfo($first->getFilename(), PATHINFO_EXTENSION)) : 'png';
    $code = (new CodeExample())
      ->use(TextToImageInput::class)
      ->provider($run->getProvider(), $config)
      ->blank()
      ->line('$input = new TextToImageInput(@0);', (string) ($input['prompt'] ?? $run->label()))
      ->line('$output = $provider->textToImage($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Each item is a \Drupal\ai\OperationType\GenericType\ImageFile.')
      ->line('foreach ($output->getNormalized() as $i => $image) {');
    // The media type of an image saved from the results.
    $media_types = array_filter(array_column((array) ($output['images'] ?? []), 'media_type'));
    $media_type = (string) reset($media_types);
    if ($media_type !== '') {
      $code->line("  \$media = \$image->getAsMediaEntity(@0, '', 'image-' . \$i . @1);", $media_type, '.' . $extension);
    }
    else {
      $code
        ->line("  // Or \$image->getAsMediaEntity('image') when Media is enabled.")
        ->line("  \$file = \$image->getAsFileEntity(@0, 'image-' . \$i . @1);", 'public://ai-images/', '.' . $extension);
    }
    return $code
      ->line('}')
      ->blank()
      ->comment('The response exactly as the provider sent it.')
      ->line('$raw = $output->getRawOutput();')
      ->render();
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
    return [];
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    return self::importPlainValues($input, ['provider']);
  }

}
