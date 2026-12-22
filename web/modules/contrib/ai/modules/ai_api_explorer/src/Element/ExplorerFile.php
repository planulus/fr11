<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Element;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Attribute\FormElement;
use Drupal\Core\Render\Element\FormElementBase;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\GenericType\FileBaseInterface;
use Drupal\ai\OperationType\GenericType\GenericFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\GenericType\VideoFile;
use Drupal\ai_api_explorer\Controller\ExplorerRunController;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\media_library\MediaLibraryState;
use Drupal\media_library\MediaLibraryUiBuilder;

/**
 * Picks an explorer input file: a recent result, a media item or an upload.
 *
 * Usage:
 * @code
 * $form['setup']['image'] = [
 *   '#type' => 'ai_api_explorer_file',
 *   '#title' => $this->t('Source image'),
 *   '#media_type' => 'image',
 *   '#extensions' => 'png jpg jpeg webp',
 *   '#default_value' => $fid,
 * ];
 * @endcode
 *
 * The value is an array with the file ID (fid) and where it came from
 * (source: recent, media or upload). Recent results are the current user's
 * own explorer runs; media items must be viewable by them.
 *
 * Properties:
 * - #media_type: image, audio or video.
 * - #operation_type: The operation type the file is for, such as
 *   speech_to_text. It sets the accepted extensions.
 * - #extensions: Space separated extensions the file may have. Overrides
 *   those of the operation type. Every source keeps to them.
 * - #recent: Whether to offer recent results. Defaults to TRUE.
 * - #media: Whether to offer media items when Media is on. Defaults to TRUE.
 *   With Media Library on, items are picked in the media library.
 * - #default_value: A file ID to start with, such as from "Use as source".
 *   A required element without one takes the ?file= query parameter, so
 *   "Use as source" also works for runs that were not stored. Only a file
 *   stored by the explorers is taken from the query.
 */
#[FormElement('ai_api_explorer_file')]
class ExplorerFile extends FormElementBase {

  /**
   * The media library opener service of the picker.
   */
  public const MEDIA_LIBRARY_OPENER = 'ai_api_explorer.media_library_opener';

  /**
   * Video containers that may also hold audio only.
   *
   * Drupal guesses MP4 and WebM as video, but speech to text takes them.
   */
  public const AUDIO_CONTAINERS = ['mp4', 'webm'];

  /**
   * Extensions a file may have by media type, when nothing else is set.
   */
  public const EXTENSIONS = [
    'image' => 'png jpg jpeg webp gif',
    'audio' => 'mp3 m4a wav ogg flac webm',
    'video' => 'mp4 webm mov',
  ];

  /**
   * Extensions the operation types take, by media type.
   */
  public const OPERATION_EXTENSIONS = [
    'audio_to_audio' => ['audio' => 'mp3 m4a mp4 wav flac webm ogg'],
    'decision' => ['image' => 'png jpg jpeg webp gif'],
    'image_and_audio_to_video' => ['image' => 'png jpg jpeg webp', 'audio' => 'mp3 wav m4a'],
    'image_classification' => ['image' => 'png jpg jpeg webp'],
    'image_to_image' => ['image' => 'png jpg jpeg webp'],
    'image_to_video' => ['image' => 'png jpg jpeg webp'],
    'object_detection' => ['image' => 'png jpg jpeg webp'],
    'speech_to_speech' => ['audio' => 'mp3 m4a mp4 wav webm ogg flac'],
    'speech_to_text' => ['audio' => 'mp3 m4a mp4 wav webm ogg flac'],
  ];

