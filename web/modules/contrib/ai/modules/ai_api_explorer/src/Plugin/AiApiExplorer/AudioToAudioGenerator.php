<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\AudioToAudio\AudioToAudioInput;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\Utility\ConstraintOptionsUtility;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;

/**
 * Cleans up, restores or splits audio, next to the original.
 */
#[AiApiExplorer(
  id: 'audio_to_audio_generator',
  title: new TranslatableMarkup('Audio to Audio Explorer'),
  description: new TranslatableMarkup('Clean up, restore or split audio, then listen to the original and the result side by side.'),
  operation_types: ['audio_to_audio'],
)]
final class AudioToAudioGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'audio-to-audio-results';

  /**
   * The options each task has, besides the output format.
   */
  private const TASK_OPTIONS = [
    'denoise' => ['strength', 'keep_room'],
    'enhance' => ['sample_rate'],
    'isolate' => ['keep'],
  ];

  /**
   * The provider configuration keys an option is sent as.
   *
   * The audio to audio operation takes only the audio, so options reach the
   * provider through its configuration, and only when the model has one of
   * these keys. The first key whose field can take the option is the
   * option's: its own field is hidden. A key with another kind of field, such
   * as a loudness "target", stays the model's own.
   */
  private const OPTION_KEYS = [
    'strength' => ['strength', 'noise_reduction', 'denoise_strength'],
    'keep_room' => ['keep_room_sound', 'keep_reverb', 'preserve_reverb'],
    'sample_rate' => ['sample_rate', 'output_sample_rate'],
    'keep' => ['stem', 'keep', 'target'],
    'format' => ['output_format', 'response_format', 'format'],
  ];

  /**
   * What providers call the part to keep.
   */
  private const KEEP_VALUES = [
    'voice' => ['voice', 'vocals', 'speech'],
    'music' => ['music', 'accompaniment', 'instrumental', 'background'],
  ];

  /**
   * What providers call on and off in a list of choices.
   */
  private const SWITCH_VALUES = [
    'on' => ['on', 'true', 'yes', '1', 'enabled', 'keep'],
    'off' => ['off', 'false', 'no', '0', 'disabled', 'remove'],
  ];

  /**
   * The sample rates of a restored result, in Hz.
   */
  private const SAMPLE_RATES = [24000, 48000];

  /**
   * The formats a result can be asked for.
   */
  private const OUTPUT_FORMATS = ['mp3', 'wav', 'flac'];

  /**
   * Audio formats by file extension: MIME type and label.
   */
  private const FORMATS = [
    'mp3' => ['audio/mpeg', 'MP3'],
    'wav' => ['audio/wav', 'WAV'],
    'flac' => ['audio/flac', 'FLAC'],
    'ogg' => ['audio/ogg', 'Ogg'],
    'm4a' => ['audio/mp4', 'M4A'],
    'webm' => ['audio/webm', 'WebM'],
    'aac' => ['audio/aac', 'AAC'],
    'pcm' => ['audio/pcm', 'PCM'],
  ];

  /**
   * Other MIME types providers report for these formats.
   */
  private const MIME_ALIASES = [
    'audio/mp3' => 'mp3',
    'audio/mpeg3' => 'mp3',
    'audio/x-wav' => 'wav',
    'audio/wave' => 'wav',
    'audio/vnd.wave' => 'wav',
    'audio/x-flac' => 'flac',
    'audio/x-m4a' => 'm4a',
    'audio/l16' => 'pcm',
  ];

  /**
   * The icon of each task, from the ai_api_explorer icon pack.
   */
  private const TASK_ICONS = [
    'denoise' => 'wand-sparkles',
    'enhance' => 'phone',
    'isolate' => 'layers-2',
  ];

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $source = $this->getSourceFromRequest();
    $tasks = $this->tasks();
    $task = isset($tasks[$defaults['task'] ?? '']) ? $defaults['task'] : 'denoise';

    $form['setup']['audio_title'] = ExplorerUi::sectionTitle($this->t('Audio'));
    $form['setup']['audio'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Audio'),
      '#title_display' => 'invisible',
      '#media_type' => 'audio',
      '#operation_type' => 'audio_to_audio',
      '#default_value' => $defaults['fid'] ?? ($source ? (int) $source['file']->id() : NULL),
      '#required' => TRUE,
    ];
    $form['setup']['source_run'] = [
      '#type' => 'value',
      '#value' => $source ? ['run' => $source['run']->id(), 'fid' => (int) $source['file']->id()] : NULL,
    ];

    $form['setup']['task_title'] = ExplorerUi::sectionTitle($this->t('What do you want to do?'));
    $options = [];
    $labels = [];
    foreach ($tasks as $id => $info) {
      $options[$id] = Markup::create('<span class="aie-audio-to-audio__task-icon">'
        . ExplorerUi::icon(self::TASK_ICONS[$id]) . '</span>'
        . '<span class="aie-audio-to-audio__task-title">' . Html::escape((string) $info['label']) . '</span>'
        . '<span class="aie-audio-to-audio__task-text">' . Html::escape((string) $info['text']) . '</span>');
      $labels[$id] = [
        'action' => (string) $info['action'],
        'running' => (string) $info['running'],
        'hint' => (string) $info['hint'],
      ];
    }
    $form['setup']['task'] = [
      '#type' => 'radios',
      '#title' => $this->t('Task'),
      '#title_display' => 'invisible',
      '#options' => $options,
      '#default_value' => $task,
      '#attributes' => [
        'class' => ['aie-audio-to-audio__tasks'],
        'data-aie-ata-tasks' => Json::encode($labels),
      ],
    ];
    // The options below set the model's own fields for them.
    $form['setup']['provider'] = $this->providerElement('audio_to_audio', $defaults['provider'] ?? NULL, $this->ownedProviderSettings(
      [],
      [],
      [self::class, 'modelOptionKeys'],
    ));
    $form['setup']['task_hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $tasks[$task]['hint'],
      '#attributes' => [
        'class' => ['aie-audio-to-audio__hint'],
        'data-aie-ata-hint' => '',
      ],
    ];

    $settings_hint = $this->t('Sent to the model when it has this setting.');
    $form['setup']['denoise'] = [
      '#type' => 'container',
      '#states' => $this->taskState('denoise'),
      'title' => ExplorerUi::sectionTitle($this->t('Noise')),
      'settings_hint' => $this->hint($settings_hint, 'settings'),
      'strength' => [
        '#type' => 'range',
        '#title' => $this->t('Strength'),
        '#min' => 0,
        '#max' => 100,
        '#step' => 5,
        '#default_value' => (int) ($defaults['strength'] ?? 60),
        '#field_suffix' => Markup::create('<span class="aie-audio-to-audio__scale" aria-hidden="true"><span>'
          . Html::escape((string) $this->t('Light')) . '</span><span>' . Html::escape((string) $this->t('Strong')) . '</span></span>'),
        '#description' => $this->t('Strong also removes some room sound and breaths.'),
        '#attributes' => ['class' => ['aie-audio-to-audio__range']],
      ],
      'keep_room' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Keep the room sound'),
        '#description' => $this->t('Leaves a little reverb so the voice does not sound dry.'),
        '#default_value' => !empty($defaults['keep_room']),
      ],
    ];
    $form['setup']['enhance'] = [
      '#type' => 'container',
      '#states' => $this->taskState('enhance'),
      'title' => ExplorerUi::sectionTitle($this->t('Quality')),
      'settings_hint' => $this->hint($settings_hint, 'settings'),
      'sample_rate' => [
        '#type' => 'radios',
        '#title' => $this->t('Sample rate of the result'),
        '#options' => array_combine(self::SAMPLE_RATES, array_map(fn (int $rate) => $this->t('@rate kHz', ['@rate' => $rate / 1000]), self::SAMPLE_RATES)),
        '#default_value' => in_array((int) ($defaults['sample_rate'] ?? 0), self::SAMPLE_RATES, TRUE) ? (int) $defaults['sample_rate'] : self::SAMPLE_RATES[0],
        '#description' => $this->t('Rebuilds the high and low frequencies a phone line cuts off.'),
        '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
      ],
    ];
    $form['setup']['isolate'] = [
      '#type' => 'container',
      '#states' => $this->taskState('isolate'),
      'title' => ExplorerUi::sectionTitle($this->t('Split')),
      'settings_hint' => $this->hint($settings_hint, 'settings'),
      'keep' => [
        '#type' => 'radios',
        '#title' => $this->t('Keep'),
        '#options' => ['voice' => $this->t('Voice'), 'music' => $this->t('Music')],
        '#default_value' => isset(self::KEEP_VALUES[$defaults['keep'] ?? '']) ? $defaults['keep'] : 'voice',
        '#description' => $this->t('Models that split the audio return the other part as a second file.'),
        '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
      ],
    ];

    $form['setup']['output_title'] = ExplorerUi::sectionTitle($this->t('Output'));
    $form['setup']['format'] = [
      '#type' => 'radios',
      '#title' => $this->t('Format'),
      '#options' => array_combine(self::OUTPUT_FORMATS, array_map(fn (string $format) => self::FORMATS[$format][1], self::OUTPUT_FORMATS)),
      '#default_value' => in_array($defaults['format'] ?? '', self::OUTPUT_FORMATS, TRUE) ? $defaults['format'] : 'mp3',
      '#description' => $this->t('The file gets the extension and type of the audio the provider returns.'),
      '#attributes' => ['class' => ['aie-seg', 'aie-seg--full']],
    ];

    $form['setup']['actions']['run'] = $this->runButton($tasks[$task]['action'], self::RESULTS, $tasks[$task]['running']);
    $form['setup']['foot'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Each run counts against your provider usage.'),
      '#attributes' => ['class' => ['aie-audio-to-audio__usage']],
      '#weight' => 1001,
    ];
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.audio_to_audio';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('The original and the result show up here side by side, newest first.'));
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
    $fid = (int) ($form_state->getValue(['audio', 'fid']) ?? 0);
    $file = $fid ? $this->fileStorage()->load($fid) : NULL;
    $file = $file instanceof FileInterface ? $file : NULL;
    $task = (string) $form_state->getValue('task');
    $sample_rate = (int) $form_state->getValue('sample_rate');
    $keep = (string) $form_state->getValue('keep');
    $format = (string) $form_state->getValue('format');
    $input = [
      'fid' => $fid,
      'filename' => $file ? $file->getFilename() : '',
      'mime' => $file ? (string) $file->getMimeType() : '',
      'task' => isset(self::TASK_OPTIONS[$task]) ? $task : 'denoise',
      'strength' => max(0, min(100, (int) $form_state->getValue('strength'))),
      'keep_room' => (bool) $form_state->getValue('keep_room'),
      'sample_rate' => in_array($sample_rate, self::SAMPLE_RATES, TRUE) ? $sample_rate : self::SAMPLE_RATES[0],
      'keep' => isset(self::KEEP_VALUES[$keep]) ? $keep : 'voice',
      'format' => in_array($format, self::OUTPUT_FORMATS, TRUE) ? $format : 'mp3',
      'provider' => (array) $form_state->getValue('provider'),
    ];
    $source = $form_state->getValue('source_run');

    $this->executeRun($form_state, [
      'label' => $input['filename'],
      'input' => $input,
      'source' => is_array($source) && (int) $source['fid'] === $fid ? $source['run'] : NULL,
      'files' => $file ? [$file] : [],
    ], function (ExplorerRunInterface $run) use ($file, $input): array {
      if (!$file) {
        // The run card shows these messages to the user, so they are
        // translated.
        $message = (string) $this->t('The audio file is no longer available. Pick it again.');
        throw new \RuntimeException($message);
      }
      [$provider, $provider_id, $model_id, $config] = $this->createProviderFromValue($input['provider'], 'audio_to_audio');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);

      $schema = $provider->getAvailableConfiguration('audio_to_audio', $model_id);
      [$applied, $ignored] = $this->mapOptions($input, $schema);
      $owned = array_values(self::optionKeys($schema));
      $provider->setConfiguration($this->requestConfiguration($config, $applied, $owned));

      $audio = new AudioFile((string) file_get_contents($file->getFileUri()), $input['mime'], $file->getFilename());
      $output = $provider->audioToAudio(new AudioToAudioInput($audio), $model_id, ['ai_api_explorer']);
      // Every item is a file of its own; split audio comes as two.
      $items = array_values(array_filter($output->getNormalized(), fn ($item) => $item instanceof AudioFile && $item->getBinary() !== ''));
      if (!$items) {
        $message = (string) $this->t('The provider returned no audio.');
        throw new \RuntimeException($message);
      }
      $results = [];
      $files = [];
      foreach ($items as $delta => $item) {
        $format = $this->audioFormat($item, $input['format']);
        $mime = self::FORMATS[$format][0];
        $saved = $this->runManager()->saveFile($item->getBinary(), $this->resultFilename($input, $delta, $format), $mime);
        $files[] = $saved;
        $results[] = [
          'fid' => (int) $saved->id(),
          'filename' => $saved->getFilename(),
          'format' => $format,
          'mime' => $mime,
          'bytes' => strlen($item->getBinary()),
        ];
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'results' => $results,
          'applied' => $applied,
          'ignored' => $ignored,
          'owned' => $owned,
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
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    return $this->tasks()[$run->getInput()['task'] ?? '']['label'] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = parent::runMeta($run);
    $output = $run->getOutput();
    foreach (array_keys($output['applied'] ?? []) as $option) {
      $value = $run->getInput()[$option] ?? NULL;
      $chip = match ($option) {
        'strength' => $this->t('Strength @value%', ['@value' => (int) $value]),
        'keep_room' => $value ? $this->t('Room sound kept') : NULL,
        'sample_rate' => $this->t('@rate kHz', ['@rate' => (int) $value / 1000]),
        'keep' => $value === 'music' ? $this->t('Keeps music') : $this->t('Keeps voice'),
        default => NULL,
      };
      if ($chip !== NULL) {
        $meta[] = (string) $chip;
      }
    }
    $format = (string) ($output['results'][0]['format'] ?? '');
    if (isset(self::FORMATS[$format])) {
      $meta[] = self::FORMATS[$format][1];
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    $actions = [];
    $first = $run->getOutput()['results'][0]['fid'] ?? NULL;
    $file = $first !== NULL ? ($this->runFiles($run)[(int) $first] ?? NULL) : NULL;
    if ($run->getStatus() === ExplorerRunStatus::Success && $file) {
      $actions['source'] = $this->useAsSourceLink($this->getPluginId(), $run, $file);
      if ($actions['source']) {
        $actions['source']['#attributes']['class'][] = 'aie-btn--ghost';
        $actions['source']['#attributes']['title'] = (string) $this->t('Use the result as the new source');
      }
    }
    return $actions + parent::runActions($run);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $output = $run->getOutput();
    $files = $this->runFiles($run);
    $results = $output['results'] ?? [];
    $task = (string) ($input['task'] ?? 'denoise');

    $original = $files[(int) ($input['fid'] ?? 0)] ?? NULL;
    $after = [];
    foreach ($results as $delta => $result) {
      $file = $files[(int) ($result['fid'] ?? 0)] ?? NULL;
      $after[] = $this->compareItem($file, $this->resultLabel($input, (int) $delta), (string) ($result['mime'] ?? ''));
    }
    $build = [];
    $build['compare'] = ExplorerUi::audioCompare($this->compareItem($original, $this->t('Original'), $this->inputMimeType($input, $original)), $after);
    $build['note'] = $this->hint($this->tasks()[$task]['note'] ?? '');

    // An option is left out when the model has no setting for it, or when
    // its setting does not offer the value, such as 24 kHz for a model that
    // takes 16 or 48 kHz. That setting is hidden, so say which case it is.
    $owned = $output['owned'] ?? [];
    $unfit = array_filter($output['ignored'] ?? [], fn ($option) => (bool) array_intersect(self::OPTION_KEYS[$option] ?? [], $owned));
    $names = [
      'strength' => $this->t('strength'),
      'keep_room' => $this->t('room sound'),
      'sample_rate' => $this->t('sample rate'),
      'keep' => $this->t('which part to keep'),
    ];
    $list = fn (array $options): string => implode(', ', array_map(fn ($option) => (string) ($names[$option] ?? $option), $options));
    $missing = array_diff($output['ignored'] ?? [], $unfit, ['format']);
    if ($missing) {
      $build['ignored'] = ExplorerUi::notice(
        $this->t('Not every option was sent'),
        $this->t('This model has no setting for @options, so it used its own.', ['@options' => $list($missing)]),
        'info',
      );
    }
    if (array_diff($unfit, ['format'])) {
      $build['unfit'] = ExplorerUi::notice(
        $this->t('Not every option was sent'),
        $this->t('The setting this model has for @options does not take the value you picked, so it used its own.', ['@options' => $list(array_diff($unfit, ['format']))]),
        'info',
      );
    }
    $requested = (string) ($input['format'] ?? '');
    $format = (string) ($results[0]['format'] ?? '');
    if ($format !== '' && $requested !== '' && $format !== $requested) {
      $build['format'] = ExplorerUi::notice(
        $this->t('Saved as @format, not @requested', [
          '@format' => self::FORMATS[$format][1] ?? $format,
          '@requested' => self::FORMATS[$requested][1] ?? $requested,
        ]),
        match (TRUE) {
          isset($output['applied']['format']) => $this->t('The provider sent @format audio. The file gets the extension and type that match, so it plays.', ['@format' => self::FORMATS[$format][1] ?? $format]),
          in_array('format', $unfit, TRUE) => $this->t('The format setting of this model does not offer @requested, so the file keeps the format the provider sent.', ['@requested' => self::FORMATS[$requested][1] ?? $requested]),
          default => $this->t('This model has no format setting, so the file keeps the format the provider sent.'),
        },
        'info',
      );
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $output = $run->getOutput();
    $results = $output['results'] ?? [];
    // Runs from before the owned keys were stored did not send any of them.
    $owned = $output['owned'] ?? array_merge(...array_values(self::OPTION_KEYS));
    $config = $this->requestConfiguration($this->runProviderConfiguration($run), $output['applied'] ?? [], $owned);
    $original = $this->runFiles($run)[(int) ($input['fid'] ?? 0)] ?? NULL;
    $filename = (string) ($input['filename'] ?? '') ?: ($original ? $original->getFilename() : 'audio.mp3');
    $code = (new CodeExample())
      ->use(AudioToAudioInput::class)
      ->file(AudioFile::class, $filename, $this->inputMimeType($input, $original), 'audio')
      ->blank()
      ->provider($run->getProvider(), $config)
      ->line('$output = $provider->audioToAudio(new AudioToAudioInput($audio), @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Each item is a \Drupal\ai\OperationType\GenericType\AudioFile.')
      ->line('$result = $output->getNormalized()[0];')
      ->line('$file = $result->getAsFileEntity(@0, @1);', 'public://ai-audio/', (string) ($results[0]['filename'] ?? 'result.mp3'));
    if (count($results) > 1) {
      $code->comment('The model split the audio: the next item is the rest.')
        ->line('$rest = $output->getNormalized()[1];');
    }
    return $code
      ->blank()
      ->comment('The response exactly as the provider sent it.')
      ->line('$raw = $output->getRawOutput();')
      ->render();
  }

  /**
   * Returns the tasks with their texts.
   *
   * @return array
   *   Arrays with a label, text, hint, action, running and note, keyed by
   *   task.
   */
  protected function tasks(): array {
    return [
      'denoise' => [
        'label' => $this->t('Remove noise'),
        'text' => $this->t('Hum, hiss and background sound'),
        'hint' => $this->t('Pick a noise removal model. Speech and music both work.'),
        'action' => $this->t('Remove noise'),
        'running' => $this->t('Removing noise'),
        'note' => $this->t('Compare the quiet parts: noise shows as a raised floor in the waveform of the original.'),
      ],
      'enhance' => [
        'label' => $this->t('Restore phone audio'),
        'text' => $this->t('Make a call recording sound full'),
        'hint' => $this->t('Pick an enhancement model. Works best on speech recorded at 8 or 16 kHz.'),
        'action' => $this->t('Restore audio'),
        'running' => $this->t('Restoring audio'),
        'note' => $this->t('A phone line keeps only 300 to 3,400 Hz. The result should have the full range of the voice.'),
      ],
      'isolate' => [
        'label' => $this->t('Isolate voice'),
        'text' => $this->t('Split voice from music'),
        'hint' => $this->t('Pick a source separation model. Some also return the rest as a second file.'),
        'action' => $this->t('Split audio'),
        'running' => $this->t('Splitting audio'),
        'note' => $this->t('The first result is the part you kept. A second one holds the rest.'),
      ],
    ];
  }

  /**
   * Matches the options of a run to the configuration of the model.
   *
   * @param array $input
   *   The run input.
   * @param array $schema
   *   The configuration the model takes.
   *
   * @return array
   *   The applied options, each with the configuration key and value, keyed
   *   by option, and the IDs of the options the model has no setting for.
   */
  protected function mapOptions(array $input, array $schema): array {
    $applied = [];
    $ignored = [];
    $keys = self::optionKeys($schema);
    foreach (array_merge(self::TASK_OPTIONS[$input['task']] ?? [], ['format']) as $option) {
      $key = $keys[$option] ?? NULL;
      $value = $key !== NULL ? $this->optionValue($option, $input[$option] ?? NULL, $schema[$key]) : NULL;
      if ($value === NULL) {
        $ignored[] = $option;
        continue;
      }
      $applied[$option] = ['key' => $key, 'value' => $value];
    }
    return [$applied, $ignored];
  }

  /**
   * Returns the configuration key of each option a model has a setting for.
   *
   * @param array $schema
   *   The configuration the model takes.
   *
   * @return string[]
   *   Configuration keys keyed by option.
   */
  protected static function optionKeys(array $schema): array {
    $keys = [];
    foreach (self::OPTION_KEYS as $option => $candidates) {
      foreach ($candidates as $candidate) {
        if (isset($schema[$candidate]) && is_array($schema[$candidate]) && self::fieldTakes($option, $schema[$candidate])) {
          $keys[$option] = $candidate;
          break;
        }
      }
    }
    return $keys;
  }

  /**
   * Whether a configuration field can take the values of an option.
   *
   * Only such a field becomes the option's. Any other field with a matching
   * key stays visible and keeps the value the user sets in it.
   *
   * @param string $option
   *   The option ID.
   * @param array $definition
   *   The definition of the configuration field.
   *
   * @return bool
   *   TRUE when the option can set the field.
   */
  protected static function fieldTakes(string $option, array $definition): bool {
    $type = strtolower((string) ($definition['type'] ?? 'string'));
    $choices = $definition['constraints']['options'] ?? NULL;
    $choices = is_array($choices) && $choices ? ConstraintOptionsUtility::getAllowedValues($choices, $definition['type'] ?? NULL) : NULL;
    $choices = $choices ? array_map(fn ($choice) => strtolower((string) $choice), $choices) : NULL;
    $numeric = in_array($type, ['integer', 'int', 'float', 'double', 'number'], TRUE);
    return match ($option) {
      'strength' => $choices === NULL && $numeric,
      'keep_room' => $choices === NULL
        ? in_array($type, ['boolean', 'bool'], TRUE)
        : array_intersect($choices, self::SWITCH_VALUES['on']) && array_intersect($choices, self::SWITCH_VALUES['off']),
      'sample_rate' => $choices === NULL
        ? $numeric
        : (bool) array_intersect($choices, array_map('strval', self::SAMPLE_RATES)),
      'keep' => $choices !== NULL && (bool) array_intersect($choices, array_merge(...array_values(self::KEEP_VALUES))),
      'format' => $choices === NULL
        ? $type === 'string'
        : (bool) array_intersect(array_map(fn ($choice) => strtok($choice, '_-') ?: '', $choices), self::OUTPUT_FORMATS),
      default => FALSE,
    };
  }

  /**
   * Returns the configuration keys the options set for a model.
   *
   * The keys callback of the provider element: their fields are hidden.
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return string[]
   *   The keys.
   */
  public static function modelOptionKeys(string $provider_id, string $model_id): array {
    if ($provider_id === '' || $model_id === '') {
      return [];
    }
    try {
      $schema = \Drupal::service('ai.provider')->createInstance($provider_id)->getAvailableConfiguration('audio_to_audio', $model_id);
    }
    catch (\Throwable) {
      // The run reports a broken provider.
      return [];
    }
    return array_values(self::optionKeys(is_array($schema) ? $schema : []));
  }

  /**
   * Returns the provider configuration with the options of the form.
   *
   * The model's own fields for the option keys are hidden, so their values
   * are left out unless an option sets them.
   *
   * @param array $config
   *   The configuration from the provider field.
   * @param array $applied
   *   The applied options, from mapOptions().
   * @param string[] $owned
   *   The configuration keys of the options, from optionKeys().
   *
   * @return array
   *   The configuration to send.
   */
  protected function requestConfiguration(array $config, array $applied, array $owned): array {
    $config = array_diff_key($config, array_flip($owned));
    foreach ($applied as $option) {
      $config[$option['key']] = $option['value'];
    }
    return $config;
  }

  /**
   * Converts an option to the value a configuration field takes.
   *
   * @param string $option
   *   The option ID.
   * @param mixed $value
   *   The value from the form.
   * @param array $definition
   *   The definition of the configuration field.
   *
   * @return mixed
   *   The value, or NULL when the field cannot take it.
   */
  protected function optionValue(string $option, mixed $value, array $definition): mixed {
    $type = strtolower((string) ($definition['type'] ?? 'string'));
    $choices = $definition['constraints']['options'] ?? NULL;
    if (is_array($choices) && $choices) {
      $choices = ConstraintOptionsUtility::getAllowedValues($choices, $definition['type'] ?? NULL);
      $wanted = match ($option) {
        'keep' => self::KEEP_VALUES[(string) $value] ?? [(string) $value],
        'keep_room' => self::SWITCH_VALUES[$value ? 'on' : 'off'],
        default => [strtolower((string) $value)],
      };
      foreach ($choices as $choice) {
        // Formats come with a quality, such as mp3_44100_128.
        $base = $option === 'format' ? (strtok((string) $choice, '_-') ?: '') : (string) $choice;
        if (in_array(strtolower($base), $wanted, TRUE)) {
          return $choice;
        }
      }
      return NULL;
    }
    $fraction = in_array($type, ['float', 'double', 'number'], TRUE) && (float) ($definition['constraints']['max'] ?? 1) <= 1;
    return match ($option) {
      'strength' => $fraction ? round((int) $value / 100, 2) : (int) $value,
      'keep_room' => in_array($type, ['boolean', 'bool'], TRUE) ? (bool) $value : NULL,
      'sample_rate' => (int) $value,
      default => (string) $value,
    };
  }

  /**
   * Returns the format of returned audio, from its first bytes if possible.
   *
   * Providers do not always report the format they send: some call every
   * format audio/mpeg.
   *
   * @param \Drupal\ai\OperationType\GenericType\AudioFile $audio
   *   The audio.
   * @param string $requested
   *   The format that was asked for.
   *
   * @return string
   *   A key of self::FORMATS.
   */
  protected function audioFormat(AudioFile $audio, string $requested): string {
    $head = substr($audio->getBinary(), 0, 12);
    $sniffed = match (TRUE) {
      str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE' => 'wav',
      str_starts_with($head, 'fLaC') => 'flac',
      str_starts_with($head, 'OggS') => 'ogg',
      str_starts_with($head, 'ID3') => 'mp3',
      substr($head, 4, 4) === 'ftyp' => 'm4a',
      str_starts_with($head, "\x1A\x45\xDF\xA3") => 'webm',
      // MPEG audio frames: layer bits set for MP3, empty for ADTS AAC.
      strlen($head) > 1 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0 => (ord($head[1]) & 0x06) ? 'mp3' : 'aac',
      default => NULL,
    };
    if ($sniffed !== NULL) {
      return $sniffed;
    }
    $mime = strtolower(strtok($audio->getMimeType(), ';') ?: '');
    foreach (self::FORMATS as $format => [$type]) {
      if ($type === $mime) {
        return $format;
      }
    }
    if (isset(self::MIME_ALIASES[$mime])) {
      return self::MIME_ALIASES[$mime];
    }
    $extension = strtolower(pathinfo($audio->getFilename(), PATHINFO_EXTENSION));
    if (isset(self::FORMATS[$extension])) {
      return $extension;
    }
    return isset(self::FORMATS[$requested]) ? $requested : 'mp3';
  }

  /**
   * Returns the file name of a result, after the original.
   *
   * @param array $input
   *   The run input.
   * @param int $delta
   *   The position of the result.
   * @param string $format
   *   The format, used as extension.
   *
   * @return string
   *   For example "interview-clean.wav" or "song-rest.mp3".
   */
  protected function resultFilename(array $input, int $delta, string $format): string {
    $base = pathinfo((string) $input['filename'], PATHINFO_FILENAME) ?: 'audio';
    $suffix = match ($input['task']) {
      'enhance' => 'restored',
      'isolate' => $delta === 1 ? 'rest' : $input['keep'],
      default => 'clean',
    };
    if ($delta > 0 && !($input['task'] === 'isolate' && $delta === 1)) {
      $suffix .= '-' . ($delta + 1);
    }
    return $base . '-' . $suffix . '.' . $format;
  }

  /**
   * Returns the label of a result.
   *
   * @param array $input
   *   The run input.
   * @param int $delta
   *   The position of the result.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   For example "Result", "Voice" or "The rest".
   */
  protected function resultLabel(array $input, int $delta): TranslatableMarkup {
    if (($input['task'] ?? '') === 'isolate') {
      return match ($delta) {
        0 => ($input['keep'] ?? '') === 'music' ? $this->t('Music') : $this->t('Voice'),
        1 => $this->t('The rest'),
        default => $this->t('Part @number', ['@number' => $delta + 1]),
      };
    }
    return $delta === 0 ? $this->t('Result') : $this->t('Result @number', ['@number' => $delta + 1]);
  }

  /**
   * Returns one item of the before and after players.
   *
   * @param \Drupal\file\FileInterface|null $file
   *   The audio file, NULL when it was deleted.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The label, such as "Original".
   * @param string $mime
   *   The MIME type, or empty for the type of the file.
   *
   * @return array
   *   An item for ExplorerUi::audioCompare().
   */
  protected function compareItem(?FileInterface $file, TranslatableMarkup $label, string $mime = ''): array {
    if (!$file) {
      return ['label' => $label];
    }
    $mime = $mime ?: (string) $file->getMimeType();
    $format = self::MIME_ALIASES[$mime] ?? NULL;
    foreach (self::FORMATS as $key => [$type]) {
      $format = $type === $mime ? $key : $format;
    }
    $details = array_filter([
      $format ? self::FORMATS[$format][1] : '',
      (string) ByteSizeMarkup::create((int) $file->getSize()),
    ]);
    return [
      'url' => $this->runManager()->fileUrl($file),
      'mime' => $mime,
      'filename' => $file->getFilename(),
      'label' => $label,
      'details' => implode(' · ', $details),
    ];
  }

  /**
   * Returns the MIME type of the original audio of a run.
   *
   * @param array $input
   *   The run input.
   * @param \Drupal\file\FileInterface|null $file
   *   The original file, if it still exists.
   *
   * @return string
   *   The stored type, else the type of the file, else the type its
   *   extension stands for.
   */
  protected function inputMimeType(array $input, ?FileInterface $file): string {
    $mime = (string) ($input['mime'] ?? '') ?: ($file ? (string) $file->getMimeType() : '');
    if ($mime !== '') {
      return $mime;
    }
    $extension = strtolower(pathinfo((string) ($input['filename'] ?? ''), PATHINFO_EXTENSION));
    return self::FORMATS[$extension][0] ?? 'application/octet-stream';
  }

  /**
   * Returns the files of a run, keyed by file ID.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return \Drupal\file\FileInterface[]
   *   The files.
   */
  protected function runFiles(ExplorerRunInterface $run): array {
    $files = [];
    foreach ($run->getFiles() as $file) {
      $files[(int) $file->id()] = $file;
    }
    return $files;
  }

  /**
   * Returns the #states that show an element for one task only.
   *
   * @param string $task
   *   The task.
   *
   * @return array
   *   The states.
   */
  protected function taskState(string $task): array {
    return ['visible' => [':input[name="task"]' => ['value' => $task]]];
  }

  /**
   * Builds a short hint.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $text
   *   The text.
   * @param string $modifier
   *   A class modifier, such as "settings".
   *
   * @return array
   *   The render array.
   */
  protected function hint(string|TranslatableMarkup $text, string $modifier = ''): array {
    $classes = ['aie-audio-to-audio__hint'];
    if ($modifier !== '') {
      $classes[] = 'aie-audio-to-audio__hint--' . $modifier;
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $text,
      '#attributes' => ['class' => $classes],
    ];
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
    return self::importPlainValues($input, ['filename', 'mime', 'provider']);
  }

}
