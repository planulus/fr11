<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Plugin\AiApiExplorer;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\GenericType\FileBaseInterface;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ImageAndAudioToVideo\ImageAndAudioToVideoInput;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;
use Drupal\ai_api_explorer\CodeExample\CodeExample;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;

/**
 * Turns an image and an audio track into a video.
 */
#[AiApiExplorer(
  id: 'image_and_audio_to_video_generator',
  title: new TranslatableMarkup('Image and Audio to Video Explorer'),
  description: new TranslatableMarkup('Turn a still image and a voice track into a short video, for example a talking presenter or an animated poster.'),
  operation_types: ['image_and_audio_to_video'],
)]
final class ImageAndAudioToVideoGenerator extends AiApiExplorerPluginBase {

  /**
   * The ID of the results region.
   */
  private const RESULTS = 'image-and-audio-to-video-results';

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = $this->buildLayout($form, self::RESULTS);
    $defaults = $this->getEditedRunInput($form_state);
    $source = $this->getSourceFromRequest();
    // "Use as source" fills the input that takes the kind of file it sent.
    $source_kind = $source ? $this->fileKind($source['file']) : NULL;
    $source_fid = $source && !$defaults ? (int) $source['file']->id() : NULL;

    $form['setup']['image_title'] = ExplorerUi::sectionTitle($this->t('Image'));
    $form['setup']['image'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Image'),
      '#title_display' => 'invisible',
      '#media_type' => 'image',
      '#operation_type' => 'image_and_audio_to_video',
      '#default_value' => $defaults['image_fid'] ?? ($source_kind === 'image' ? $source_fid : NULL),
      '#description' => $this->t('The video takes the shape of the image.'),
      '#required' => TRUE,
      '#attributes' => ['data-aie-iav-input' => 'image'],
    ];

    $form['setup']['audio_title'] = ExplorerUi::sectionTitle($this->t('Audio'));
    $form['setup']['audio'] = [
      '#type' => 'ai_api_explorer_file',
      '#title' => $this->t('Audio'),
      '#title_display' => 'invisible',
      '#media_type' => 'audio',
      '#operation_type' => 'image_and_audio_to_video',
      '#default_value' => $defaults['audio_fid'] ?? ($source_kind === 'audio' ? $source_fid : NULL),
      '#description' => $this->t('The video lasts as long as the audio. Use the audio of a Text to speech run or upload one.'),
      '#required' => TRUE,
      '#attributes' => ['data-aie-iav-input' => 'audio'],
    ];
    $form['setup']['source_run'] = [
      '#type' => 'value',
      '#value' => $source_fid ? ['run' => $source['run']->id(), 'fid' => $source_fid] : NULL,
    ];