  /**
   * {@inheritdoc}
   */
  public function getInfo(): array {
    return [
      '#input' => TRUE,
      '#tree' => TRUE,
      '#media_type' => 'image',
      '#operation_type' => NULL,
      '#extensions' => NULL,
      '#recent' => TRUE,
      '#media' => TRUE,
      '#process' => [
        [static::class, 'processFile'],
      ],
      '#element_validate' => [
        [static::class, 'validateFile'],
      ],
      '#theme_wrappers' => ['fieldset'],
      '#attached' => ['library' => ['ai_api_explorer/file']],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function valueCallback(&$element, $input, FormStateInterface $form_state) {
    if ($input === FALSE) {
      return ['fid' => $element['#default_value'] ?? NULL, 'source' => NULL];
    }
    return $input;
  }

  /**
   * Builds the choices: recent results, media and upload.
   */
  public static function processFile(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    $run_manager = \Drupal::service('ai_api_explorer.run_manager');
    $media_type = $element['#media_type'];
    $extensions = static::extensions($element);
    $element['#attributes']['class'][] = 'aie-file';
    $element['#attributes']['data-aie-file'] = '';
    $element['#cache']['contexts'][] = 'url.query_args:file';
    $default_fid = (int) ($element['#default_value'] ?? 0) ?: static::fileFromQuery($element);

    $options = [];
    $previews = [];
    // An optional file must be easy to leave out, also when there are
    // recent files to pick.
    if (empty($element['#required'])) {
      $options['none'] = (string) new TranslatableMarkup('No file');
    }
    if ($element['#recent']) {
      // MP4 and WebM can hold audio only, but Drupal takes them for video;
      // accepts() keeps the ones the picker takes.
      $prefixes = $media_type === 'audio' ? ['audio/', 'video/'] : [$media_type . '/'];
      $recent = array_filter($run_manager->getRecentFiles($prefixes), fn (array $item) => static::accepts($item['file'], $element));
      $found = FALSE;
      foreach ($recent as $item) {
        $found = $found || (int) $item['file']->id() === $default_fid;
      }
      // A file picked through "Use as source" may be older than the list,
      // or come from a run that was not stored.
      if ($default_fid && !$found && ($file = static::loadOwnFile($default_fid)) && static::accepts($file, $element)) {
        array_unshift($recent, ['file' => $file, 'run' => NULL]);
      }
      foreach ($recent as $item) {
        $file = $item['file'];
        $key = 'recent:' . $file->id();
        $explorer = $item['run'] ? static::explorerLabel($item['run']->getExplorer()) : '';
        $previews[$key] = static::previewData($file, $explorer);
        $options[$key] = static::thumbnailLabel($file, $previews[$key]['url'], $explorer);
      }
    }
    $options['upload'] = (string) new TranslatableMarkup('Upload a file');
    $media_on = $element['#media'] && \Drupal::moduleHandler()->moduleExists('media');
    $bundles = $media_on ? static::mediaBundles($media_type) : [];
    if ($bundles) {
      $options['media'] = (string) new TranslatableMarkup('Media library');
    }

    $value = $element['#value'] ?? [];
    // Array keys are strings here: PHP 8.5 deprecates NULL as an offset.
    $choice = is_scalar($value['choice'] ?? NULL) ? (string) $value['choice'] : '';
    if (!isset($options[$choice])) {
      $default = $default_fid ? 'recent:' . $default_fid : '';
      $choice = isset($options[$default]) ? $default : array_key_first($options);
    }

    $element['choice'] = [
      '#type' => 'radios',
      '#title' => new TranslatableMarkup('Where the file comes from'),
      '#title_display' => 'invisible',
      '#options' => $options,
      '#default_value' => $choice,
      '#attributes' => ['class' => ['aie-file__choices']],
      '#after_build' => [[static::class, 'markRecentOptions']],
      '#aie_previews' => $previews,
    ];
    $element['upload'] = [
      '#type' => 'managed_file',
      '#title' => new TranslatableMarkup('Upload a file'),
      '#title_display' => 'invisible',
      '#upload_location' => $run_manager->getDirectory() . '/uploads',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => $extensions],
      ],
      // So the browser's file dialog offers only these.
      '#accept' => '.' . str_replace(' ', ',.', $extensions),
      '#description' => new TranslatableMarkup('Accepted: @extensions.', ['@extensions' => static::extensionsLabel($extensions)]),
      // The managed file element uses its own prefix and suffix.
      '#wrapper_attributes' => ['data-aie-file-part' => 'upload'],
      '#attributes' => ['class' => ['aie-file__upload']],
      '#after_build' => [[static::class, 'addUploadPreview']],
    ];
    if ($bundles && static::hasMediaLibrary()) {
      $element += static::mediaLibraryPart($element, $bundles, $value['media'] ?? NULL);
    }
    elseif ($bundles) {
      $element['media'] = [
        '#type' => 'entity_autocomplete',
        '#title' => new TranslatableMarkup('Media item'),
        '#target_type' => 'media',
        '#selection_settings' => ['target_bundles' => $bundles],
        '#wrapper_attributes' => ['data-aie-file-part' => 'media'],
      ];
    }
    elseif ($media_on) {
      $element['media_off'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => new TranslatableMarkup('The media library is not available because no media type holds @type files.', ['@type' => $media_type]),
        '#attributes' => ['class' => ['aie-file__note']],
      ];
    }
    elseif ($element['#media']) {
      $element['media_off'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => new TranslatableMarkup('The media library is not available because Media is off on this site.'),
        '#attributes' => ['class' => ['aie-file__note']],
      ];
    }
    return $element;
  }

