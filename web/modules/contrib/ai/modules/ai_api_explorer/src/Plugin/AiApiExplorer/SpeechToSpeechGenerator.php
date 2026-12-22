<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\Render\Element\Container;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\SpeechToSpeech\SpeechToSpeechInput;
use Drupal\ai\Utility\ConstraintOptionsUtility;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;

/**
 * Changes the voice of a recording, or translates what is said.
 *
 * The operation only takes the recording. The voice, the target language
 * and the format are settings of the model, so the explorer shows the ones
 * the selected model has and passes them in its configuration.
 */
#[AiApiExplorer(
  id: 'speech_to_speech_generator',
  title: new TranslatableMarkup('Speech to Speech Explorer'),
  description: new TranslatableMarkup('Change the voice in a recording or translate what is said, then compare the result with the original.'),
  operation_types: ['speech_to_speech'],
)]
final class SpeechToSpeechGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'speech-to-speech-results';

  /**
   * The ID of the settings that follow the selected model.
   */
  private const OPTIONS = 'speech-to-speech-options';

  /**
   * The explorer that transcribes a result.
   */
  private const SPEECH_TO_TEXT = 'speech_to_text_generator';

  /**
   * Provider configuration keys that hold the voice.
   */
  private const VOICE_KEYS = ['voice', 'voice_id'];

  /**
   * Provider configuration keys that hold the language to translate into.
   */
  private const LANGUAGE_KEYS = ['target_language', 'target_lang', 'language'];

  /**
   * Provider configuration keys that hold the audio format.
   */
  private const FORMAT_KEYS = ['output_format', 'response_format', 'format'];

  /**
   * Audio formats: file extension, MIME type and label.
   */
  private const FORMATS = [
    'mp3' => ['mp3', 'audio/mpeg', 'MP3'],
    'wav' => ['wav', 'audio/wav', 'WAV'],
    'ogg' => ['ogg', 'audio/ogg', 'Ogg'],
    'opus' => ['opus', 'audio/ogg', 'Opus'],
    'flac' => ['flac', 'audio/flac', 'FLAC'],
    'aac' => ['aac', 'audio/aac', 'AAC'],
    'm4a' => ['m4a', 'audio/mp4', 'M4A'],
    'webm' => ['webm', 'audio/webm', 'WebM'],
    'pcm' => ['pcm', 'audio/pcm', 'PCM'],
  ];

  /**
   * Other names of the MIME types in FORMATS.
   */
  private const MIME_ALIASES = [
    'audio/mp3' => 'mp3',
    'audio/x-wav' => 'wav',
    'audio/wave' => 'wav',
    'audio/x-flac' => 'flac',
    'audio/x-m4a' => 'm4a',
  ];

  /**
   * Metadata keys that providers use for the texts and languages.
   */
  private const METADATA_KEYS = [
    'transcript' => ['transcript', 'source_text', 'original_text'],
    'translation' => ['translation', 'translated_text', 'target_text'],
    'source_language' => ['source_language', 'detected_language', 'detected_source_language'],
    'target_language' => ['target_language'],
  ];

  /**
   * The icon of each task, from the ai_api_explorer icon pack.
   */
  private const TASK_ICONS = [
    'voice' => 'mic',
    'translate' => 'globe',
  ];

  /**
   * The settings of each model, for this request.
   *
   * @var array
   */
  private static array $modelOptions = [];

  /**
   * {@inheritdoc}
   */
  protected function getSetupAlternative(): ?array {
    return [
      'explorer' => self::SPEECH_TO_TEXT,
      'text' => $this->t('Until then, transcribe the recording in the Speech to text explorer and read the text out in the Text to speech explorer.'),
      'link_text' => $this->t('Open the Speech to text explorer'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $source = $this->getSourceFromRequest();
    $task = ($defaults['task'] ?? '') === 'translate' ? 'translate' : 'voice';

    $form['setup']['recording_title'] = ExplorerUi::sectionTitle($this->t('Recording'));
    $form['setup']['audio'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Recording'),
      '#title_display' => 'invisible',
      '#media_type' => 'audio',
      '#operation_type' => 'speech_to_speech',
      '#default_value' => $defaults['fid'] ?? ($source ? (int) $source['file']->id() : NULL),
      '#description' => $this->t('Speech works best without music behind it.'),
      '#required' => TRUE,
    ];
    $form['setup']['source_run'] = [
      '#type' => 'value',
      '#value' => $source ? ['run' => $source['run']->id(), 'fid' => (int) $source['file']->id()] : NULL,
    ];

    $form['setup']['task_title'] = ExplorerUi::sectionTitle($this->t('What do you want to do?'));
    $form['setup']['task'] = [
      '#type' => 'radios',
      '#title' => $this->t('Task'),
      '#title_display' => 'invisible',
      '#options' => [
        'voice' => $this->taskLabel('voice', $this->t('Change voice'), $this->t('Same words, another voice')),
        'translate' => $this->taskLabel('translate', $this->t('Translate speech'), $this->t('Same voice, another language')),
      ],
      '#default_value' => $task,
      '#attributes' => ['class' => ['aie-speech-to-speech__tasks']],
    ];
    // The task does not narrow the models down, so say which model fits.
    $form['setup']['task_hint_voice'] = $this->hint($this->t('Pick a model that converts voices. The recording should have one speaker.'), 'voice');
    $form['setup']['task_hint_translate'] = $this->hint($this->t('Pick a model that translates speech.'), 'translate');
    $form['setup']['provider'] = $this->providerElement('speech_to_speech', $defaults['provider'] ?? NULL, $this->ownedProviderSettings(
      [],
      [['setup', 'options']],
      [self::class, 'modelSettingKeys'],
    ));

    // The voices, languages and formats depend on the model, so they are
    // filled in when the form is processed, and replaced when it changes.
    // What belongs to one task carries data-aie-sts-for; the explorer's
    // script shows it while that task is picked. #states would not: it does
    // not apply its first state to content that AJAX replaced.
    $form['setup']['options'] = [
      '#type' => 'container',
      '#attributes' => ['id' => self::OPTIONS],
      '#process' => [
        [Container::class, 'processGroup'],
        [Container::class, 'processContainer'],
        [self::class, 'processOptions'],
      ],
      'voice_section' => [
        '#type' => 'container',
        '#attributes' => ['data-aie-sts-for' => 'voice'],
        'title' => ExplorerUi::sectionTitle($this->t('Voice')),
        'target_voice' => [
          '#type' => 'select',
          '#title' => $this->t('Target voice'),
          '#options' => [],
          '#default_value' => $defaults['voice'] ?? NULL,
          '#description' => $this->t('The voices come from the model.'),
        ],
      ],
      'translation_section' => [
        '#type' => 'container',
        '#attributes' => ['data-aie-sts-for' => 'translate'],
        'title' => ExplorerUi::sectionTitle($this->t('Translation')),
        'target_language' => [
          '#type' => 'select',
          '#title' => $this->t('Translate to'),
          '#options' => [],
          '#default_value' => $defaults['language'] ?? NULL,
          '#description' => $this->t('The spoken language is detected.'),
        ],
      ],
      'output_section' => [
        '#type' => 'container',
        'title' => ExplorerUi::sectionTitle($this->t('Output')),
        'output_format' => [
          '#type' => 'radios',
          '#title' => $this->t('Format'),
          '#options' => [],
          '#default_value' => $defaults['format'] ?? NULL,
          '#description' => $this->t('The file gets the extension and type that match the format.'),
          '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
        ],
      ],
    ];

    // One button per task, so its label says what happens. Both run the
    // explorer; the task field decides what the run is.
    $form['setup']['actions']['run'] = $this->taskButton($this->t('Change voice'), $this->t('Changing the voice'), 'voice');
    $form['setup']['actions']['run_translate'] = $this->taskButton($this->t('Translate speech'), $this->t('Translating speech'), 'translate');
    $form['setup']['foot'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Each run counts against your provider usage.'),
      '#attributes' => ['class' => ['aie-speech-to-speech__usage']],
      '#weight' => 1001,
    ];
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.speech_to_speech';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Results show up here, newest first, with the original to compare.'));
    return $form;
  }

  /**
   * Builds a hint shown for one task.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $text
   *   The hint.
   * @param string $task
   *   The task: voice or translate.
   *
   * @return array
   *   The render array.
   */
  protected function hint(TranslatableMarkup $text, string $task): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $text,
      '#attributes' => [
        'class' => ['aie-speech-to-speech__hint', 'aie-speech-to-speech__task-hint'],
        'data-aie-sts-for' => $task,
      ],
    ];
  }

  /**
   * Builds the label of a task choice: an icon, a title and a description.
   *
   * @param string $task
   *   The task: voice or translate.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $text
   *   The description.
   *
   * @return \Drupal\Core\Render\Markup
   *   The label.
   */
  protected function taskLabel(string $task, TranslatableMarkup $title, TranslatableMarkup $text): Markup {
    $icon = ExplorerUi::icon(self::TASK_ICONS[$task]);
    return Markup::create('<span class="aie-speech-to-speech__task-icon">' . $icon . '</span>'
      . '<span class="aie-speech-to-speech__task-title">' . Html::escape((string) $title) . '</span>'
      . '<span class="aie-speech-to-speech__task-text">' . Html::escape((string) $text) . '</span>');
  }

  /**
   * Builds the run button of a task, shown while the task is picked.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The button label.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $running_label
   *   What the running card says.
   * @param string $task
   *   The task: voice or translate.
   *
   * @return array
   *   The submit button.
   */
  protected function taskButton(TranslatableMarkup $label, TranslatableMarkup $running_label, string $task): array {
    $button = $this->runButton($label, self::RESULTS, $running_label);
    $button['#attributes']['data-aie-sts-for'] = $task;
    return $button;
  }

  /**
   * Fills the voice, language and format with the settings of the model.
   *
   * @param array $element
   *   The options container.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   *
   * @return array
   *   The options container.
   */
  public static function processOptions(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    // The provider element comes first, so it has its parents.
    [$provider_id, $model_id] = static::selectedProviderModel($complete_form['setup']['provider'], $form_state);
    $options = self::modelOptions($provider_id, $model_id);

    $voices = [];
    foreach ($options['voices'] as $voice) {
      $voices[$voice] = self::voiceLabel($voice);
    }
    self::fillChoice($element['voice_section'], 'target_voice', $voices, $options['voice_default'], $form_state, $model_id === ''
      ? new TranslatableMarkup('Pick a model to see its voices.')
      : new TranslatableMarkup('This model has no voices to choose from.'));

    $languages = [];
    if ($options['language_key']) {
      foreach ($options['languages'] ?: array_keys(LanguageManager::getStandardLanguageList()) as $code) {
        $languages[$code] = self::languageName($code) === $code ? $code : self::languageName($code) . ' (' . $code . ')';
      }
      if (!$options['languages']) {
        asort($languages);
      }
    }
    self::fillChoice($element['translation_section'], 'target_language', $languages, $options['language_default'] ?: 'es', $form_state, $model_id === ''
      ? new TranslatableMarkup('Pick a model to see its languages.')
      : new TranslatableMarkup('This model has no language setting.'));

    $formats = [];
    foreach ($options['formats'] as $format) {
      $formats[$format] = self::formatLabel($format);
    }
    self::fillChoice($element['output_section'], 'output_format', $formats, $options['format_default'], $form_state, $model_id === ''
      ? new TranslatableMarkup('Pick a model to see its formats.')
      : new TranslatableMarkup('The model decides the format. The file gets the extension and type that match it.'));
    return $element;
  }

  /**
   * Fills a select or radios with the choices of the model, or explains.
   *
   * @param array $section
   *   The section that holds the field.
   * @param string $name
   *   The field name.
   * @param array $choices
   *   Labels keyed by value.
   * @param string $default
   *   The default of the model.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $none
   *   What to say when the model has no choices.
   */
  private static function fillChoice(array &$section, string $name, array $choices, string $default, FormStateInterface $form_state, TranslatableMarkup $none): void {
    $field = &$section[$name];
    if (!$choices) {
      $field['#access'] = FALSE;
      $section['none'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $none,
        '#attributes' => ['class' => ['aie-speech-to-speech__hint']],
      ];
      return;
    }
    $field['#options'] = $choices;
    $value = $field['#default_value'];
    if (!is_string($value) || !isset($choices[$value])) {
      $value = isset($choices[$default]) ? $default : (string) array_key_first($choices);
    }
    $field['#default_value'] = $value;
    // A choice of the model shown before the change is not one of these.
    $input = &$form_state->getUserInput();
    if (isset($input[$name]) && (!is_string($input[$name]) || !isset($choices[$input[$name]]))) {
      $input[$name] = $value;
    }
  }

  /**
   * Returns the configuration keys of the settings the explorer shows.
   *
   * The keys callback of the provider element: their fields are hidden.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return string[]
   *   The keys of the voice, language and format the model has.
   */
  public static function modelSettingKeys(string $provider_id, string $model_id): array {
    $options = self::modelOptions($provider_id, $model_id);
    return array_values(array_filter([$options['voice_key'], $options['language_key'], $options['format_key']]));
  }

  /**
   * Returns the provider manager, for the static form callbacks.
   */
  private static function providerManager(): AiProviderPluginManager {
    return \Drupal::service('ai.provider');
  }

  /**
   * Returns the voices, languages and formats a model offers.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return array
   *   With the keys voice_key, voices, voice_default, language_key,
   *   languages, language_default, format_key, formats and format_default.
   */
  private static function modelOptions(string $provider_id, string $model_id): array {
    $key = $provider_id . '__' . $model_id;
    if (isset(self::$modelOptions[$key])) {
      return self::$modelOptions[$key];
    }
    $schema = [];
    if ($provider_id !== '' && $model_id !== '') {
      try {
        $schema = self::providerManager()->createInstance($provider_id)->getAvailableConfiguration('speech_to_speech', $model_id);
      }
      catch (\Throwable) {
        // The run reports a broken provider; the form only loses its settings.
      }
    }
    $options = [];
    // Voices and formats need a list to pick from. A language without one
    // takes any language code.
    $lookups = [
      'voice' => [self::VOICE_KEYS, TRUE],
      'language' => [self::LANGUAGE_KEYS, FALSE],
      'format' => [self::FORMAT_KEYS, TRUE],
    ];
    foreach ($lookups as $name => [$keys, $needs_list]) {
      $found = NULL;
      foreach ($keys as $candidate) {
        $list = $schema[$candidate]['constraints']['options'] ?? NULL;
        $has_list = is_array($list) && $list !== [];
        if (isset($schema[$candidate]) && ($has_list || (!$needs_list && ($schema[$candidate]['type'] ?? 'string') === 'string'))) {
          $found = $candidate;
          break;
        }
      }
      $options[$name . '_key'] = $found;
      $options[$name . 's'] = $found ? array_map('strval', ConstraintOptionsUtility::getAllowedValues((array) ($schema[$found]['constraints']['options'] ?? []), $schema[$found]['type'] ?? NULL)) : [];
      $options[$name . '_default'] = $found ? (string) ($schema[$found]['default'] ?? '') : '';
    }
    return self::$modelOptions[$key] = $options;
  }

  /**
   * Returns the configuration for a run: the form's, with the model settings.
   *
   * @param array $config
   *   The configuration from the provider element.
   * @param array $options
   *   The settings of the model, from modelOptions().
   * @param array $values
   *   The voice, language and format the form shows, keyed like that.
   * @param string $task
   *   The task: voice or translate. Only its own setting is sent.
   *
   * @return array
   *   The configuration.
   */
  private static function runConfiguration(array $config, array $options, array $values, string $task): array {
    // The other task's setting is left out, also the value its hidden
    // provider field holds, so the provider keeps its own default.
    $other = $task === 'translate' ? 'voice' : 'language';
    if ($options[$other . '_key']) {
      unset($config[$options[$other . '_key']]);
    }
    foreach ([$task === 'translate' ? 'language' : 'voice', 'format'] as $name) {
      $key = $options[$name . '_key'];
      $value = (string) ($values[$name] ?? '');
      // A stored run may hold a value the model no longer offers.
      if ($key && $value !== '' && ($options[$name . 's'] === [] || in_array($value, $options[$name . 's'], TRUE))) {
        $config[$key] = $value;
      }
    }
    return $config;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (!$this->isRunRequest($form_state)) {
      return;
    }
    $fid = (int) ($form_state->getValue(['audio', 'fid']) ?? 0);
    $file = $fid ? $this->fileStorage()->load($fid) : NULL;
    $task = $form_state->getValue('task') === 'translate' ? 'translate' : 'voice';
    $values = [
      'voice' => (string) ($form_state->getValue('target_voice') ?? ''),
      'language' => (string) ($form_state->getValue('target_language') ?? ''),
      'format' => (string) ($form_state->getValue('output_format') ?? ''),
    ];
    $provider_value = (array) $form_state->getValue('provider');
    $source = $form_state->getValue('source_run');

    $this->executeRun($form_state, [
      'label' => $file instanceof FileInterface ? $file->getFilename() : '',
      'input' => ['fid' => $fid, 'task' => $task] + $values + ['provider' => $provider_value],
      'source' => is_array($source) && (int) $source['fid'] === $fid ? $source['run'] : NULL,
      'files' => $file instanceof FileInterface ? [$file] : [],
    ], function (ExplorerRunInterface $run) use ($file, $task, $values, $provider_value): array {
      // The run card shows these messages to the user, so they are translated.
      $gone = (string) $this->t('The recording is no longer available. Pick it again.');
      if (!$file instanceof FileInterface) {
        throw new \RuntimeException($gone);
      }
      [$provider_id, $model_id, $config] = $this->resolveProviderValue($provider_value, 'speech_to_speech');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $options = self::modelOptions($provider_id, $model_id);
      $config = self::runConfiguration($config, $options, $values, $task);
      $provider = $this->providerManager->createInstance($provider_id);
      if ($config) {
        $provider->setConfiguration($config);
      }

      // The file entity can outlive its file, such as after a clean up.
      $binary = file_exists($file->getFileUri()) ? file_get_contents($file->getFileUri()) : FALSE;
      if ($binary === FALSE) {
        throw new \RuntimeException($gone);
      }
      $recording = new AudioFile($binary, (string) $file->getMimeType(), $file->getFilename());
      $output = $provider->speechToSpeech(new SpeechToSpeechInput($recording), $model_id, ['ai_api_explorer']);
      $audio = $output->getNormalized()[0] ?? NULL;
      if (!$audio instanceof AudioFile || $audio->getBinary() === '') {
        $message = (string) $this->t('The provider returned no audio.');
        throw new \RuntimeException($message);
      }

      $voice = $options['voice_key'] ? (string) ($config[$options['voice_key']] ?? '') : '';
      $language = $options['language_key'] ? (string) ($config[$options['language_key']] ?? '') : '';
      [$extension, $mime] = self::audioType($audio, $options['format_key'] ? (string) ($config[$options['format_key']] ?? '') : '');
      $suffix = $task === 'translate' ? $language : self::voiceLabel($voice);
      $suffix = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($suffix)), '-');
      $name = pathinfo($file->getFilename(), PATHINFO_FILENAME) . '-' . ($suffix !== '' ? $suffix : 'result') . '.' . $extension;
      $result = $this->runManager()->saveFile($audio->getBinary(), $name, $mime);

      $texts = self::metadataTexts($output->getMetadata());
      $texts['target_language'] = $texts['target_language'] !== '' ? $texts['target_language'] : $language;
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'config' => $config,
          'voice' => $voice,
          'original' => [
            'fid' => (int) $file->id(),
            'filename' => $file->getFilename(),
            'mime' => (string) $file->getMimeType(),
            'format' => self::audioType($recording, '')[0],
            'bytes' => (int) $file->getSize(),
          ],
          'result' => [
            'fid' => (int) $result->id(),
            'filename' => $result->getFilename(),
            'mime' => $mime,
            'format' => $extension,
            'bytes' => strlen($audio->getBinary()),
          ],
        ] + $texts,
        'files' => [$result],
      ];
    });
  }

  /**
   * Returns the texts and languages a provider reports in its metadata.
   *
   * @param mixed $metadata
   *   The metadata of the output.
   *
   * @return array
   *   The transcript, translation, source_language and target_language;
   *   empty strings for what is missing.
   */
  private static function metadataTexts(mixed $metadata): array {
    $metadata = is_array($metadata) ? $metadata : [];
    $texts = [];
    foreach (self::METADATA_KEYS as $name => $keys) {
      $texts[$name] = '';
      foreach ($keys as $key) {
        if (is_string($metadata[$key] ?? NULL) && trim($metadata[$key]) !== '') {
          $texts[$name] = trim($metadata[$key]);
          break;
        }
      }
    }
    return $texts;
  }

  /**
   * Returns the file extension and MIME type of generated audio.
   *
   * The bytes decide, since providers do not always report the format they
   * send: ElevenLabs calls every result audio/mpeg. Then the requested
   * format, the reported MIME type and the file name.
   *
   * @param \Drupal\ai\OperationType\GenericType\AudioFile $audio
   *   The audio.
   * @param string $format
   *   The requested format, or an empty string.
   *
   * @return string[]
   *   The extension and the MIME type.
   */
  private static function audioType(AudioFile $audio, string $format): array {
    $candidates = [
      self::sniffFormat($audio->getBinary()),
      strtolower(strtok($format, '_-') ?: ''),
      self::formatOfMime($audio->getMimeType()),
      strtolower(pathinfo($audio->getFilename(), PATHINFO_EXTENSION)),
    ];
    foreach ($candidates as $candidate) {
      if (isset(self::FORMATS[$candidate])) {
        return [self::FORMATS[$candidate][0], self::FORMATS[$candidate][1]];
      }
    }
    return ['mp3', 'audio/mpeg'];
  }

  /**
   * Returns the format of a MIME type.
   *
   * @param string $mime
   *   The MIME type, such as "audio/x-wav".
   *
   * @return string
   *   A key of FORMATS, or an empty string.
   */
  private static function formatOfMime(string $mime): string {
    $mime = strtolower(trim(strtok($mime, ';') ?: ''));
    if (isset(self::MIME_ALIASES[$mime])) {
      return self::MIME_ALIASES[$mime];
    }
    foreach (self::FORMATS as $format => [, $type]) {
      if ($type === $mime) {
        return $format;
      }
    }
    return '';
  }

  /**
   * Recognizes an audio format by its first bytes.
   *
   * @param string $binary
   *   The audio.
   *
   * @return string
   *   A key of FORMATS, or an empty string.
   */
  private static function sniffFormat(string $binary): string {
    $head = substr($binary, 0, 64);
    // cspell:ignore ftyp
    return match (TRUE) {
      str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE' => 'wav',
      str_starts_with($head, 'OggS') => str_contains($head, 'OpusHead') ? 'opus' : 'ogg',
      str_starts_with($head, 'fLaC') => 'flac',
      str_starts_with($head, "\x1A\x45\xDF\xA3") => 'webm',
      substr($head, 4, 4) === 'ftyp' => 'm4a',
      str_starts_with($head, 'ID3') => 'mp3',
      strlen($head) > 1 && $head[0] === "\xFF" && (ord($head[1]) & 0xF6) === 0xF0 => 'aac',
      strlen($head) > 1 && $head[0] === "\xFF" && (ord($head[1]) & 0xE0) === 0xE0 => 'mp3',
      default => '',
    };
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
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    return $this->isTranslation($run) ? $this->t('Translate speech') : $this->t('Change voice');
  }

  /**
   * {@inheritdoc}
   */
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|array|null {
    $file = $run->label() ?: (string) $this->t('The recording');
    if (!$this->isTranslation($run)) {
      return $this->t('<bdi>@file</bdi> in another voice', ['@file' => $file]);
    }
    $target = (string) ($run->getOutput()['target_language'] ?? $run->getInput()['language'] ?? '');
    return $target !== ''
      ? $this->t('<bdi>@file</bdi> to @language', ['@file' => $file, '@language' => self::languageName($target)])
      : $this->t('<bdi>@file</bdi> translated', ['@file' => $file]);
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = parent::runMeta($run);
    $output = $run->getOutput();
    if ($this->isTranslation($run)) {
      $source = (string) ($output['source_language'] ?? '');
      $target = (string) ($output['target_language'] ?? '');
      if ($source !== '' && $target !== '') {
        $meta[] = $this->t('@source to @target', [
          '@source' => self::languageName($source),
          '@target' => self::languageName($target),
        ]);
      }
    }
    elseif (!empty($output['voice'])) {
      $meta[] = self::voiceLabel((string) $output['voice']);
    }
    if (!empty($output['result']['format'])) {
      $meta[] = self::formatLabel((string) $output['result']['format']);
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    $actions = [];
    $result = (array) ($run->getOutput()['result'] ?? []);
    $file = $this->runFiles($run)[(int) ($result['fid'] ?? 0)] ?? NULL;
    if ($file && $run->getStatus() !== ExplorerRunStatus::Error && ExplorerUi::isPlayableAudio((string) ($result['mime'] ?? ''))) {
      $link = $this->useAsSourceLink(self::SPEECH_TO_TEXT, $run, $file, $this->t('Transcribe'));
      if ($link) {
        // On phones only the icon shows.
        $link['#attributes']['class'][] = 'aie-btn--ghost';
        $link['#attributes']['aria-label'] = (string) $this->t('Transcribe the result in Speech to text');
        $link['#attributes']['title'] = $link['#attributes']['aria-label'];
        $actions['transcribe'] = $link;
      }
    }
    return $actions + parent::runActions($run);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $files = $this->runFiles($run);
    $items = [];
    foreach (['original' => $this->t('Original'), 'result' => $this->t('Result')] as $key => $label) {
      $item = (array) ($output[$key] ?? []);
      $file = $files[(int) ($item['fid'] ?? 0)] ?? NULL;
      $items[$key] = [
        'label' => $label,
        'details' => implode(' · ', array_filter([
          self::formatLabel((string) ($item['format'] ?? '')),
          isset($item['bytes']) ? (string) ByteSizeMarkup::create((int) $item['bytes']) : '',
        ])),
      ];
      if ($file) {
        $items[$key] += [
          'url' => $this->runManager()->fileUrl($file),
          'mime' => self::mimeType($item, $file),
          'filename' => (string) ($item['filename'] ?? $file->getFilename()),
        ];
      }
    }
    $build = ['ab' => ExplorerUi::audioCompare($items['original'], $items['result'])];

    $texts = [
      'transcript' => [$this->t('Original'), (string) ($output['source_language'] ?? '')],
      'translation' => [$this->t('Result'), (string) ($output['target_language'] ?? '')],
    ];
    foreach ($texts as $key => [$label, $language]) {
      $text = (string) ($output[$key] ?? '');
      if ($text === '') {
        continue;
      }
      $build['texts']['#type'] = 'container';
      $build['texts']['#attributes']['class'] = ['aie-speech-to-speech__texts'];
      $build['texts'][$key] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-speech-to-speech__text']],
        'label' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $language !== '' ? $this->t('@label · @language', [
            '@label' => $label,
            '@language' => self::languageName($language),
          ]) : $label,
          '#attributes' => ['class' => ['aie-speech-to-speech__text-label']],
        ],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => Html::escape($text),
          // The language of the text gives its direction, which is more
          // precise than its first character.
          '#attributes' => self::textAttributes($language),
        ],
      ];
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $output = $run->getOutput();
    $original = (array) ($output['original'] ?? []);
    $result = (array) ($output['result'] ?? []);
    $code = (new CodeExample())
      ->use(SpeechToSpeechInput::class)
      ->file(AudioFile::class, (string) ($original['filename'] ?? 'recording.mp3'), self::mimeType($original, $this->runFiles($run)[(int) ($original['fid'] ?? 0)] ?? NULL), 'audio')
      ->blank()
      ->provider($run->getProvider(), (array) ($output['config'] ?? []))
      ->line('$output = $provider->speechToSpeech(new SpeechToSpeechInput($audio), @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Each item is a \Drupal\ai\OperationType\GenericType\AudioFile.')
      ->line('$result = $output->getNormalized()[0];')
      ->line('$file = $result->getAsFileEntity(@0, @1);', 'public://ai-audio/', (string) ($result['filename'] ?? 'result.mp3'));
    if (($output['transcript'] ?? '') !== '' || ($output['translation'] ?? '') !== '') {
      $code->blank()
        ->comment('This model reports what was said, and the translation, in the metadata.')
        ->line('$metadata = $output->getMetadata();');
    }
    return $code
      ->blank()
      ->comment('The response exactly as the provider sent it.')
      ->line('$raw = $output->getRawOutput();')
      ->render();
  }

  /**
   * Whether a run translated, rather than changed the voice.
   */
  private function isTranslation(ExplorerRunInterface $run): bool {
    return ($run->getInput()['task'] ?? '') === 'translate';
  }

  /**
   * Returns the files of a run, keyed by file ID.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return \Drupal\file\FileInterface[]
   *   The files that still exist.
   */
  private function runFiles(ExplorerRunInterface $run): array {
    $files = [];
    foreach ($run->getFiles() as $file) {
      $files[(int) $file->id()] = $file;
    }
    return $files;
  }

  /**
   * Returns the MIME type of an original or a result of a run.
   *
   * @param array $item
   *   The original or the result, from the run output.
   * @param \Drupal\file\FileInterface|null $file
   *   Its file, if it still exists.
   *
   * @return string
   *   The stored type, else the type of the file, else the type its
   *   extension stands for.
   */
  private static function mimeType(array $item, ?FileInterface $file): string {
    $mime = (string) ($item['mime'] ?? '') ?: ($file ? (string) $file->getMimeType() : '');
    if ($mime !== '') {
      return $mime;
    }
    $extension = strtolower(pathinfo((string) ($item['filename'] ?? ''), PATHINFO_EXTENSION));
    return self::FORMATS[$extension][1] ?? 'application/octet-stream';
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
   * Returns the label of a format, such as "MP3" or "MP3 44100 128".
   */
  private static function formatLabel(string $format): string {
    if (isset(self::FORMATS[$format])) {
      return self::FORMATS[$format][2];
    }
    $base = strtolower(strtok($format, '_-') ?: $format);
    $rest = trim(str_replace(['_', '-'], ' ', substr($format, strlen($base))));
    return isset(self::FORMATS[$base]) ? trim(self::FORMATS[$base][2] . ' ' . $rest) : $format;
  }

  /**
   * Returns the name of a language code, or the code itself.
   */
  private static function languageName(string $code): string {
    $list = LanguageManager::getStandardLanguageList();
    return $list[$code][0] ?? $list[strtolower(strtok($code, '-_') ?: $code)][0] ?? $code;
  }

  /**
   * Returns the language and direction attributes of a text.
   *
   * @param string $code
   *   The language code of the text, or an empty string when it is unknown.
   *
   * @return array
   *   The attributes. Without a known language the direction comes from the
   *   text itself, through the stylesheet.
   */
  private static function textAttributes(string $code): array {
    if ($code === '') {
      return [];
    }
    $attributes = ['lang' => $code];
    $direction = ExplorerUi::languageDirection($code);
    if ($direction !== NULL) {
      $attributes['dir'] = $direction;
    }
    return $attributes;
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
    return ['fid' => 'audio'];
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    return self::importPlainValues($input, ['provider']);
  }

}
