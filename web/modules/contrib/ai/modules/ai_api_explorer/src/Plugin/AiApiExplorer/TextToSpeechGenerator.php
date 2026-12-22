<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CommandInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\Container;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\GenericType\AudioFile;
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
 * Turns text into speech, with up to three voices per run.
 */
#[AiApiExplorer(
  id: 'text_to_speech_generator',
  title: new TranslatableMarkup('Text to Speech Explorer'),
  description: new TranslatableMarkup('Turn text into speech, compare voices side by side and copy the PHP that makes the same call.'),
  operation_types: ['text_to_speech'],
)]
final class TextToSpeechGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'text-to-speech-results';

  /**
   * The ID of the voice section, which follows the selected model.
   */
  private const VOICES = 'text-to-speech-voices';

  /**
   * The ID of the format field, which follows the selected model.
   */
  private const FORMAT = 'text-to-speech-format';

  /**
   * How many voices one run compares.
   */
  private const MAX_VOICES = 3;

  /**
   * The private temp store collection of the voice samples.
   */
  private const SAMPLES = 'ai_api_explorer.text_to_speech_samples';

  /**
   * Provider configuration keys that hold the voice.
   */
  private const VOICE_KEYS = ['voice', 'voice_id'];

  /**
   * Provider configuration keys that hold the audio format.
   */
  private const FORMAT_KEYS = ['response_format', 'output_format', 'format'];

  /**
   * Audio formats: file extension, MIME type and label.
   *
   * OpenAI's opus comes in an Ogg container, so it plays as audio/ogg.
   */
  private const FORMATS = [
    'mp3' => ['mp3', 'audio/mpeg', 'MP3'],
    'opus' => ['opus', 'audio/ogg', 'Opus'],
    'ogg' => ['ogg', 'audio/ogg', 'Ogg'],
    'aac' => ['aac', 'audio/aac', 'AAC'],
    'flac' => ['flac', 'audio/flac', 'FLAC'],
    'wav' => ['wav', 'audio/wav', 'WAV'],
    'pcm' => ['pcm', 'audio/pcm', 'PCM'],
  ];

  /**
   * The only voices some models speak, by model ID pattern.
   *
   * Providers can list voices per model in getModelSettings(), but the
   * OpenAI provider lists one set for all its speech models, and tts-1 and
   * tts-1-hd reject the voices added for newer models, such as ballad and
   * verse. Remove this once it lists them per model.
   */
  private const MODEL_VOICES = [
    '/^tts-1(-hd)?(-\d+)?$/' => ['alloy', 'ash', 'coral', 'echo', 'fable', 'nova', 'onyx', 'sage', 'shimmer'],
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

    $form['setup']['text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Text'),
      '#placeholder' => $this->t('Type or paste the text to speak.'),
      '#default_value' => $defaults['text'] ?? (string) $query->get('input', ''),
      '#rows' => 5,
      '#required' => TRUE,
    ];
    $form['setup']['text_count'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => '',
      '#attributes' => [
        'class' => ['aie-text-to-speech__count'],
        'data-aie-tts-count' => '',
        'hidden' => TRUE,
      ],
    ];

    // The voices and formats depend on the model, so they are filled in when
    // the form is processed, and replaced when the model changes.
    $form['setup']['voice_settings'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => self::VOICES,
        'class' => ['aie-text-to-speech__voice-section'],
      ],
      '#process' => [
        [Container::class, 'processGroup'],
        [Container::class, 'processContainer'],
        [self::class, 'processVoices'],
      ],
      'head' => ExplorerUi::sectionTitle($this->t('Voice'), [
        'compare' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Compare voices'),
          '#default_value' => !empty($defaults['compare']),
          '#attributes' => ['data-aie-tts-compare' => ''],
        ],
      ], ['class' => ['aie-text-to-speech__head']]),
      'voices' => [
        '#type' => 'checkboxes',
        '#title' => $this->t('Voices'),
        '#title_display' => 'invisible',
        '#options' => [],
        '#default_value' => $defaults['voices'] ?? [],
        '#attributes' => ['class' => ['aie-chips']],
        '#element_validate' => [[self::class, 'validateVoices']],
      ],
    ];

    $form['setup']['output'] = ExplorerUi::sectionTitle($this->t('Output'));
    // The voices and formats are shown as chips and a segmented control,
    // and follow the model.
    $form['setup']['provider'] = $this->providerElement('text_to_speech', $defaults['provider'] ?? NULL, $this->ownedProviderSettings(
      array_merge(self::VOICE_KEYS, self::FORMAT_KEYS),
      [['setup', 'voice_settings'], ['setup', 'format_settings']],
    ));
    $form['setup']['format_settings'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => self::FORMAT,
        'class' => ['aie-text-to-speech__format'],
      ],
      '#process' => [
        [Container::class, 'processGroup'],
        [Container::class, 'processContainer'],
        [self::class, 'processFormat'],
      ],
      'format' => [
        '#type' => 'radios',
        '#title' => $this->t('Format'),
        '#options' => [],
        '#default_value' => $defaults['format'] ?? NULL,
        '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
      ],
    ];

    $this->buildMediaSettings($form, $defaults);

    $form['setup']['actions']['run'] = $this->runButton($this->t('Generate speech'), self::RESULTS, $this->t('Generating speech'));
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.text_to_speech';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Generated speech shows up here, newest first.'));
    return $form;
  }

  /**
   * Adds the "Save to media library" settings.
   *
   * @param array $form
   *   The form.
   * @param array $defaults
   *   The input of the run being edited.
   */
  protected function buildMediaSettings(array &$form, array $defaults): void {
    $types = $this->audioMediaTypes();
    $form['setup']['after'] = ExplorerUi::sectionTitle($this->t('After generating'));
    if (!$this->moduleHandler->moduleExists('media')) {
      $description = $this->t('Turn on the Media module to save the audio as media.');
    }
    elseif (!$types) {
      $description = $this->t('Add a media type for audio files to save the audio as media.');
    }
    elseif (count($types) === 1) {
      $description = $this->t('Each version becomes @type media.', ['@type' => reset($types)]);
    }
    else {
      $description = $this->t('Each version becomes media of the type you choose.');
    }
    $form['setup']['save_media'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Save to media library'),
      '#description' => $description,
      '#default_value' => $types && !empty($defaults['media_type']),
      '#disabled' => !$types,
    ];
    if (count($types) > 1) {
      $form['setup']['media_type'] = [
        '#type' => 'select',
        '#title' => $this->t('Media type'),
        '#options' => $types,
        '#default_value' => isset($types[$defaults['media_type'] ?? '']) ? $defaults['media_type'] : array_key_first($types),
        '#states' => [
          'visible' => [':input[name="save_media"]' => ['checked' => TRUE]],
        ],
      ];
    }
  }

  /**
   * Returns the media types that hold audio files, by label.
   *
   * @return array
   *   Media type labels keyed by ID; empty without the Media module.
   */
  protected function audioMediaTypes(): array {
    if (!$this->moduleHandler->moduleExists('media')) {
      return [];
    }
    $types = [];
    foreach ($this->entityTypeManager->getStorage('media_type')->loadMultiple() as $id => $type) {
      if ($type instanceof MediaTypeInterface && $type->getSource()->getPluginId() === 'audio_file') {
        $types[$id] = (string) $type->label();
      }
    }
    return $types;
  }

  /**
   * Fills the voice section with the voices of the selected model.
   *
   * @param array $element
   *   The voice section.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The voice section.
   */
  public static function processVoices(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    [$provider_id, $model_id] = self::selectedModel($form_state, $complete_form);
    $options = self::modelOptions($provider_id, $model_id);
    if ($options['voices'] === []) {
      $element['head']['compare']['#access'] = FALSE;
      $element['voices']['#access'] = FALSE;
      $element['none'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $model_id === ''
          ? new TranslatableMarkup('Pick a model to see its voices.')
          : new TranslatableMarkup('This model has no voices to choose from.'),
        '#attributes' => ['class' => ['aie-text-to-speech__hint']],
      ];
      return $element;
    }

    // After a switch to a model that rejects a picked voice, the picks keep
    // only the voices it speaks, or start from its default. Otherwise the
    // voice stays checked but disabled, and the browser does not send it.
    $allowed = array_values(array_diff($options['voices'], $options['rejected']));
    $input = &$form_state->getUserInput();
    if (($input['_triggering_element_name'] ?? '') === 'provider[provider_model]' && is_array($input['voices'] ?? NULL)) {
      $picked = array_values(array_filter($input['voices'], 'is_string'));
      if (array_intersect($picked, $options['rejected'])) {
        $kept = array_values(array_intersect($picked, $allowed));
        if ($kept === []) {
          $kept = in_array($options['voice_default'], $allowed, TRUE) ? [$options['voice_default']] : array_slice($allowed, 0, 1);
        }
        $input['voices'] = array_combine($kept, $kept);
      }
    }

    $voices = &$element['voices'];
    $voices['#options'] = [];
    $check = '<span class="aie-text-to-speech__check" aria-hidden="true">' . ExplorerUi::icon('check', 12) . '</span>';
    // The script moves each sample button into the chip of its voice.
    $element['samples'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-text-to-speech__samples'],
        'hidden' => TRUE,
        'data-aie-tts-play-icon' => (string) ExplorerUi::icon('play', 12),
        'data-aie-tts-pause-icon' => (string) ExplorerUi::icon('pause', 12),
      ],
    ];
    foreach (array_values($options['voices']) as $index => $voice) {
      $voices['#options'][$voice] = Markup::create($check . Html::escape(self::voiceLabel($voice)));
      if (in_array($voice, $options['rejected'], TRUE)) {
        $voices[$voice]['#disabled'] = TRUE;
        $voices[$voice]['#label_attributes']['title'] = (string) new TranslatableMarkup('Not available for @model', ['@model' => $model_id]);
        continue;
      }
      $element['samples'][$index] = self::sampleButton($voice, $index);
    }
    $default = array_values(array_intersect(array_filter((array) $voices['#default_value']), $allowed));
    if ($default === []) {
      $default = in_array($options['voice_default'], $allowed, TRUE) ? [$options['voice_default']] : array_slice($allowed, 0, 1);
    }
    $voices['#default_value'] = $default;
    $element['#attributes']['data-aie-tts-voices'] = $default[0] ?? '';
    $element['#attributes']['data-aie-tts-max'] = self::MAX_VOICES;

    $element['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => Markup::create(
        '<span class="aie-text-to-speech__single">' . Html::escape((string) new TranslatableMarkup('Turn on Compare voices to hear up to @count voices side by side.', ['@count' => self::MAX_VOICES])) . '</span>'
        . '<span class="aie-text-to-speech__multi">' . Html::escape((string) new TranslatableMarkup('Pick up to @count voices. Each one becomes a version of the same run.', ['@count' => self::MAX_VOICES])) . '</span>'
      ),
      '#attributes' => ['class' => ['aie-text-to-speech__hint']],
    ];
    if ($options['rejected']) {
      $element['rejected'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => Markup::create(ExplorerUi::icon('warning', 13) . Html::escape((string) new TranslatableMarkup('@model does not speak: @voices.', [
          '@voices' => implode(', ', array_map([self::class, 'voiceLabel'], $options['rejected'])),
          '@model' => $model_id,
        ]))),
        '#attributes' => ['class' => ['aie-text-to-speech__hint', 'aie-text-to-speech__hint--warning']],
      ];
    }
    return $element;
  }

  /**
   * Fills the format field with the formats of the selected model.
   *
   * @param array $element
   *   The format container.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The format container.
   */
  public static function processFormat(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    [$provider_id, $model_id] = self::selectedModel($form_state, $complete_form);
    $options = self::modelOptions($provider_id, $model_id);
    if ($options['formats'] === []) {
      $element['format']['#access'] = FALSE;
      return $element;
    }
    $element['format']['#options'] = [];
    $hints = [];
    foreach ($options['formats'] as $format) {
      $element['format']['#options'][$format] = self::formatLabel($format);
      $hints[$format] = (string) self::formatHint($format);
    }
    $default = $element['format']['#default_value'];
    if (!is_string($default) || !in_array($default, $options['formats'], TRUE)) {
      $default = in_array($options['format_default'], $options['formats'], TRUE) ? $options['format_default'] : $options['formats'][0];
    }
    $element['format']['#default_value'] = $default;
    $element['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $hints[$default],
      '#attributes' => [
        'class' => ['aie-text-to-speech__hint'],
        'data-aie-tts-format-hint' => Json::encode($hints),
      ],
    ];
    return $element;
  }

  /**
   * Builds the button that plays a short sample of a voice.
   *
   * @param string $voice
   *   The voice.
   * @param int $index
   *   The position of the voice, for a unique name.
   *
   * @return array
   *   The button.
   */
  private static function sampleButton(string $voice, int $index): array {
    $label = (string) new TranslatableMarkup('Play a sample of @voice', ['@voice' => self::voiceLabel($voice)]);
    return [
      '#type' => 'button',
      '#value' => new TranslatableMarkup('Play'),
      '#name' => 'aie_tts_sample_' . $index,
      '#aie_voice' => $voice,
      '#limit_validation_errors' => [],
      '#attributes' => [
        'class' => ['aie-text-to-speech__sample'],
        'data-aie-tts-sample' => $voice,
        'aria-label' => $label,
        'title' => $label,
      ],
      '#ajax' => [
        'callback' => [self::class, 'ajaxSample'],
        'progress' => ['type' => 'none'],
      ],
    ];
  }

  /**
   * Returns a short sample of a voice, generated once for each user.
   *
   * The AJAX callback of the sample buttons. Providers have no API for
   * voice samples, so the explorer speaks a short sentence in the voice and
   * keeps it for the user, per provider, model and voice.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   A command that plays the sample, or says why there is none.
   */
  public static function ajaxSample(array &$form, FormStateInterface $form_state): AjaxResponse {
    $voice = (string) ($form_state->getTriggeringElement()['#aie_voice'] ?? '');
    [$provider_id, $model_id] = static::selectedProviderModel($form['setup']['provider'], $form_state);
    $command = ['command' => 'aieTtsSample', 'voice' => $voice];
    try {
      $command += self::sample($provider_id, $model_id, $voice);
    }
    catch (\Throwable $exception) {
      $command['error'] = (string) new TranslatableMarkup('No sample of @voice: @error', [
        '@voice' => self::voiceLabel($voice),
        '@error' => $exception->getMessage() ?: get_class($exception),
      ]);
    }
    $response = new AjaxResponse();
    $response->addCommand(new class($command) implements CommandInterface {

      public function __construct(private readonly array $command) {}

      /**
       * {@inheritdoc}
       */
      public function render(): array {
        return $this->command;
      }

    });
    return $response;
  }

  /**
   * Returns the sample of a voice, generating it the first time.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   * @param string $voice
   *   The voice.
   *
   * @return array
   *   The URL and MIME type of the sample.
   */
  private static function sample(string $provider_id, string $model_id, string $voice): array {
    $options = self::modelOptions($provider_id, $model_id);
    if (!$options['voice_key'] || !in_array($voice, array_diff($options['voices'], $options['rejected']), TRUE)) {
      // The sample error shows this message to the user, so it is translated.
      $message = (string) new TranslatableMarkup('The model does not speak this voice.');
      throw new \InvalidArgumentException($message);
    }
    // A format browsers play: MP3 when the model has it.
    $playable = array_values(array_filter($options['formats'], fn (string $format): bool => ExplorerUi::isPlayableAudio(self::FORMATS[strtolower(strtok($format, '_-') ?: '')][1] ?? 'audio/mpeg')));
    $format = in_array('mp3', $playable, TRUE) ? 'mp3' : (in_array($options['format_default'], $playable, TRUE) ? $options['format_default'] : ($playable[0] ?? ''));

    /** @var \Drupal\ai_api_explorer\ExplorerRunManager $run_manager */
    $run_manager = \Drupal::service('ai_api_explorer.run_manager');
    $store = \Drupal::service('tempstore.private')->get(self::SAMPLES);
    $key = hash('sha256', implode("\n", [$provider_id, $model_id, $voice, $format]));
    $samples = (array) ($store->get('samples') ?? []);
    // Temporary files are removed after a while; then it is made again.
    $file = isset($samples[$key]) ? \Drupal::entityTypeManager()->getStorage('file')->load($samples[$key]) : NULL;
    if (!$file instanceof FileInterface || !file_exists($file->getFileUri())) {
      $config = [$options['voice_key'] => $voice];
      if ($options['format_key'] && $format !== '') {
        $config[$options['format_key']] = $format;
      }
      $provider = self::providerManager()->createInstance($provider_id);
      $provider->setConfiguration($config);
      $text = (string) new TranslatableMarkup('Hello, this is @voice.', ['@voice' => self::voiceLabel($voice)]);
      $audio = $provider->textToSpeech($text, $model_id, ['ai_api_explorer'])->getNormalized()[0] ?? NULL;
      if (!$audio instanceof AudioFile || $audio->getBinary() === '') {
        // The sample error shows this message to the user, so it is
        // translated.
        $message = (string) new TranslatableMarkup('The provider returned no audio.');
        throw new \RuntimeException($message);
      }
      [$extension, $mime] = self::audioType($format, $audio);
      $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(self::voiceLabel($voice))), '-');
      $file = $run_manager->saveFile($audio->getBinary(), 'sample-' . ($slug ?: 'voice') . '.' . $extension, $mime);
      $samples[$key] = (int) $file->id();
      $store->set('samples', $samples);
    }
    return ['url' => $run_manager->fileUrl($file), 'mime' => (string) $file->getMimeType()];
  }

  /**
   * Checks that one voice, or up to three to compare, are picked.
   *
   * The voices must be ones the submitted model speaks: a form sent before
   * the model changed can still hold a voice it rejects.
   *
   * @param array $element
   *   The voices element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateVoices(array &$element, FormStateInterface $form_state): void {
    if (empty($element['#options']) || ($element['#access'] ?? TRUE) === FALSE) {
      return;
    }
    $voices = array_filter((array) $form_state->getValue('voices'));
    [$provider_id, $model_id] = self::selectedModel($form_state, $form_state->getCompleteForm());
    $rejected = array_values(array_intersect($voices, self::modelOptions($provider_id, $model_id)['rejected']));
    if ($rejected) {
      $form_state->setError($element, new PluralTranslatableMarkup(count($rejected), '@model does not speak @voices. Pick another voice.', '@model does not speak @voices. Pick other voices.', [
        '@model' => $model_id,
        '@voices' => implode(', ', array_map(fn (string $voice) => self::voiceLabel($voice), $rejected)),
      ]));
    }
    elseif (!$voices) {
      $form_state->setError($element, new TranslatableMarkup('Pick a voice.'));
    }
    elseif ($form_state->getValue('compare') && count($voices) > self::MAX_VOICES) {
      $form_state->setError($element, new TranslatableMarkup('Pick up to @count voices to compare.', ['@count' => self::MAX_VOICES]));
    }
  }

  /**
   * Returns the provider and model the form shows.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The provider ID and the model ID, empty when none is selected.
   */
  private static function selectedModel(FormStateInterface $form_state, array $complete_form): array {
    // The voices come before the provider element, so it may not have its
    // parents yet.
    return static::selectedProviderModel(($complete_form['setup']['provider'] ?? []) + ['#parents' => ['provider']], $form_state);
  }

  /**
   * Returns the provider manager, for the static form callbacks.
   */
  private static function providerManager(): AiProviderPluginManager {
    return \Drupal::service('ai.provider');
  }

  /**
   * Returns the voices and formats a model offers.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return array
   *   With the keys voice_key, voices, rejected, voice_default, format_key,
   *   formats and format_default.
   */
  private static function modelOptions(string $provider_id, string $model_id): array {
    $key = $provider_id . '__' . $model_id;
    if (isset(self::$modelOptions[$key])) {
      return self::$modelOptions[$key];
    }
    $schema = [];
    if ($provider_id !== '' && $model_id !== '') {
      try {
        $schema = self::providerManager()->createInstance($provider_id)->getAvailableConfiguration('text_to_speech', $model_id);
      }
      catch (\Throwable) {
        // The run reports a broken provider; the form only loses its voices.
      }
    }
    $voice_key = self::schemaKey($schema, self::VOICE_KEYS);
    $format_key = self::schemaKey($schema, self::FORMAT_KEYS);
    $voices = $voice_key ? array_map('strval', ConstraintOptionsUtility::getAllowedValues($schema[$voice_key]['constraints']['options'], $schema[$voice_key]['type'] ?? NULL)) : [];
    $rejected = [];
    foreach (self::MODEL_VOICES as $pattern => $spoken) {
      if (preg_match($pattern, $model_id)) {
        $rejected = array_values(array_diff($voices, $spoken));
      }
    }
    return self::$modelOptions[$key] = [
      'voice_key' => $voice_key,
      'voices' => $voices,
      'rejected' => $rejected,
      'voice_default' => $voice_key ? (string) ($schema[$voice_key]['default'] ?? '') : '',
      'format_key' => $format_key,
      'formats' => $format_key ? array_map('strval', ConstraintOptionsUtility::getAllowedValues($schema[$format_key]['constraints']['options'], $schema[$format_key]['type'] ?? NULL)) : [],
      'format_default' => $format_key ? (string) ($schema[$format_key]['default'] ?? '') : '',
    ];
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
   * Returns the name of a voice for people.
   *
   * @param string $voice
   *   The voice ID, such as "nova" or "Rachel :: 21m00Tcm4TlvDq8ikWAM".
   *
   * @return string
   *   The name, such as "Nova" or "Rachel".
   */
  private static function voiceLabel(string $voice): string {
    $name = trim(explode(' :: ', $voice)[0]);
    return $name === strtolower($name) ? ucfirst($name) : $name;
  }

  /**
   * Returns the label of a format, such as "MP3".
   */
  private static function formatLabel(string $format): string {
    return self::FORMATS[$format][2] ?? $format;
  }

  /**
   * Returns what a format is good for.
   */
  private static function formatHint(string $format): TranslatableMarkup|string {
    return match (strtolower(strtok($format, '_-') ?: $format)) {
      'mp3' => new TranslatableMarkup('Plays everywhere.'),
      'opus' => new TranslatableMarkup('Small files for streaming. Plays in current browsers.'),
      'aac' => new TranslatableMarkup('Good for Apple devices.'),
      'flac' => new TranslatableMarkup('Lossless, so files are larger.'),
      'wav' => new TranslatableMarkup('Uncompressed, so files are large.'),
      'pcm' => new TranslatableMarkup('Raw samples without a header. Browsers cannot play it, so there is no preview.'),
      default => '',
    };
  }

  /**
   * Returns the file extension and MIME type of generated audio.
   *
   * Providers do not always report the format they were asked for: OpenAI
   * calls every format audio/mpeg. The requested format wins.
   *
   * @param string $format
   *   The requested format, or an empty string.
   * @param \Drupal\ai\OperationType\GenericType\AudioFile $audio
   *   The audio.
   *
   * @return string[]
   *   The extension and the MIME type.
   */
  private static function audioType(string $format, AudioFile $audio): array {
    $base = strtolower(strtok($format, '_-') ?: '');
    if (isset(self::FORMATS[$base])) {
      return [self::FORMATS[$base][0], self::FORMATS[$base][1]];
    }
    $mime = strtolower(strtok($audio->getMimeType(), ';') ?: '');
    foreach (self::FORMATS as [$extension, $type]) {
      if ($type === $mime) {
        return [$extension, $mime];
      }
    }
    $extension = strtolower(pathinfo($audio->getFilename(), PATHINFO_EXTENSION));
    if (isset(self::FORMATS[$extension])) {
      return [self::FORMATS[$extension][0], self::FORMATS[$extension][1]];
    }
    return ['mp3', 'audio/mpeg'];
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
    $compare = (bool) $form_state->getValue('compare');
    $voices = array_values(array_map('strval', array_filter((array) $form_state->getValue('voices'))));
    $voices = array_slice($voices, 0, $compare ? self::MAX_VOICES : 1);
    $format = (string) ($form_state->getValue('format') ?? '');
    $provider_value = (array) $form_state->getValue('provider');
    $types = $this->audioMediaTypes();
    $media_type = '';
    if ($types && $form_state->getValue('save_media')) {
      $media_type = (string) ($form_state->getValue('media_type') ?: array_key_first($types));
      $media_type = isset($types[$media_type]) ? $media_type : '';
    }

    $this->executeRun($form_state, [
      'label' => $text,
      'input' => [
        'text' => $text,
        'voices' => $voices,
        'compare' => $compare,
        'format' => $format,
        'provider' => $provider_value,
        'media_type' => $media_type,
      ],
    ], function (ExplorerRunInterface $run) use ($text, $voices, $format, $provider_value, $media_type): array {
      [$provider_id, $model_id, $config] = $this->resolveProviderValue($provider_value, 'text_to_speech');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $options = self::modelOptions($provider_id, $model_id);
      $format = in_array($format, $options['formats'], TRUE) ? $format : '';
      $versions = [];
      $files = [];
      foreach ($voices ?: [''] as $voice) {
        $version_config = $this->versionConfiguration($config, $options, $voice, $format);
        $version = ['voice' => $voice] + $this->generateVersion($provider_id, $model_id, $version_config, $text, $voice, $format, $media_type);
        if (isset($version['file'])) {
          $files[] = $version['file'];
          $version['fid'] = (int) $version['file']->id();
          unset($version['file']);
        }
        $versions[] = $version;
      }
      $failed = array_filter($versions, fn (array $version): bool => isset($version['error']));
      if (count($failed) === count($versions)) {
        $first = reset($failed);
        // The run card shows this message to the user, so it is translated.
        // The first error is a whole sentence of its own.
        $message = count($versions) > 1 ? $this->t('Every voice failed.') . ' ' . $first['error'] : $first['error'];
        throw new \RuntimeException($message);
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => ['versions' => $versions],
        'files' => $files,
      ];
    });
  }

  /**
   * Returns the provider configuration for one voice.
   *
   * @param array $config
   *   The configuration from the provider element.
   * @param array $options
   *   The options of the model, from modelOptions().
   * @param string $voice
   *   The voice, or an empty string.
   * @param string $format
   *   The format, or an empty string.
   *
   * @return array
   *   The configuration.
   */
  private function versionConfiguration(array $config, array $options, string $voice, string $format): array {
    $config = array_diff_key($config, array_flip(array_merge(self::VOICE_KEYS, self::FORMAT_KEYS)));
    if ($options['voice_key'] && $voice !== '') {
      $config[$options['voice_key']] = $voice;
    }
    if ($options['format_key'] && $format !== '') {
      $config[$options['format_key']] = $format;
    }
    return $config;
  }

  /**
   * Generates one version of the speech and saves its audio.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   * @param array $config
   *   The provider configuration, with the voice and format.
   * @param string $text
   *   The text to speak.
   * @param string $voice
   *   The voice, or an empty string.
   * @param string $format
   *   The requested format, or an empty string.
   * @param string $media_type
   *   The media type to save the audio as, or an empty string.
   *
   * @return array
   *   The version: config, took (milliseconds) and either the file, its
   *   name, MIME type, format and size, or an error.
   */
  private function generateVersion(string $provider_id, string $model_id, array $config, string $text, string $voice, string $format, string $media_type): array {
    $version = ['config' => $config];
    $start = hrtime(TRUE);
    try {
      $provider = $this->providerManager->createInstance($provider_id);
      if ($config) {
        $provider->setConfiguration($config);
      }
      $audio = $provider->textToSpeech($text, $model_id, ['ai_api_explorer'])->getNormalized()[0] ?? NULL;
      if (!$audio instanceof AudioFile || $audio->getBinary() === '') {
        // The voice card shows this message to the user, so it is translated.
        $message = (string) $this->t('The provider returned no audio.');
        throw new \RuntimeException($message);
      }
      [$extension, $mime] = self::audioType($format, $audio);
      $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(self::voiceLabel($voice))), '-');
      $filename = 'speech' . ($slug !== '' ? '-' . $slug : '') . '.' . $extension;
      $file = $this->runManager()->saveFile($audio->getBinary(), $filename, $mime);
      $version += [
        'file' => $file,
        'filename' => $filename,
        'mime' => $mime,
        'format' => $format !== '' ? $format : $extension,
        'bytes' => strlen($audio->getBinary()),
      ];
      if ($media_type !== '') {
        $version += $this->saveMedia($audio, $media_type, $filename, $mime);
      }
    }
    catch (\Throwable $exception) {
      $version['error'] = $exception->getMessage() ?: get_class($exception);
    }
    $version['took'] = (int) round((hrtime(TRUE) - $start) / 1000000);
    return $version;
  }

  /**
   * Saves audio as media.
   *
   * @param \Drupal\ai\OperationType\GenericType\AudioFile $audio
   *   The audio.
   * @param string $media_type
   *   The media type ID.
   * @param string $filename
   *   The file name, with the extension of the real format.
   * @param string $mime
   *   The MIME type of the real format.
   *
   * @return array
   *   The media ID, or the error.
   */
  private function saveMedia(AudioFile $audio, string $media_type, string $filename, string $mime): array {
    try {
      $audio->setFilename($filename);
      $audio->setMimeType($mime);
      $media = $audio->getAsMediaEntity($media_type, '', $filename);
      return ['media' => (int) $media->id()];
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
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|array|null {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => Html::escape((string) ($run->getInput()['text'] ?? $run->label())),
      '#attributes' => ['class' => ['aie-text-to-speech__text']],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $count = count((array) ($run->getInput()['voices'] ?? []));
    if ($count > 1) {
      return $this->t('Compared @count voices', ['@count' => $count]);
    }
    return $count === 1 ? $this->t('1 voice') : NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = parent::runMeta($run);
    // A failed run has no versions that name its voices.
    if ($run->getStatus() === ExplorerRunStatus::Error) {
      $voices = array_map([self::class, 'voiceLabel'], array_map('strval', (array) ($run->getInput()['voices'] ?? [])));
      if ($voices) {
        $meta[] = implode(', ', $voices);
      }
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
    // The versions sit side by side when there is room.
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-text-to-speech__versions']],
      'list' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-text-to-speech__version-list']],
      ],
    ];
    foreach ((array) ($run->getOutput()['versions'] ?? []) as $delta => $version) {
      $build['list']['version_' . $delta] = $this->buildVersion($run, (array) $version, (int) $delta, $files[(int) ($version['fid'] ?? 0)] ?? NULL);
    }
    return $build;
  }

  /**
   * Builds one version of a run: its voice, player and code.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   * @param array $version
   *   The version, from the run output.
   * @param int $delta
   *   The position of the version in the run.
   * @param \Drupal\file\FileInterface|null $file
   *   The audio file, if it still exists.
   *
   * @return array
   *   The render array.
   */
  protected function buildVersion(ExplorerRunInterface $run, array $version, int $delta, ?FileInterface $file): array {
    $voice = self::voiceLabel((string) ($version['voice'] ?? ''));
    $code_id = 'aie-run-' . $run->uuid() . '-' . $delta . '-code';
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-text-to-speech__version']],
      'head' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-text-to-speech__version-head']],
        'name' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => Html::escape($voice !== '' ? $voice : (string) $this->t('Speech')),
          '#attributes' => ['class' => ['aie-text-to-speech__voice']],
        ],
      ],
    ];
    $head = &$build['head'];
    if (isset($version['error'])) {
      $head['status'] = ExplorerUi::status($this->t('Failed'), 'error');
      $build['error'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-run-error'], 'role' => 'alert'],
        'icon' => ['#markup' => ExplorerUi::icon('warning', 18)],
        'body' => [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#value' => Markup::create('<strong>' . Html::escape((string) $this->t('This voice failed.')) . '</strong><code>' . Html::escape((string) $version['error']) . '</code>'),
        ],
      ];
      return $build;
    }

    $chips = [
      self::formatLabel((string) ($version['format'] ?? '')),
      ByteSizeMarkup::create((int) ($version['bytes'] ?? 0)),
    ];
    foreach ($chips as $key => $chip) {
      $head['chip_' . $key] = [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => Html::escape((string) $chip),
        '#attributes' => ['class' => ['aie-chip']],
      ];
    }
    $head['took'] = [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => $this->t('took @time', ['@time' => ExplorerUi::duration((int) ($version['took'] ?? 0))]),
      '#attributes' => ['class' => ['aie-run__time', 'aie-text-to-speech__took']],
    ];
    $head['spacer'] = ['#markup' => '<span class="aie-grow"></span>'];
    $code = ExplorerUi::toggleButton($this->t('Code'), $code_id);
    // Attributes are escaped when rendered, so they get the plain text.
    $code['#attributes']['aria-label'] = Html::decodeEntities((string) $this->t('PHP for @voice', ['@voice' => $voice !== '' ? $voice : $this->t('this version')]));
    $head['code'] = $code;

    $mime = (string) ($version['mime'] ?? 'audio/mpeg');
    $filename = (string) ($version['filename'] ?? 'speech.mp3');
    if ($file) {
      $build['player'] = ExplorerUi::audio($this->runManager()->fileUrl($file), $mime, $filename, $voice);
    }
    else {
      $build['player'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The audio file was deleted.'),
        '#attributes' => ['class' => ['aie-text-to-speech__hint']],
      ];
    }

    $links = [];
    if ($file && ExplorerUi::isPlayableAudio($mime)) {
      $links['transcribe'] = $this->useAsSourceLink('speech_to_text_generator', $run, $file, $this->t('Transcribe'));
    }
    if (!empty($version['media']) && $this->moduleHandler->moduleExists('media')) {
      $links['media'] = ExplorerUi::linkButton($this->t('Open the media'), Url::fromRoute('entity.media.edit_form', ['media' => $version['media']])->toString(), 'image', ['aie-btn--sm']);
    }
    if (!empty($version['media_error'])) {
      $links['media_error'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Saving as media failed: @error', ['@error' => $version['media_error']]),
        '#attributes' => ['class' => ['aie-text-to-speech__hint', 'aie-text-to-speech__hint--warning']],
      ];
    }
    if (array_filter($links)) {
      $build['links'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-text-to-speech__links']],
      ] + $links;
    }

    $build['code'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => $code_id,
        'hidden' => TRUE,
        'data-aie-run-code' => '',
      ],
      'code' => ExplorerUi::code($this->versionCode($run, $version, $filename)),
    ];
    return $build;
  }

  /**
   * Returns the PHP that generates one version.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   * @param array $version
   *   The version.
   * @param string $filename
   *   The file name of the audio.
   *
   * @return string
   *   The code.
   */
  protected function versionCode(ExplorerRunInterface $run, array $version, string $filename): string {
    $input = $run->getInput();
    $code = (new CodeExample())
      ->provider($run->getProvider(), (array) ($version['config'] ?? []))
      ->line('$output = $provider->textToSpeech(@0, @1, @2);', (string) ($input['text'] ?? ''), $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Each item is a \Drupal\ai\OperationType\GenericType\AudioFile.')
      ->line('$audio = $output->getNormalized()[0];');
    // Media saves the file too, so one of them is enough.
    if (!empty($input['media_type'])) {
      $code->line('$media = $audio->getAsMediaEntity(@0, @1, @2);', $input['media_type'], '', $filename);
    }
    else {
      $code->line('$file = $audio->getAsFileEntity(@0, @1);', 'public://ai-audio/', $filename);
    }
    return $code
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