  /**
   * Builds the media part: a button that opens the media library.
   *
   * @param array $element
   *   The picker element.
   * @param string[] $bundles
   *   The media types to offer.
   * @param mixed $media_id
   *   The media item picked so far, if any.
   *
   * @return array
   *   The media part and its hidden value.
   */
  protected static function mediaLibraryPart(array $element, array $bundles, mixed $media_id): array {
    $id = $element['#id'] ?? Html::getId(implode('-', $element['#parents']));
    // The opener refuses items whose file the picker does not accept.
    $state = MediaLibraryState::create(static::MEDIA_LIBRARY_OPENER, array_values($bundles), reset($bundles), 1, [
      'field_id' => $id,
      'media_type' => $element['#media_type'],
      'extensions' => static::extensions($element),
    ]);
    $part = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-file__media'],
        'data-aie-file-part' => 'media',
        'data-aie-file-media' => $id,
      ],
      // Messages of the media library, such as a refused item, show here.
      'messages' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['aie-file__messages'],
          'data-aie-file-messages' => $id,
        ],
        '#weight' => 10,
      ],
      'open' => [
        '#type' => 'link',
        '#title' => Markup::create(ExplorerUi::icon('image', 16) . '<span>' . Html::escape((string) new TranslatableMarkup('Choose from the media library')) . '</span>'),
        '#url' => Url::fromRoute('media_library.ui', [], ['query' => $state->all()]),
        '#attributes' => [
          'class' => ['use-ajax', 'aie-file__choose'],
          'data-dialog-type' => 'modal',
          'data-dialog-options' => Json::encode(MediaLibraryUiBuilder::dialogOptions()),
        ],
        '#attached' => ['library' => ['core/drupal.dialog.ajax']],
      ],
    ];
    // After a rebuild the picked item shows again.
    $media = $media_id ? \Drupal::entityTypeManager()->getStorage('media')->load(static::mediaId($media_id)) : NULL;
    if ($media instanceof MediaInterface && $media->access('view') && in_array($media->bundle(), $bundles, TRUE) && ($file = static::mediaFile($media)) && static::accepts($file, $element)) {
      $part['#attributes']['data-aie-file-preview'] = Json::encode(static::previewData($file, (string) new TranslatableMarkup('the media library')));
    }
    return [
      'media_library' => $part,
      'media' => [
        '#type' => 'hidden',
        '#attributes' => ['data-aie-file-media-value' => $id],
      ],
    ];
  }

  /**
   * Adds the preview of an uploaded file to the upload part.
   */
  public static function addUploadPreview(array $element, FormStateInterface $form_state): array {
    $file = $element['#files'] ? reset($element['#files']) : NULL;
    if ($file instanceof FileInterface) {
      $element['#wrapper_attributes']['data-aie-file-preview'] = Json::encode(static::previewData($file));
      // The preview card already names the file and gives its size, so the
      // row the managed file element renders repeats it, and rounds the size
      // differently. Hide that row. Its Remove button is a sibling and stays:
      // the picker script shows a Remove on the card that presses it, and
      // without the script it is still the way to clear the upload.
      foreach (array_keys($element['#files']) as $delta) {
        if (isset($element['file_' . $delta]['filename'])) {
          $element['file_' . $delta]['filename']['#access'] = FALSE;
        }
      }
    }
    return $element;
  }

  /**
   * Marks the recent options so they show as thumbnails.
   */
  public static function markRecentOptions(array $element, FormStateInterface $form_state): array {
    foreach ($element['#options'] as $key => $label) {
      if (str_starts_with((string) $key, 'recent:') && isset($element[$key])) {
        $element[$key]['#wrapper_attributes']['class'][] = 'aie-file__recent';
        $preview = $element['#aie_previews'][$key] ?? [];
        $element[$key]['#wrapper_attributes']['data-aie-file-preview'] = Json::encode($preview);
        // Thumbnails look alike: the name and maker show on hover.
        $element[$key]['#label_attributes']['title'] = ($preview['meta'] ?? '') !== ''
          ? (string) new TranslatableMarkup('@name, from @explorer', [
            '@name' => $preview['name'] ?? '',
            '@explorer' => $preview['meta'],
          ])
          : ($preview['name'] ?? '');
        // So it can be taken out of the recent files.
        $fid = (int) substr((string) $key, 7);
        $element[$key]['#wrapper_attributes']['data-aie-file-forget'] = Url::fromRoute('ai_api_explorer.file_forget', ['file' => $fid])->toString();
        $element[$key]['#wrapper_attributes']['data-aie-file-token'] = \Drupal::csrfToken()->get(ExplorerRunController::forgetTokenValue($fid));
      }
      elseif (isset($element[$key])) {
        $element[$key]['#wrapper_attributes']['class'][] = 'aie-file__mode';
      }
    }
    return $element;
  }

  /**
   * Resolves the choice to a file the user may use.
   */
  public static function validateFile(array &$element, FormStateInterface $form_state, array &$complete_form): void {
    $input = $element['#value'] ?? [];
    $parents = $element['#parents'];
    $choice = (string) ($form_state->getValue(array_merge($parents, ['choice'])) ?? $input['choice'] ?? '');
    $fid = NULL;
    $source = NULL;
    if (str_starts_with($choice, 'recent:')) {
      $file = static::loadOwnFile((int) substr($choice, 7));
      if (!$file) {
        $form_state->setError($element, new TranslatableMarkup('That recent file is no longer available. Pick another one.'));
        return;
      }
      if (!static::accepts($file, $element)) {
        static::setNotAcceptedError($element, $form_state);
        return;
      }
      $fid = (int) $file->id();
      $source = 'recent';
    }
    elseif ($choice === 'upload') {
      $fids = $form_state->getValue(array_merge($parents, ['upload', 'fids'])) ?? ($element['upload']['#value']['fids'] ?? []);
      $fids = is_array($fids) ? $fids : array_filter(explode(' ', (string) $fids));
      $fid = $fids ? (int) reset($fids) : NULL;
      // The managed file element takes any public file ID. Only the user's
      // own upload, stored by the explorers, is one.
      if ($fid) {
        $file = static::loadOwnFile($fid);
        if (!$file || !\Drupal::service('ai_api_explorer.run_manager')->isRunFile($file)) {
          $form_state->setError($element, new TranslatableMarkup('That upload is not available. Upload the file again.'));
          return;
        }
        // The upload field checks the extension of new uploads only, not
        // of a file ID sent with the form.
        if (!static::accepts($file, $element)) {
          static::setNotAcceptedError($element, $form_state);
          return;
        }
      }
      $source = $fid ? 'upload' : NULL;
    }
    elseif ($choice === 'media' && isset($element['media']) && ($media_value = $form_state->getValue(array_merge($parents, ['media'])) ?? $input['media'] ?? NULL)) {
      $media = \Drupal::entityTypeManager()->getStorage('media')->load(static::mediaId($media_value));
      $allowed = $media instanceof MediaInterface && $media->access('view') && in_array($media->bundle(), static::mediaBundles($element['#media_type']), TRUE);
      $file = $allowed ? static::mediaFile($media) : NULL;
      if (!$file) {
        $form_state->setError($element, new TranslatableMarkup('That media item has no file you can use.'));
        return;
      }
      if (!static::accepts($file, $element)) {
        static::setNotAcceptedError($element, $form_state);
        return;
      }
      $fid = (int) $file->id();
      $source = 'media';
    }
    if (!$fid && !empty($element['#required'])) {
      $form_state->setError($element, new TranslatableMarkup('@name: pick or upload a file.', ['@name' => $element['#title'] ?? '']));
    }
    $form_state->setValueForElement($element, ['fid' => $fid, 'source' => $source]);
  }

  /**
   * Turns a file entity into the file object an operation takes.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   *
   * @return \Drupal\ai\OperationType\GenericType\FileBaseInterface
   *   An ImageFile, AudioFile or VideoFile, or a generic file.
   */
  public static function toOperationFile(FileInterface $file): FileBaseInterface {
    $mime = (string) $file->getMimeType();
    $binary = (string) file_get_contents($file->getFileUri());
    return match (TRUE) {
      str_starts_with($mime, 'image/') => new ImageFile($binary, $mime, $file->getFilename()),
      str_starts_with($mime, 'audio/') => new AudioFile($binary, $mime, $file->getFilename()),
      str_starts_with($mime, 'video/') => new VideoFile($binary, $mime, $file->getFilename()),
      default => new GenericFile($binary, $mime, $file->getFilename()),
    };
  }

  /**
   * Loads a file when it belongs to one of the current user's runs.
   *
   * @param int $fid
   *   The file ID.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file, or NULL.
   */
  public static function loadOwnFile(int $fid): ?FileInterface {
    if ($fid <= 0) {
      return NULL;
    }
    $file = \Drupal::entityTypeManager()->getStorage('file')->load($fid);
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $account = \Drupal::currentUser();
    $own = (int) $file->getOwnerId() === (int) $account->id() && $account->hasPermission('access ai prompt');
    return $own ? $file : NULL;
  }

  /**
   * Returns the extensions an upload may have.
   *
   * @param array $element
   *   The picker element.
   *
   * @return string
   *   Space separated extensions: #extensions, else those of #operation_type,
   *   else those of the media type.
   */
  public static function extensions(array $element): string {
    $media_type = $element['#media_type'] ?? 'image';
    return (string) ($element['#extensions']
      ?? static::OPERATION_EXTENSIONS[$element['#operation_type'] ?? ''][$media_type]
      ?? static::EXTENSIONS[$media_type]
      ?? static::EXTENSIONS['image']);
  }

  /**
   * Whether a picker accepts a file: its kind and its extension.
   *
   * Every source uses this, so a recent result or a media item cannot bring
   * in a format that an upload would be refused for.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param array $element
   *   The picker element, or its #media_type and #extensions.
   *
   * @return bool
   *   TRUE when the MIME type is of the media type and the extension is one
   *   of those accepted.
   */
  public static function accepts(FileInterface $file, array $element): bool {
    $media_type = $element['#media_type'] ?? 'image';
    $extension = strtolower(pathinfo((string) $file->getFilename(), PATHINFO_EXTENSION));
    if (!in_array($extension, explode(' ', strtolower(static::extensions($element))), TRUE)) {
      return FALSE;
    }
    $mime = (string) $file->getMimeType();
    return str_starts_with($mime, $media_type . '/')
      || ($media_type === 'audio' && str_starts_with($mime, 'video/') && in_array($extension, static::AUDIO_CONTAINERS, TRUE));
  }

  /**
   * Returns accepted extensions for people, such as "PNG, JPG, JPEG".
   */
  public static function extensionsLabel(string $extensions): string {
    return strtoupper(str_replace(' ', ', ', trim($extensions)));
  }

  /**
   * Sets the error for a file the picker does not accept.
   */
  protected static function setNotAcceptedError(array $element, FormStateInterface $form_state): void {
    $form_state->setError($element, new TranslatableMarkup('@name accepts @extensions. Pick another file.', [
      '@name' => $element['#title'] ?? new TranslatableMarkup('This field'),
      '@extensions' => static::extensionsLabel(static::extensions($element)),
    ]));
  }

  /**
   * Returns what the preview shows of a file.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param string $from
   *   Where it came from, such as the explorer that made it.
   *
   * @return array
   *   The URL, name, MIME type, size in bytes, the width and height of an
   *   image when known, and where it came from.
   */
  public static function previewData(FileInterface $file, string $from = ''): array {
    $mime = (string) $file->getMimeType();
    $data = [
      'url' => \Drupal::service('file_url_generator')->generateString($file->getFileUri()),
      'name' => $file->getFilename(),
      'mime' => $mime,
      'size' => (int) $file->getSize(),
      'meta' => $from,
    ];
    if (str_starts_with($mime, 'image/')) {
      $image = \Drupal::service('image.factory')->get($file->getFileUri());
      if ($image->isValid()) {
        $data['width'] = (int) $image->getWidth();
        $data['height'] = (int) $image->getHeight();
      }
    }
    return $data;
  }

  /**
   * Whether media items are picked in the media library.
   */
  public static function hasMediaLibrary(): bool {
    return \Drupal::moduleHandler()->moduleExists('media_library') && \Drupal::hasService(static::MEDIA_LIBRARY_OPENER);
  }

  /**
   * Returns the file ID of the ?file= query parameter, for "Use as source".
   *
   * Only a required picker takes it, so an optional one, such as a mask,
   * stays empty. "Use as source" links to the files of runs, so the file
   * must be the user's, stored by the explorers, and accepted by the picker.
   */
  protected static function fileFromQuery(array $element): int {
    $fid = (int) \Drupal::request()->query->get('file', 0);
    if (empty($element['#required']) || $fid <= 0) {
      return 0;
    }
    $file = static::loadOwnFile($fid);
    $usable = $file
      && \Drupal::service('ai_api_explorer.run_manager')->isRunFile($file)
      && static::accepts($file, $element);
    return $usable ? $fid : 0;
  }

  /**
   * Builds the label of a recent file option.
   */
  protected static function thumbnailLabel(FileInterface $file, string $url, string $explorer): Markup {
    $name = Html::escape($file->getFilename());
    $meta = $explorer !== '' ? ' <span class="aie-file__from">' . Html::escape($explorer) . '</span>' : '';
    $kind = strstr((string) $file->getMimeType(), '/', TRUE);
    if ($kind === 'image') {
      return Markup::create('<img src="' . Html::escape($url) . '" alt="" loading="lazy"><span class="aie-sr">' . $name . $meta . '</span>');
    }
    return Markup::create(ExplorerUi::icon($kind === 'video' ? 'video' : 'audio', 16) . '<span class="aie-file__name">' . $name . '</span>' . $meta);
  }

  /**
   * Returns the label of an explorer, for "from Text to image".
   */
  protected static function explorerLabel(string $explorer): string {
    $definition = \Drupal::service('plugin.manager.ai_api_explorer')->getDefinition($explorer, FALSE);
    return $definition ? preg_replace('/ Explorer$/', '', (string) $definition['title']) : '';
  }

  /**
   * Returns the media types whose source holds files of a kind.
   *
   * @param string $media_type
   *   Image, audio or video.
   *
   * @return string[]
   *   Media type IDs.
   */
  public static function mediaBundles(string $media_type): array {
    $sources = [
      'image' => ['image'],
      'audio' => ['audio_file'],
      'video' => ['video_file'],
    ][$media_type] ?? [];
    $bundles = [];
    foreach (\Drupal::entityTypeManager()->getStorage('media_type')->loadMultiple() as $id => $type) {
      if (in_array($type->getSource()->getPluginId(), $sources, TRUE)) {
        $bundles[$id] = $id;
      }
    }
    return $bundles;
  }

  /**
   * Returns the file of a media item's source field.
   */
  public static function mediaFile(MediaInterface $media): ?FileInterface {
    $field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    $file = $field && $media->hasField($field) ? $media->get($field)->entity : NULL;
    return $file instanceof FileInterface ? $file : NULL;
  }

  /**
   * Returns the media ID from an autocomplete value.
   */
  protected static function mediaId(mixed $value): int {
    if (is_array($value)) {
      $value = $value[0]['target_id'] ?? reset($value);
    }
    if (is_string($value) && preg_match('/\((\d+)\)$/', $value, $match)) {
      return (int) $match[1];
    }
    return (int) $value;
  }

}
