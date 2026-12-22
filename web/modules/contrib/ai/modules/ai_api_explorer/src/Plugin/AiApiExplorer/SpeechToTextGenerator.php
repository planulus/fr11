<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInput;
use Drupal\ai\Utility\ConstraintOptionsUtility;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\DiffOnlyOutputBuilder;

/**
 * Transcribes audio as text, timed lines or subtitles.
 */
#[AiApiExplorer(
  id: 'speech_to_text_generator',
  title: new TranslatableMarkup('Speech to Text Explorer'),
  description: new TranslatableMarkup('Transcribe audio, get timestamps or subtitles, and check the transcript against what was really said.'),
  operation_types: ['speech_to_text'],
)]
final class SpeechToTextGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'speech-to-text-results';

  /**
   * The response_format values that give each output, in order of preference.
   */
  private const RESPONSE_FORMATS = [
    'text' => ['json', 'text'],
    'timestamps' => ['verbose_json'],
    'srt' => ['srt'],
    'vtt' => ['vtt'],
  ];

  /**
   * What the audio picker takes.
   */
  private const PICKER = [
    '#media_type' => 'audio',
    '#operation_type' => 'speech_to_text',
  ];

  /**
   * The explorer whose audio comes with the text that was spoken.
   */
  private const TEXT_TO_SPEECH = 'text_to_speech_generator';

  /**
   * Longer transcripts are cut in the run title.
   */
  private const TITLE_LENGTH = 240;

  /**
   * Longer texts are not compared word by word, to keep the page fast.
   */
  private const COMPARE_LIMIT = 3000;

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $source = $this->getSourceFromRequest();
    $spoken = $this->recentSpokenTexts();
    $source_text = $source ? $this->spokenText($source['run']) : '';
    $format = (string) ($defaults['format'] ?? 'timestamps');
    $hints = $this->formatHints();

    $form['setup']['audio_title'] = ExplorerUi::sectionTitle($this->t('Audio'));
    $form['setup']['audio'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Audio'),
      '#title_display' => 'invisible',
      '#default_value' => $defaults['fid'] ?? ($source ? (int) $source['file']->id() : NULL),
      '#required' => TRUE,
    ] + self::PICKER;
    $form['setup']['source_run'] = [
      '#type' => 'value',
      '#value' => $source ? ['run' => $source['run']->id(), 'fid' => (int) $source['file']->id()] : NULL,
    ];

    $form['setup']['transcription_title'] = ExplorerUi::sectionTitle($this->t('Transcription'));
    // The Output choice below sets the response format.
    $form['setup']['provider'] = $this->providerElement('speech_to_text', $defaults['provider'] ?? NULL, $this->ownedProviderSettings(['response_format']));
    $form['setup']['format'] = [
      '#type' => 'radios',
      '#title' => $this->t('Output'),
      '#options' => $this->formatLabels(),
      '#default_value' => isset($hints[$format]) ? $format : 'timestamps',
      '#attributes' => [
        'class' => ['aie-seg', 'aie-seg--full'],
        'aria-describedby' => 'aie-speech-to-text-format-hint',
      ],
    ];
    $form['setup']['format_hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $hints[$format] ?? $hints['timestamps'],
      '#attributes' => [
        'id' => 'aie-speech-to-text-format-hint',
        'class' => ['aie-speech-to-text__hint'],
        'data-aie-stt-format-hint' => json_encode(array_map('strval', $hints)),
      ],
    ];

    $form['setup']['check_title'] = ExplorerUi::sectionTitle($this->t('Check the transcript'));
    $form['setup']['expected'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Expected text (optional)'),
      '#placeholder' => $this->t('Paste what was said to compare the transcript word by word.'),
      '#default_value' => $defaults['expected'] ?? $source_text,
      '#rows' => 3,
      '#description' => $this->t('Filled in for you when the audio came from Text to speech.'),
      '#attributes' => [
        'data-aie-stt-expected' => json_encode($spoken, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      ],
    ];
    // A run being edited keeps its own expected text, even an empty one.
    if (!$defaults) {
      $form['setup']['expected']['#attributes']['data-aie-stt-expected-fill'] = '';
    }

    $form['setup']['actions']['run'] = $this->runButton($this->t('Transcribe'), self::RESULTS, $this->t('Transcribing'));
    $form['setup']['foot'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Each run counts against your provider usage.'),
      '#attributes' => ['class' => ['aie-speech-to-text__usage']],
      '#weight' => 1001,
    ];
    $form['#attached']['library'][] = 'ai_api_explorer/explorer.speech_to_text';

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Transcripts show up here, newest first. Click a timestamp to play from there.'));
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
    $requested = (string) $form_state->getValue('format');
    $requested = isset(self::RESPONSE_FORMATS[$requested]) ? $requested : 'text';
    $expected = trim((string) $form_state->getValue('expected'));
    $provider_value = (array) $form_state->getValue('provider');
    $source = $form_state->getValue('source_run');

    $this->executeRun($form_state, [
      'label' => $file instanceof FileInterface ? $file->getFilename() : '',
      'input' => [
        'fid' => $fid,
        'format' => $requested,
        'expected' => $expected,
        'provider' => $provider_value,
      ],
      'source' => is_array($source) && (int) $source['fid'] === $fid ? $source['run'] : NULL,
      'files' => $file instanceof FileInterface ? [$file] : [],
    ], function (ExplorerRunInterface $run) use ($file, $requested, $expected, $provider_value): array {
      // The run card shows these messages to the user, so they are translated.
      $gone = (string) $this->t('The audio file is no longer available. Pick it again.');
      if (!$file instanceof FileInterface) {
        throw new \RuntimeException($gone);
      }
      [$provider, $provider_id, $model_id, $config] = $this->createProviderFromValue($provider_value, 'speech_to_text');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);

      // The Output choice wins over the response format of the configuration.
      $response_format = $this->responseFormat($provider->getAvailableConfiguration('speech_to_text', $model_id), $requested);
      unset($config['response_format']);
      if ($response_format !== NULL) {
        $config['response_format'] = $response_format;
      }
      $provider->setConfiguration($config);
      $format = $response_format === NULL ? 'text' : $this->formatOf($response_format);

      // The file entity can outlive its file, such as after a clean up.
      $binary = file_exists($file->getFileUri()) ? file_get_contents($file->getFileUri()) : FALSE;
      if ($binary === FALSE) {
        throw new \RuntimeException($gone);
      }
      $audio = new AudioFile($binary, (string) $file->getMimeType(), $file->getFilename());
      $response = $provider->speechToText(new SpeechToTextInput($audio), $model_id, ['ai_api_explorer']);
      $normalized = $response->getNormalized();
      $raw = $response->getRawOutput();
      $raw = is_array($raw) ? $raw : [];

      $output = [
        'requested' => $requested,
        'format' => $format,
        'response_format' => $response_format,
        'text' => trim($normalized),
        'segments' => [],
        'subtitles' => '',
        'language' => is_string($raw['language'] ?? NULL) ? $raw['language'] : '',
      ];
      $files = [];
      if ($format === 'timestamps') {
        $output['segments'] = $this->segments($raw['segments'] ?? []);
      }
      elseif ($format === 'srt' || $format === 'vtt') {
        $output['subtitles'] = $normalized;
        $output['text'] = $this->subtitleText($normalized);
        if (trim($normalized) !== '') {
          $name = pathinfo($file->getFilename(), PATHINFO_FILENAME) . '.' . $format;
          $files[] = $this->runManager()->saveFile($normalized, $name, $format === 'srt' ? 'application/x-subrip' : 'text/vtt');
        }
      }
      if ($output['text'] === '' && trim($output['subtitles']) === '') {
        $message = (string) $this->t('The provider returned no transcript.');
        throw new \RuntimeException($message);
      }
      // Compared once and stored, as every card of the page shows it.
      if ($expected !== '') {
        $output['comparison'] = $this->compareWords($expected, $output['text']);
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => $output,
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
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|array|null {
    $text = (string) ($run->getOutput()['text'] ?? '');
    if ($run->getStatus() === ExplorerRunStatus::Error || $text === '') {
      return $run->label() ?: NULL;
    }
    return Unicode::truncate($text, self::TITLE_LENGTH, TRUE, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    $output = $run->getOutput();
    $format = (string) ($output['format'] ?? $run->getInput()['format'] ?? 'text');
    return [
      'text' => $this->t('Text'),
      'timestamps' => $this->t('Timestamps'),
      'srt' => $this->t('SRT subtitles'),
      'vtt' => $this->t('VTT subtitles'),
    ][$format] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = [];
    if ($run->getStatus() !== ExplorerRunStatus::Error && $run->label()) {
      $meta[] = $run->label();
    }
    $meta = array_merge($meta, parent::runMeta($run));
    $output = $run->getOutput();
    $configured = (string) ($this->runProviderConfiguration($run)['language'] ?? '');
    $language = (string) ($output['language'] ?? '');
    if ($language !== '' && $configured === '') {
      $meta[] = $this->t('@language, detected', ['@language' => $this->languageName($language)]);
    }
    elseif ($configured !== '') {
      $meta[] = $this->languageName($configured);
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function runActions(ExplorerRunInterface $run): array {
    $text = (string) ($run->getOutput()['text'] ?? '');
    $actions = [];
    if ($run->getStatus() !== ExplorerRunStatus::Error && $text !== '') {
      $actions['copy'] = ExplorerUi::copyButton($this->t('Copy the transcript'), NULL, $text);
    }
    return $actions + parent::runActions($run);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $input = $run->getInput();
    $format = (string) ($output['format'] ?? 'text');
    $text = (string) ($output['text'] ?? '');
    [$audio, $subtitles_file] = $this->runFiles($run);
    $build = [];

    if ($audio) {
      $build['player'] = ExplorerUi::audio($this->runManager()->fileUrl($audio), (string) $audio->getMimeType(), $audio->getFilename());
    }
    $requested = (string) ($output['requested'] ?? $format);
    if ($requested !== $format) {
      $build['notice'] = ExplorerUi::notice(
        $this->t('This model returns plain text only'),
        $this->t('It has no @format, so this is the plain transcript. Pick another model for @format.', ['@format' => $this->missingFormatLabel($requested)]),
        'info',
      );
    }

    if ($format === 'timestamps' && !empty($output['segments'])) {
      $build['segments'] = $this->buildSegments($output['segments']);
    }
    elseif (($format === 'srt' || $format === 'vtt') && ($output['subtitles'] ?? '') !== '') {
      $build['subtitles'] = $this->buildSubtitles((string) $output['subtitles'], $format, $subtitles_file);
    }
    else {
      if ($format === 'timestamps') {
        $build['notice'] = ExplorerUi::notice($this->t('No timestamps'), $this->t('The provider sent the transcript without timestamps.'), 'info');
      }
      // The title holds short transcripts already.
      if (mb_strlen($text) > self::TITLE_LENGTH || $format !== 'text') {
        $build['text'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => Html::escape($text),
          '#attributes' => ['class' => ['aie-output', 'aie-speech-to-text__transcript']],
        ];
      }
    }

    $expected = (string) ($input['expected'] ?? '');
    if ($expected !== '') {
      // Runs from before the comparison was stored compare here.
      $comparison = array_key_exists('comparison', $output) ? $output['comparison'] : $this->compareWords($expected, $text);
      $build['check'] = $this->buildComparison(is_array($comparison) ? $comparison : NULL);
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $output = $run->getOutput();
    [$audio] = $this->runFiles($run);
    $filename = $audio ? $audio->getFilename() : (string) $run->label();
    $config = $this->runProviderConfiguration($run);
    unset($config['response_format']);
    if (!empty($output['response_format'])) {
      $config['response_format'] = $output['response_format'];
    }
    $code = (new CodeExample())
      ->use(SpeechToTextInput::class)
      ->file(AudioFile::class, $filename ?: 'speech.mp3', $audio ? (string) $audio->getMimeType() : 'audio/mpeg', 'audio')
      ->blank()
      ->provider($run->getProvider(), $config)
      ->line('$output = $provider->speechToText(new SpeechToTextInput($audio), @0, @1);', $run->getModel(), ['my_module'])
      ->blank();
    return match ((string) ($output['format'] ?? 'text')) {
      'timestamps' => $code
        ->comment('The transcript as a string.')
        ->line('$text = $output->getNormalized();')
        ->comment('The timed segments, each with a start, end and text, are in the raw response.')
        ->line("\$segments = \$output->getRawOutput()['segments'] ?? [];")
        ->render(),
      'srt', 'vtt' => $code
        ->comment('For SRT and VTT, the normalized output is the subtitle file.')
        ->line('$subtitles = $output->getNormalized();')
        ->render(),
      default => $code
        ->comment('The transcript as a string.')
        ->line('$text = $output->getNormalized();')
        ->render(),
    };
  }

  /**
   * Builds the timed lines that play the audio from their start.
   *
   * @param array $segments
   *   Segments with a start, end and text.
   *
   * @return array
   *   The render array.
   */
  protected function buildSegments(array $segments): array {
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-speech-to-text__segments'],
        'data-aie-stt-segments' => '',
      ],
    ];
    foreach (array_values($segments) as $delta => $segment) {
      $start = (float) ($segment['start'] ?? 0);
      $end = (float) ($segment['end'] ?? $start);
      $text = (string) ($segment['text'] ?? '');
      $time = $this->clock($start);
      $build[$delta] = [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => Markup::create('<span class="aie-speech-to-text__time">' . $time . ' – ' . $this->clock($end) . '</span><span class="aie-speech-to-text__line">' . Html::escape($text) . '</span>'),
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-speech-to-text__segment'],
          'data-aie-stt-start' => (string) $start,
          'data-aie-stt-end' => (string) $end,
          // Attributes are escaped when rendered, so they get the plain text.
          'aria-label' => Html::decodeEntities((string) $this->t('Play from @time: @text', [
            '@time' => $time,
            '@text' => $text,
          ])),
        ],
      ];
    }
    return $build;
  }

  /**
   * Builds a subtitle file with its download.
   *
   * @param string $subtitles
   *   The SRT or VTT text.
   * @param string $format
   *   Either srt or vtt.
   * @param \Drupal\file\FileInterface|null $file
   *   The saved subtitle file, if any.
   *
   * @return array
   *   The render array.
   */
  protected function buildSubtitles(string $subtitles, string $format, ?FileInterface $file): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-speech-to-text__file']],
      'code' => ExplorerUi::code(rtrim($subtitles), strtoupper($format)),
      'actions' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-speech-to-text__file-actions']],
      ],
    ];
    if ($file) {
      $build['actions']['download'] = ExplorerUi::linkButton(
        $this->t('Download .@extension', ['@extension' => $format]),
        $this->runManager()->fileUrl($file),
        'download',
        ['aie-btn--sm'],
        ['download' => $file->getFilename()],
      );
    }
    $build['actions']['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => $this->t('Shown as a file, so the line breaks and timings stay intact.'),
      '#attributes' => ['class' => ['aie-speech-to-text__hint']],
    ];
    return $build;
  }

  /**
   * Builds the word by word comparison with the expected text.
   *
   * @param array|null $comparison
   *   The comparison from compareWords(), or NULL when the texts are too
   *   long to compare.
   *
   * @return array
   *   The render array.
   */
  protected function buildComparison(?array $comparison): array {
    if ($comparison === NULL) {
      return [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The texts are too long to compare word by word (over @limit words).', ['@limit' => number_format(self::COMPARE_LIMIT)]),
        '#attributes' => ['class' => ['aie-speech-to-text__hint']],
      ];
    }
    $total = $comparison['total'];
    $errors = $comparison['errors'];
    $ok = $errors === 0;
    $summary = $ok
      ? $this->formatPlural($total, 'Matches the expected text: no word differs.', 'Matches the expected text: 0 of @count words differ.')
      : $this->formatPlural($errors, '1 word differs from the expected text (@total words, @percent% match).', '@count words differ from the expected text (@total words, @percent% match).', [
        '@total' => $total,
        '@percent' => max(0, (int) floor(100 * (1 - $errors / max(1, $total)))),
      ]);
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-speech-to-text__check']],
      'summary' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => Markup::create(ExplorerUi::icon($ok ? 'check' : 'warning', 16) . '<span>' . Html::escape((string) $summary) . '</span>'),
        '#attributes' => [
          'class' => [
            'aie-speech-to-text__acc',
            $ok ? 'aie-speech-to-text__acc--ok' : 'aie-speech-to-text__acc--diff',
          ],
        ],
      ],
    ];
    if (!$ok) {
      $missing = Html::escape((string) $this->t('expected:'));
      $extra = Html::escape((string) $this->t('heard:'));
      $words = [];
      foreach ($comparison['words'] as [$type, $word]) {
        $words[] = match ($type) {
          'missing' => '<del class="aie-speech-to-text__missing"><span class="aie-sr">' . $missing . ' </span>' . Html::escape($word) . '</del>',
          'extra' => '<ins class="aie-speech-to-text__extra"><span class="aie-sr">' . $extra . ' </span>' . Html::escape($word) . '</ins>',
          default => Html::escape($word),
        };
      }
      $build['diff'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => Markup::create(implode(' ', $words)),
        '#attributes' => ['class' => ['aie-speech-to-text__diff']],
      ];
      $build['legend'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('<del>Struck through</del>: expected, not heard. <ins>Marked</ins>: heard, not expected. Case and punctuation are ignored.'),
        '#attributes' => ['class' => ['aie-speech-to-text__hint', 'aie-speech-to-text__legend']],
      ];
    }
    return $build;
  }

  /**
   * Compares two texts word by word, ignoring case and punctuation.
   *
   * @param string $expected
   *   What was said.
   * @param string $transcript
   *   What the provider heard.
   *
   * @return array|null
   *   The words of both texts in order, each with its type (same, missing
   *   or extra), the number of expected words and the word errors, or NULL
   *   when the texts are too long.
   */
  protected function compareWords(string $expected, string $transcript): ?array {
    $from = $this->words($expected);
    $to = $this->words($transcript);
    if (count($from) > self::COMPARE_LIMIT || count($to) > self::COMPARE_LIMIT) {
      return NULL;
    }
    $diff = (new Differ(new DiffOnlyOutputBuilder('')))->diffToArray(array_column($from, 'key'), array_column($to, 'key'));
    $words = [];
    $errors = $missing = $extra = 0;
    $i = $j = 0;
    foreach ($diff as [, $type]) {
      if ($type === Differ::OLD && isset($to[$j])) {
        // A substitution counts once: the larger side of each change.
        $errors += max($missing, $extra);
        $missing = $extra = 0;
        $words[] = ['same', $to[$j]['word']];
        $i++;
        $j++;
      }
      elseif ($type === Differ::REMOVED && isset($from[$i])) {
        $words[] = ['missing', $from[$i]['word']];
        $missing++;
        $i++;
      }
      elseif ($type === Differ::ADDED && isset($to[$j])) {
        $words[] = ['extra', $to[$j]['word']];
        $extra++;
        $j++;
      }
    }
    $errors += max($missing, $extra);
    return ['words' => $words, 'total' => count($from), 'errors' => $errors];
  }

  /**
   * Splits a text into words with a key for comparing them.
   *
   * @param string $text
   *   The text.
   *
   * @return array
   *   Arrays with the word as written and its key: lower case, without
   *   punctuation. Words that are only punctuation are left out.
   */
  protected function words(string $text): array {
    $words = [];
    foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
      $key = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $word));
      if ($key !== '') {
        $words[] = ['word' => $word, 'key' => $key];
      }
    }
    return $words;
  }

  /**
   * Picks the response_format value for an output, as the model allows.
   *
   * @param array $schema
   *   The configuration the model offers.
   * @param string $format
   *   The output: text, timestamps, srt or vtt.
   *
   * @return string|null
   *   The response_format value, or NULL when the model has no such option.
   */
  protected function responseFormat(array $schema, string $format): ?string {
    if (!isset($schema['response_format'])) {
      return NULL;
    }
    $options = $schema['response_format']['constraints']['options'] ?? NULL;
    if (is_array($options)) {
      $options = ConstraintOptionsUtility::getAllowedValues($options, $schema['response_format']['type'] ?? NULL);
    }
    foreach (self::RESPONSE_FORMATS[$format] ?? [] as $candidate) {
      if (!is_array($options) || in_array($candidate, $options, TRUE)) {
        return $candidate;
      }
    }
    // A model without the asked output still gives text.
    return $format === 'text' ? NULL : $this->responseFormat($schema, 'text');
  }

  /**
   * Returns the output a response_format value gives.
   */
  protected function formatOf(string $response_format): string {
    foreach (self::RESPONSE_FORMATS as $format => $values) {
      if (in_array($response_format, $values, TRUE)) {
        return $format;
      }
    }
    return 'text';
  }

  /**
   * Returns the labels of the outputs.
   *
   * @return array
   *   Labels keyed by output.
   */
  protected function formatLabels(): array {
    return [
      'text' => $this->t('Text'),
      'timestamps' => $this->t('Timestamps'),
      'srt' => $this->t('SRT'),
      'vtt' => $this->t('VTT'),
    ];
  }

  /**
   * Returns an output for a sentence, such as "SRT subtitles".
   */
  protected function missingFormatLabel(string $format): TranslatableMarkup {
    return match ($format) {
      'srt' => $this->t('SRT subtitles'),
      'vtt' => $this->t('VTT subtitles'),
      default => $this->t('timestamps'),
    };
  }

  /**
   * Returns what each output gives, for the hint below the choice.
   *
   * @return array
   *   Hints keyed by output.
   */
  protected function formatHints(): array {
    return [
      'text' => $this->t('The plain transcript.'),
      'timestamps' => $this->t('The transcript in timed lines, so you can jump to any line.'),
      'srt' => $this->t('A subtitle file you can download and attach to a video.'),
      'vtt' => $this->t('A WebVTT subtitle file for the HTML video track element.'),
    ];
  }

  /**
   * Keeps the start, end and text of the segments of a raw response.
   *
   * @param mixed $segments
   *   The segments, as OpenAI compatible providers return them.
   *
   * @return array
   *   Segments with a start and end in seconds and the text.
   */
  protected function segments(mixed $segments): array {
    $result = [];
    foreach (is_array($segments) ? $segments : [] as $segment) {
      if (!is_array($segment) || !is_numeric($segment['start'] ?? NULL) || trim((string) ($segment['text'] ?? '')) === '') {
        continue;
      }
      $start = (float) $segment['start'];
      $result[] = [
        'start' => round($start, 2),
        'end' => round(is_numeric($segment['end'] ?? NULL) ? (float) $segment['end'] : $start, 2),
        'text' => trim((string) $segment['text']),
      ];
    }
    return $result;
  }

  /**
   * Returns the spoken text of SRT or VTT subtitles.
   *
   * @param string $subtitles
   *   The subtitle file.
   *
   * @return string
   *   The text of the cues, without numbers, timings and cue tags.
   */
  protected function subtitleText(string $subtitles): string {
    $texts = [];
    foreach (preg_split('/\R\s*\R/u', trim($subtitles)) ?: [] as $block) {
      $lines = preg_split('/\R/u', trim($block)) ?: [];
      // Headers and notes have no timing line; a cue's text follows it.
      foreach ($lines as $delta => $line) {
        if (str_contains($line, '-->')) {
          // Only the cue tags of SRT and VTT go: strip_tags() would drop the
          // rest of a cue after a "<" that starts no tag, as in "3<4".
          $text = implode(' ', array_map('trim', array_slice($lines, $delta + 1)));
          $texts[] = trim((string) preg_replace('/<\/?(?:(?:b|i|u|c|ruby|rt)(?:\.[\w-]+)*|(?:v|lang|font)(?:\.[\w-]+)*(?:\s[^<>]*)?)>|<(?:\d+:)?\d{2}:\d{2}\.\d{3}>/iu', '', $text));
          break;
        }
      }
    }
    return trim(implode(' ', array_filter($texts)));
  }

  /**
   * Returns the audio and the subtitle file of a run.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   The audio file and the subtitle file, each or NULL.
   */
  protected function runFiles(ExplorerRunInterface $run): array {
    $audio = $subtitles = NULL;
    foreach ($run->getFiles() as $file) {
      $mime = (string) $file->getMimeType();
      if (!$audio && (str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/'))) {
        $audio = $file;
      }
      elseif (!$subtitles && in_array($mime, ['application/x-subrip', 'text/vtt'], TRUE)) {
        $subtitles = $file;
      }
    }
    return [$audio, $subtitles];
  }

  /**
   * Returns what was said in the user's recent audio, by picker choice.
   *
   * Audio from Text to speech comes with its text, and audio checked here
   * before with the expected text of that run.
   *
   * @return array
   *   Texts keyed by the picker choice of their audio, such as "recent:12".
   */
  protected function recentSpokenTexts(): array {
    $texts = [];
    foreach ([self::TEXT_TO_SPEECH, $this->getPluginId()] as $explorer) {
      // Oldest first, so the newest run of a file wins.
      foreach (array_reverse($this->runManager()->getRuns($explorer)) as $run) {
        $text = $this->spokenText($run);
        foreach ($text !== '' ? $run->getFiles() : [] as $file) {
          // The files the picker offers: MP4 and WebM count as video.
          if (ExplorerFile::accepts($file, self::PICKER)) {
            $texts['recent:' . $file->id()] = $text;
          }
        }
      }
    }
    return $texts;
  }

  /**
   * Returns what was said in the audio of a run.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   A run of Text to speech or of this explorer.
   *
   * @return string
   *   The spoken text or the expected text, or an empty string.
   */
  protected function spokenText(ExplorerRunInterface $run): string {
    $input = $run->getInput();
    $text = match ($run->getExplorer()) {
      self::TEXT_TO_SPEECH => $input['text'] ?? $run->label(),
      $this->getPluginId() => $input['expected'] ?? '',
      default => '',
    };
    return is_string($text) ? trim($text) : '';
  }

  /**
   * Returns the name of a language code or name, such as "english".
   */
  protected function languageName(string $language): string {
    $list = LanguageManager::getStandardLanguageList();
    $code = strtolower($language);
    return $list[$code][0] ?? $list[strtok($code, '-_') ?: $code][0] ?? ucfirst($language);
  }

  /**
   * Formats seconds as m:ss, or h:mm:ss from an hour.
   */
  protected function clock(float $seconds): string {
    $seconds = max(0, (int) floor($seconds));
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    return $hours ? sprintf('%d:%02d:%02d', $hours, $minutes, $seconds % 60) : sprintf('%d:%02d', $minutes, $seconds % 60);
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