    $form['setup']['output_title'] = ExplorerUi::sectionTitle($this->t('Output'));
    $form['setup']['output'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-image-and-audio-to-video__out'],
        'data-aie-iav-out' => '',
        'aria-live' => 'polite',
      ],
      'shape' => $this->outputLine($this->t('Shape'), $this->t('from the image'), 'shape'),
      'length' => $this->outputLine($this->t('Length'), $this->t('from the audio'), 'length'),
    ];
    $form['setup']['provider'] = $this->providerElement('image_and_audio_to_video', $defaults['provider'] ?? NULL);

    $form['setup']['actions']['run'] = $this->runButton($this->t('Generate video'), self::RESULTS, $this->t('Rendering video'));
    $form['setup']['actions']['hint'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Video takes a while. Keep this page open until it shows up.'),
      '#attributes' => ['class' => ['aie-image-and-audio-to-video__hint']],
    ];

    $form['results'] = $this->buildRunResults($form['results'], $form_state, $this->t('Pick an image and audio, then generate. The video shows up here.'));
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
    $image_fid = (int) ($form_state->getValue(['image', 'fid']) ?? 0);
    $audio_fid = (int) ($form_state->getValue(['audio', 'fid']) ?? 0);
    $image_file = $image_fid ? $this->fileStorage()->load($image_fid) : NULL;
    $audio_file = $audio_fid ? $this->fileStorage()->load($audio_fid) : NULL;
    $provider_value = (array) $form_state->getValue('provider');
    $source = $form_state->getValue('source_run');
    $label = '';
    if ($image_file instanceof FileInterface && $audio_file instanceof FileInterface) {
      // The card escapes the label, so it is stored as plain text.
      $label = Html::decodeEntities((string) $this->t('@image with @audio', [
        '@image' => $image_file->getFilename(),
        '@audio' => $audio_file->getFilename(),
      ]));
    }

    $this->executeRun($form_state, [
      'label' => $label,
      'input' => [
        'image_fid' => $image_fid,
        'audio_fid' => $audio_fid,
        'provider' => $provider_value,
      ],
      'source' => is_array($source) && in_array((int) $source['fid'], [$image_fid, $audio_fid], TRUE) ? $source['run'] : NULL,
      'files' => array_values(array_filter([$image_file, $audio_file], fn ($file) => $file instanceof FileInterface)),
    ], function (ExplorerRunInterface $run) use ($image_file, $audio_file, $provider_value): array {
      // The run card shows these messages to the user, so they are
      // translated.
      if (!$image_file instanceof FileInterface || !$audio_file instanceof FileInterface) {
        $message = (string) $this->t('The image or the audio is no longer available. Pick it again.');
        throw new \RuntimeException($message);
      }
      [$provider, $provider_id, $model_id] = $this->createProviderFromValue($provider_value, 'image_and_audio_to_video');
      $run->set('provider', $provider_id);
      $run->set('model', $model_id);
      $image = ExplorerFile::toOperationFile($image_file);
      $audio = ExplorerFile::toOperationFile($audio_file);
      if (!$image instanceof ImageFile) {
        $message = (string) $this->t('The image is not an image file. Pick another one.');
        throw new \RuntimeException($message);
      }
      if (!$audio instanceof AudioFile) {
        $message = (string) $this->t('The audio is not an audio file. Pick another one.');
        throw new \RuntimeException($message);
      }
      $size = @getimagesizefromstring($image->getBinary());

      $output = $provider->imageAndAudioToVideo(new ImageAndAudioToVideoInput($image, $audio), $model_id, ['ai_api_explorer']);
      // Providers return a list of video files; each one is saved on its own.
      $videos = [];
      $files = [];
      foreach (array_values($output->getNormalized()) as $index => $video) {
        if (!$video instanceof FileBaseInterface || $video->getBinary() === '') {
          continue;
        }
        $mime = ExplorerUi::videoMimeType((string) $video->getMimeType(), $video->getFilename(), fn (): string => (string) $video->getBinary());
        $file = $this->runManager()->saveFile($video->getBinary(), ExplorerUi::videoFilename($video->getFilename(), $mime, $image_file->getFilename(), $index), $mime);
        $files[] = $file;
        $videos[] = [
          'fid' => (int) $file->id(),
          'mime' => $mime,
          'bytes' => strlen($video->getBinary()),
        ];
      }
      if (!$videos) {
        $message = (string) $this->t('The provider returned no video.');
        throw new \RuntimeException($message);
      }
      return [
        'provider' => $provider_id,
        'model' => $model_id,
        'output' => [
          'image' => [
            'name' => $image_file->getFilename(),
            'width' => $size ? (int) $size[0] : 0,
            'height' => $size ? (int) $size[1] : 0,
          ],
          'audio' => [
            'name' => $audio_file->getFilename(),
          ],
          'videos' => $videos,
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
    if ($run->getStatus() === ExplorerRunStatus::Error) {
      return NULL;
    }
    return $this->formatPlural(count($run->getOutput()['videos'] ?? []), 'Video', '@count videos');
  }

  /**
   * {@inheritdoc}
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = parent::runMeta($run);
    $video = $run->getOutput()['videos'][0] ?? NULL;
    if (is_array($video) && !empty($video['mime'])) {
      $meta[] = (string) $this->t('@type · @size', [
        '@type' => ExplorerUi::videoTypeLabel((string) $video['mime']),
        '@size' => ByteSizeMarkup::create((int) ($video['bytes'] ?? 0)),
      ]);
    }
    return $meta;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    $output = $run->getOutput();
    $input = $run->getInput();
    $image = $this->runFile($run, (int) ($input['image_fid'] ?? 0));
    $audio = $this->runFile($run, (int) ($input['audio_fid'] ?? 0));
    $image_name = $image ? $image->getFilename() : (string) ($output['image']['name'] ?? '');
    $audio_name = $audio ? $audio->getFilename() : (string) ($output['audio']['name'] ?? '');
    $width = (int) ($output['image']['width'] ?? 0);
    $height = (int) ($output['image']['height'] ?? 0);

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-image-and-audio-to-video__run']],
      'videos' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-image-and-audio-to-video__videos']],
      ],
      'inputs' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-image-and-audio-to-video__inputs']],
        'image' => $this->inputRow($image, $image_name, 'image', $width, $height),
        'audio' => $this->inputRow($audio, $audio_name, 'audio'),
      ],
    ];
    $label = Html::decodeEntities((string) $this->t('Video made from @image and @audio', [
      '@image' => $image_name,
      '@audio' => $audio_name,
    ]));
    foreach ($output['videos'] ?? [] as $delta => $video) {
      $file = $this->runFile($run, (int) ($video['fid'] ?? 0));
      $build['videos'][$delta] = $file
        ? ExplorerUi::video($this->runManager()->fileUrl($file), (string) ($video['mime'] ?? $file->getMimeType()), $file->getFilename(), $label, $width, $height)
        : ExplorerUi::notice($this->t('The video is no longer available'), $this->t('Its file was removed. Run it again to get a new one.'), 'info');
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    $input = $run->getInput();
    $output = $run->getOutput();
    $image = $this->runFile($run, (int) ($input['image_fid'] ?? 0));
    $audio = $this->runFile($run, (int) ($input['audio_fid'] ?? 0));
    $video = $this->runFile($run, (int) ($output['videos'][0]['fid'] ?? 0));
    return (new CodeExample())
      ->use(ImageAndAudioToVideoInput::class)
      ->provider($run->getProvider(), $this->runProviderConfiguration($run))
      ->file(ImageFile::class, $image ? $image->getFilename() : (string) ($output['image']['name'] ?? 'image.png'), $image ? (string) $image->getMimeType() : 'image/png', 'image')
      ->file(AudioFile::class, $audio ? $audio->getFilename() : (string) ($output['audio']['name'] ?? 'audio.mp3'), $audio ? (string) $audio->getMimeType() : 'audio/mpeg', 'audio')
      ->line('$input = new ImageAndAudioToVideoInput($image, $audio);')
      ->line('$output = $provider->imageAndAudioToVideo($input, @0, @1);', $run->getModel(), ['my_module'])
      ->blank()
      ->comment('Each item is a \Drupal\ai\OperationType\GenericType\VideoFile.')
      ->line('$video = $output->getNormalized()[0];')
      ->line('$file = $video->getAsFileEntity(@0, @1);', 'public://ai-video/', $video ? $video->getFilename() : 'video.mp4')
      ->blank()
      ->comment('The response exactly as the provider sent it.')
      ->line('$raw = $output->getRawOutput();')
      ->render();
  }

  /**
   * Builds the row of one input of a run: the image or the audio.
   *
   * @param \Drupal\file\FileInterface|null $file
   *   The file, or NULL when it is gone.
   * @param string $name
   *   The file name.
   * @param string $kind
   *   Image or audio.
   * @param int $width
   *   The width of the image, or 0.
   * @param int $height
   *   The height of the image, or 0.
   *
   * @return array
   *   The render array.
   */
  protected function inputRow(?FileInterface $file, string $name, string $kind, int $width = 0, int $height = 0): array {
    $row = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-image-and-audio-to-video__input', 'aie-image-and-audio-to-video__input--' . $kind],
      ],
    ];
    $size = $width && $height ? $width . ' × ' . $height : '';
    if ($file && $kind === 'image') {
      $row['image'] = ExplorerUi::image($this->runManager()->fileUrl($file), $name, [
        'width' => $width ?: NULL,
        'height' => $height ?: NULL,
        'filename' => $file->getFilename(),
        'title' => $this->t('The image of the video'),
        'details' => $size !== '' ? [(string) $this->t('Size') => $size] : [],
        'uri' => $file->getFileUri(),
      ]);
      return $row;
    }
    if ($file) {
      $row['player'] = ExplorerUi::audio($this->runManager()->fileUrl($file), (string) $file->getMimeType(), $file->getFilename(), $name);
      return $row;
    }
    $row['icon'] = [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => ExplorerUi::icon($kind === 'image' ? 'image' : 'audio', 18),
      '#attributes' => ['class' => ['aie-image-and-audio-to-video__icon']],
    ];
    $row['text'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create('<b>' . Html::escape($name) . '</b>'
        . ($size !== '' ? '<span>' . Html::escape($size) . '</span>' : '')
        . '<span>' . Html::escape((string) $this->t('No longer available')) . '</span>'),
      '#attributes' => ['class' => ['aie-image-and-audio-to-video__input-text']],
    ];
    return $row;
  }

  /**
   * Builds one line of the output summary, which the script fills in.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The label, such as "Shape".
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $value
   *   The value until a file is picked.
   * @param string $key
   *   The key the script finds the value by.
   *
   * @return array
   *   The render array.
   */
  protected function outputLine(TranslatableMarkup $label, TranslatableMarkup $value, string $key): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => Markup::create('<span>' . Html::escape((string) $label) . '</span> <b data-aie-iav-' . $key . '>' . Html::escape((string) $value) . '</b>'),
      '#attributes' => ['class' => ['aie-image-and-audio-to-video__out-line']],
    ];
  }

  /**
   * Returns whether a file is an image or audio, or NULL for neither.
   */
  protected function fileKind(FileInterface $file): ?string {
    $mime = (string) $file->getMimeType();
    return match (TRUE) {
      str_starts_with($mime, 'image/') => 'image',
      str_starts_with($mime, 'audio/') => 'audio',
      default => NULL,
    };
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
    return ['image_fid' => 'image', 'audio_fid' => 'audio'];
  }

  /**
   * {@inheritdoc}
   */
  protected function importInput(array $input): array {
    return self::importPlainValues($input, ['provider']);
  }

}
