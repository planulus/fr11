<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer;

use Drupal\Component\Utility\Html;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds render arrays for the shared explorer components.
 *
 * Every component has a theme hook and a template in this module; these
 * helpers only fill in the variables, so explorers do not repeat markup.
 */
final class ExplorerUi {

  /**
   * The icons the scripts use, sent to them in drupalSettings.
   *
   * @see \Drupal\ai_api_explorer\Hook\AiApiExplorer::jsSettingsBuild()
   */
  public const SCRIPT_ICONS = ['close', 'edit', 'minus', 'paperclip', 'plus', 'settings', 'trash', 'upload'];

  /**
   * Video MIME types the explorers offer, and the extension each downloads as.
   */
  private const VIDEO_TYPES = [
    'video/mp4' => 'mp4',
    'video/webm' => 'webm',
    'video/quicktime' => 'mov',
    'video/ogg' => 'ogv',
    'video/x-matroska' => 'mkv',
  ];

  /**
   * Returns an icon of the ai_api_explorer icon pack.
   *
   * @param string $name
   *   The icon name, a file name in the icons folder without ".svg".
   * @param int $size
   *   The size in pixels.
   *
   * @return \Drupal\Core\Render\Markup
   *   The SVG, hidden from assistive technology.
   */
  public static function icon(string $name, int $size = 16): Markup {
    if (!\Drupal::service('plugin.manager.icon_pack')->getIcon('ai_api_explorer:' . $name)) {
      $name = 'info';
    }
    $build = [
      '#type' => 'icon',
      '#pack_id' => 'ai_api_explorer',
      '#icon_id' => $name,
      '#settings' => ['size' => $size],
    ];
    return Markup::create((string) \Drupal::service('renderer')->renderInIsolation($build));
  }

  /**
   * Returns the names of the available icons.
   *
   * @return string[]
   *   The icon names.
   */
  public static function iconNames(): array {
    $icons = \Drupal::service('plugin.manager.icon_pack')->getIcons(['ai_api_explorer']);
    return array_map(fn (string $id) => substr($id, strlen('ai_api_explorer:')), array_keys($icons));
  }

  /**
   * Builds a run card.
   *
   * @param array $variables
   *   Any of the variables of the ai_api_explorer_run theme hook: id, badge,
   *   title, meta, time, status, status_label, actions, content, error,
   *   code, extra.
   *
   * @return array
   *   The render array.
   */
  public static function run(array $variables): array {
    $build = ['#theme' => 'ai_api_explorer_run'];
    foreach ($variables as $key => $value) {
      $build['#' . $key] = $value;
    }
    return $build;
  }

  /**
   * Builds a code panel.
   *
   * @param string $code
   *   The code, as plain text.
   * @param string $language
   *   The language label, such as "PHP" or "JSON".
   * @param string|null $id
   *   The element ID, so a button can point to it.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $hint
   *   A short hint above the code.
   *
   * @return array
   *   The render array.
   */
  public static function code(string $code, string $language = 'PHP', ?string $id = NULL, string|TranslatableMarkup|null $hint = NULL): array {
    return [
      '#theme' => 'ai_api_explorer_code',
      '#code' => $code,
      '#language' => $language,
      '#id' => $id ?? Html::getUniqueId('aie-code'),
      '#hint' => $hint,
    ];
  }

  /**
   * Builds a button that shows and hides another element.
   *
   * It is a disclosure, so it sets aria-expanded. For buttons that pick one
   * of several views, use viewSwitch(), which sets aria-pressed.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The button label.
   * @param string $controls
   *   The ID of the element it shows and hides.
   * @param string $icon
   *   The icon name.
   * @param bool $open
   *   Whether the element starts open.
   *
   * @return array
   *   The render array.
   */
  public static function toggleButton(string|TranslatableMarkup $label, string $controls, string $icon = 'code', bool $open = FALSE): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => Markup::create(self::icon($icon, 14) . '<span class="aie-btn__label">' . Html::escape((string) $label) . '</span>'),
      '#attributes' => [
        'type' => 'button',
        'class' => ['aie-btn', 'aie-btn--sm', 'aie-btn--ghost'],
        'data-aie-toggle' => '',
        'aria-controls' => $controls,
        'aria-expanded' => $open ? 'true' : 'false',
      ],
    ];
  }

  /**
   * Builds the title of a section, optionally with things next to it.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param array $extra
   *   Render arrays shown on the same row after the title, such as a
   *   checkbox, a count or a view switch. Without them, only the title is
   *   built.
   * @param array $attributes
   *   Attributes of the outer element, such as an extra class.
   *
   * @return array
   *   A p.aie-section-title, or a div.aie-section-head with the title and
   *   the extra render arrays when there are any.
   */
  public static function sectionTitle(string|TranslatableMarkup $title, array $extra = [], array $attributes = []): array {
    $build = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => is_string($title) ? Html::escape($title) : $title,
      '#attributes' => ['class' => ['aie-section-title']],
    ];
    if (!$extra) {
      $build['#attributes'] = array_merge_recursive($build['#attributes'], $attributes);
      return $build;
    }
    return [
      '#type' => 'container',
      '#attributes' => array_merge_recursive(['class' => ['aie-section-head']], $attributes),
      'title' => $build,
    ] + $extra;
  }

  /**
   * Builds buttons that switch between views, such as Boxes and Table.
   *
   * One button is pressed at a time (aria-pressed). The script of
   * explorer_ui then, inside the closest ancestor matching the scope:
   * - shows the panes of the pressed view and hides the other panes of this
   *   switch. Mark panes with viewPane().
   * - sets data-aie-view-NAME="VALUE" on the ancestor, for styling.
   * - fires an "aie:view" event on the group, with the name and value in
   *   event.detail, for anything else. It also fires when new content is
   *   attached in the scope, such as a new run.
   *
   * @param string $name
   *   The name of the switch, such as "od-result". Lower case letters,
   *   digits and dashes.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The accessible name of the group.
   * @param array $options
   *   Button labels keyed by view value.
   * @param array $settings
   *   Any of:
   *   - default: The view pressed first. Defaults to the first option.
   *   - scope: A CSS selector of the ancestor that holds the panes.
   *     Defaults to ".aie", the explorer.
   *   - remember: "page" (default) keeps the view while results are
   *     replaced, "storage" also across visits, "none" starts at the
   *     default each time.
   *   - class: Extra classes of the group.
   *   - hidden: Whether the group is hidden until the script runs, as it
   *     does nothing without it. Defaults to TRUE.
   *
   * @return array
   *   The render array.
   */
  public static function viewSwitch(string $name, string|TranslatableMarkup $label, array $options, array $settings = []): array {
    $default = (string) ($settings['default'] ?? array_key_first($options));
    $group = [
      '#type' => 'container',
      '#attributes' => [
        'class' => array_merge(['aie-view-switch'], (array) ($settings['class'] ?? [])),
        'role' => 'group',
        'aria-label' => (string) $label,
        'data-aie-view-switch' => $name,
        'data-aie-view-default' => $default,
        'data-aie-view-scope' => $settings['scope'] ?? '.aie',
        'data-aie-view-remember' => $settings['remember'] ?? 'page',
      ],
      '#attached' => ['library' => ['ai_api_explorer/explorer_ui']],
    ];
    if ($settings['hidden'] ?? TRUE) {
      $group['#attributes']['hidden'] = 'hidden';
    }
    foreach ($options as $value => $option) {
      $group[$value] = [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => is_string($option) ? Html::escape($option) : $option,
        '#attributes' => [
          'type' => 'button',
          'aria-pressed' => (string) $value === $default ? 'true' : 'false',
          'data-aie-view' => (string) $value,
        ],
      ];
    }
    return $group;
  }

  /**
   * Returns the attributes of an element shown for some views of a switch.
   *
   * @param string $name
   *   The name of the switch.
   * @param string|string[] $values
   *   The view values the element is shown for.
   *
   * @return array
   *   The attributes, to merge into #attributes.
   */
  public static function viewPane(string $name, string|array $values): array {
    $pairs = array_map(fn ($value) => $name . ':' . $value, (array) $values);
    return ['data-aie-view-pane' => implode(' ', $pairs)];
  }

  /**
   * Builds a textarea of labels that the script shows as removable chips.
   *
   * The textarea stays the form value, one label per line, so the form also
   * works without JavaScript. The script hides it and shows the labels as
   * chips with an input to add more: Enter, a comma or pasting several lines
   * adds them. Other scripts can use Drupal.aieLabelChips.get() and .set(),
   * and listen to the "aie:labels" event on the textarea, whose detail has
   * the labels.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param string[] $labels
   *   The labels to start with.
   * @param array $properties
   *   Other textarea properties, such as #description or #attributes.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $placeholder
   *   The placeholder of the input that adds labels.
   *
   * @return array
   *   The textarea element.
   */
  public static function labelChips(string|TranslatableMarkup $title, array $labels = [], array $properties = [], string|TranslatableMarkup|null $placeholder = NULL): array {
    $element = $properties + [
      '#type' => 'textarea',
      '#title' => $title,
      '#default_value' => implode("\n", $labels),
      '#rows' => 4,
      '#placeholder' => new TranslatableMarkup('One label per line'),
    ];
    // Without the script, the description also says how to separate labels.
    $element['#description'] = [
      'nojs' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => new TranslatableMarkup('One label per line.'),
        '#attributes' => ['data-aie-label-chips-nojs' => ''],
        '#suffix' => ' ',
      ],
      'text' => is_array($element['#description'] ?? NULL) ? $element['#description'] : ['#markup' => $element['#description'] ?? ''],
    ];
    $element['#attributes']['data-aie-label-chips'] = '';
    $element['#attributes']['data-aie-add-placeholder'] = (string) ($placeholder ?? new TranslatableMarkup('Add a label and press Enter'));
    $element['#attached']['library'][] = 'ai_api_explorer/label_chips';
    return $element;
  }

  /**
   * Builds a button that copies text or the content of another element.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The accessible label.
   * @param string|null $selector
   *   A CSS selector of the element to copy from.
   * @param string|null $text
   *   The text to copy, instead of a selector.
   * @param bool $icon_only
   *   Whether to show only the icon.
   *
   * @return array
   *   The render array.
   */
  public static function copyButton(string|TranslatableMarkup $label, ?string $selector = NULL, ?string $text = NULL, bool $icon_only = TRUE): array {
    $attributes = [
      'type' => 'button',
      'class' => $icon_only ? ['aie-icon-btn'] : ['aie-btn', 'aie-btn--sm'],
      'data-aie-copy' => $selector ?? '',
      'aria-label' => (string) $label,
      'title' => (string) $label,
    ];
    if ($text !== NULL) {
      $attributes['data-aie-copy-text'] = $text;
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => Markup::create(self::icon('copy', $icon_only ? 15 : 14) . ($icon_only ? '' : '<span class="aie-btn__label">' . Html::escape((string) $label) . '</span>')),
      '#attributes' => $attributes,
    ];
  }

  /**
   * Builds a link styled as a button.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The label.
   * @param string $url
   *   The URL.
   * @param string|null $icon
   *   An icon name.
   * @param array $classes
   *   Extra classes, such as aie-btn--primary or aie-btn--sm.
   * @param array $attributes
   *   Extra attributes, such as download.
   *
   * @return array
   *   The render array.
   */
  public static function linkButton(string|TranslatableMarkup $label, string $url, ?string $icon = NULL, array $classes = [], array $attributes = []): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'a',
      '#value' => Markup::create(($icon ? self::icon($icon, 14) : '') . '<span class="aie-btn__label">' . Html::escape((string) $label) . '</span>'),
      '#attributes' => ['href' => $url, 'class' => array_merge(['aie-btn'], $classes)] + $attributes,
    ];
  }

  /**
   * Builds an empty state.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|array $text
   *   The text, or a render array.
   * @param string $icon
   *   The icon name.
   * @param array $actions
   *   Render arrays of actions.
   *
   * @return array
   *   The render array.
   */
  public static function emptyState(string|TranslatableMarkup $title, string|TranslatableMarkup|array $text = '', string $icon = 'history', array $actions = []): array {
    return [
      '#theme' => 'ai_api_explorer_empty',
      '#title' => $title,
      '#text' => $text,
      '#icon' => $icon,
      '#actions' => $actions,
    ];
  }

  /**
   * Builds a notice.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|array $text
   *   The text, or a render array.
   * @param string $type
   *   One of warning, error or info.
   * @param array $actions
   *   Render arrays of actions.
   *
   * @return array
   *   The render array.
   */
  public static function notice(string|TranslatableMarkup $title, string|TranslatableMarkup|array $text = '', string $type = 'warning', array $actions = []): array {
    return [
      '#theme' => 'ai_api_explorer_notice',
      '#title' => $title,
      '#text' => $text,
      '#type' => $type,
      '#actions' => $actions,
    ];
  }

  /**
   * Builds score bars.
   *
   * @param array $items
   *   Items with a label, a value between 0 and 1, and optionally display
   *   (the shown value), top, dim and danger flags.
   * @param array|string|\Drupal\Core\StringTranslation\TranslatableMarkup $foot
   *   Text or a render array below the bars.
   *
   * @return array
   *   The render array.
   */
  public static function bars(array $items, array|string|TranslatableMarkup $foot = ''): array {
    return [
      '#theme' => 'ai_api_explorer_bars',
      '#items' => $items,
      '#foot' => $foot,
    ];
  }

  /**
   * Builds a status pill.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The label.
   * @param string $status
   *   One of ok, error, running or warning.
   *
   * @return array
   *   The render array.
   */
  public static function status(string|TranslatableMarkup $label, string $status = 'ok'): array {
    $icons = ['ok' => 'check', 'error' => 'warning', 'warning' => 'warning'];
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => Markup::create((isset($icons[$status]) ? self::icon($icons[$status], 13) : '') . Html::escape((string) $label)),
      '#attributes' => ['class' => ['aie-status', 'aie-status--' . $status]],
    ];
  }

  /**
   * Builds a list of label and value pairs.
   *
   * @param array $items
   *   Values keyed by label.
   *
   * @return array
   *   The render array.
   */
  public static function keyValue(array $items): array {
    return [
      '#theme' => 'ai_api_explorer_kv',
      '#items' => $items,
    ];
  }

  /**
   * MIME types browsers cannot play.
   */
  private const UNPLAYABLE_AUDIO = ['audio/pcm', 'audio/l16', 'audio/basic', 'audio/x-pcm', 'audio/raw'];

  /**
   * Builds an audio player with a waveform, speed and download.
   *
   * @param string $url
   *   The audio URL.
   * @param string $mime_type
   *   The MIME type.
   * @param string $filename
   *   The file name for downloads.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   What the audio is, for the play button.
   *
   * @return array
   *   The render array.
   */
  public static function audio(string $url, string $mime_type, string $filename, string|TranslatableMarkup $label = ''): array {
    return [
      '#theme' => 'ai_api_explorer_audio',
      '#url' => $url,
      '#mime' => $mime_type,
      '#filename' => $filename,
      '#label' => $label ?: $filename,
      '#playable' => self::isPlayableAudio($mime_type),
      '#attached' => ['library' => ['ai_api_explorer/media']],
    ];
  }

  /**
   * Whether browsers can play an audio MIME type.
   *
   * @param string $mime_type
   *   The MIME type.
   *
   * @return bool
   *   FALSE for raw PCM and similar formats.
   */
  public static function isPlayableAudio(string $mime_type): bool {
    return !in_array(strtolower(strtok($mime_type, ';') ?: ''), self::UNPLAYABLE_AUDIO, TRUE);
  }

  /**
   * Builds a video player with its facts line and a download button.
   *
   * The script fills the facts line once the browser knows the size and the
   * length, so the markup leaves it empty and hidden.
   *
   * @param string $url
   *   The video URL.
   * @param string $mime_type
   *   The MIME type.
   * @param string $filename
   *   The file name for downloads.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   What the video is, for assistive technology.
   * @param int $width
   *   The width in pixels, or 0 when it is not known.
   * @param int $height
   *   The height in pixels, or 0 when it is not known.
   *
   * @return array
   *   The render array.
   */
  public static function video(string $url, string $mime_type, string $filename, string|TranslatableMarkup $label = '', int $width = 0, int $height = 0): array {
    return [
      '#theme' => 'ai_api_explorer_video',
      '#url' => $url,
      '#mime' => $mime_type,
      '#filename' => $filename,
      '#label' => $label ?: $filename,
      '#width' => $width,
      '#height' => $height,
      // Built here so the button is the same one the rest of the explorers
      // use, down to the icon size and the label wrapper.
      '#download' => self::linkButton(
        new TranslatableMarkup('Download @type', ['@type' => self::videoTypeLabel($mime_type)]),
        $url,
        'download',
        ['aie-btn--sm'],
        ['download' => $filename],
      ),
      '#attached' => ['library' => ['ai_api_explorer/media']],
    ];
  }

  /**
   * Returns the MIME type of a video, by header, name or content.
   *
   * @param string $mime_type
   *   The MIME type the file reports.
   * @param string $filename
   *   The file name.
   * @param callable|null $binary
   *   Returns the file contents, called only when the first two say nothing
   *   useful, since reading the file is the expensive part.
   *
   * @return string
   *   A video MIME type, falling back to video/mp4.
   */
  public static function videoMimeType(string $mime_type, string $filename, ?callable $binary = NULL): string {
    $mime = strtolower(trim((string) strtok($mime_type, ';')));
    if (str_starts_with($mime, 'video/')) {
      return $mime;
    }
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($extension !== '' && ($by_name = array_search($extension, self::VIDEO_TYPES, TRUE))) {
      return $by_name;
    }
    if ($binary !== NULL && class_exists(\finfo::class)) {
      $sniffed = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer((string) $binary());
      if (str_starts_with($sniffed, 'video/')) {
        return $sniffed;
      }
    }
    return 'video/mp4';
  }

  /**
   * Returns the download name of a video.
   *
   * @param string $filename
   *   The name the file has, which can be empty.
   * @param string $mime_type
   *   The MIME type, which decides the extension.
   * @param string $source_name
   *   The name of the image the video was made from.
   * @param int $index
   *   The position of the video in its run.
   *
   * @return string
   *   The file name with an extension.
   */
  public static function videoFilename(string $filename, string $mime_type, string $source_name = '', int $index = 0): string {
    $name = pathinfo(basename($filename), PATHINFO_FILENAME);
    if ($name === '') {
      $name = (pathinfo($source_name, PATHINFO_FILENAME) ?: 'video') . ($index ? '-' . ($index + 1) : '');
    }
    return $name . '.' . (self::VIDEO_TYPES[$mime_type] ?? 'mp4');
  }

  /**
   * Returns the short name of a video format, such as MP4.
   *
   * @param string $mime_type
   *   The MIME type.
   *
   * @return string
   *   The label.
   */
  public static function videoTypeLabel(string $mime_type): string {
    return strtoupper(self::VIDEO_TYPES[$mime_type] ?? (substr(strrchr($mime_type, '/') ?: '/video', 1)));
  }

  /**
   * Builds an image that opens full size with its details.
   *
   * @param string $url
   *   The image URL.
   * @param string $alt
   *   The alternative text.
   * @param array $options
   *   Any of: width, height, filename, title, title_label (shown above the
   *   title), title_actions (render arrays under the title), details
   *   (label => value), actions (render arrays) and transparent. Without
   *   transparent, uri, the file URI of the image, shows the checkerboard
   *   when it has alpha.
   *
   * @return array
   *   The render array.
   */
  public static function image(string $url, string $alt, array $options = []): array {
    return [
      '#theme' => 'ai_api_explorer_image',
      '#url' => $url,
      '#alt' => $alt,
      '#width' => $options['width'] ?? NULL,
      '#height' => $options['height'] ?? NULL,
      '#filename' => $options['filename'] ?? basename((string) parse_url($url, PHP_URL_PATH)),
      '#title' => $options['title'] ?? '',
      '#title_label' => $options['title_label'] ?? '',
      '#title_actions' => $options['title_actions'] ?? [],
      '#details' => !empty($options['details']) ? self::keyValue($options['details']) : [],
      '#actions' => $options['actions'] ?? [],
      '#transparent' => $options['transparent'] ?? (isset($options['uri']) && self::fileHasAlpha($options['uri'])),
      '#attached' => ['library' => ['ai_api_explorer/media']],
    ];
  }

  /**
   * Builds the original and the result audio, one labelled player each.
   *
   * The audio counterpart of compare(), so people can listen to one and
   * then the other.
   *
   * @param array $before
   *   The original audio, with:
   *   - url: The audio URL. Without it, the row says the file was deleted.
   *   - mime: The MIME type.
   *   - filename: The file name for downloads.
   *   - label: The label, "Original" by default.
   *   - details: Short facts shown under the label, such as "MP3 · 24 KB".
   * @param array $after
   *   The result, with the same keys; the label is "Result" by default. A
   *   list of several results shows them one after the other.
   *
   * @return array
   *   The render array.
   */
  public static function audioCompare(array $before, array $after): array {
    $items = array_merge([$before], $after && !array_is_list($after) ? [$after] : $after);
    $rows = [];
    foreach ($items as $index => $item) {
      $label = $item['label'] ?? ($index ? new TranslatableMarkup('Result') : new TranslatableMarkup('Original'));
      $url = (string) ($item['url'] ?? '');
      $rows[] = [
        'label' => $label,
        'details' => $item['details'] ?? '',
        'result' => $index > 0,
        'player' => $url !== ''
          ? self::audio($url, (string) ($item['mime'] ?? 'audio/mpeg'), (string) ($item['filename'] ?? basename((string) parse_url($url, PHP_URL_PATH))), mb_strtolower((string) $label))
          : [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#value' => new TranslatableMarkup('The audio file was deleted.'),
            '#attributes' => ['class' => ['aie-audio-compare__missing']],
          ],
      ];
    }
    return [
      '#theme' => 'ai_api_explorer_audio_compare',
      '#rows' => $rows,
      '#attached' => ['library' => ['ai_api_explorer/media']],
    ];
  }

  /**
   * Builds a before and after comparison.
   *
   * @param string $before_url
   *   The URL of the image before.
   * @param string $after_url
   *   The URL of the image after.
   * @param array $options
   *   Any of: before_label, after_label, alt, width, height and
   *   transparent. Without transparent, before_uri and after_uri, the file
   *   URIs of the images, show the checkerboard when either has alpha.
   *
   * @return array
   *   The render array.
   */
  public static function compare(string $before_url, string $after_url, array $options = []): array {
    return [
      '#theme' => 'ai_api_explorer_compare',
      '#before_url' => $before_url,
      '#after_url' => $after_url,
      '#before_label' => $options['before_label'] ?? new TranslatableMarkup('Before'),
      '#after_label' => $options['after_label'] ?? new TranslatableMarkup('After'),
      '#alt' => $options['alt'] ?? '',
      '#width' => $options['width'] ?? NULL,
      '#height' => $options['height'] ?? NULL,
      '#transparent' => $options['transparent'] ?? (
        (isset($options['before_uri']) && self::fileHasAlpha($options['before_uri']))
        || (isset($options['after_uri']) && self::fileHasAlpha($options['after_uri']))
      ),
      '#attached' => ['library' => ['ai_api_explorer/media']],
    ];
  }

  /**
   * Builds labelled boxes drawn on an image.
   *
   * @param string $url
   *   The image URL.
   * @param int $width
   *   The width of the image in pixels, which the boxes are measured in.
   * @param int $height
   *   The height of the image in pixels.
   * @param array $boxes
   *   Boxes with a label, x, y, width, height and optionally a score.
   * @param string $alt
   *   The alternative text.
   * @param float $min_score
   *   The starting minimum confidence.
   *
   * @return array
   *   The render array.
   */
  public static function boxes(string $url, int $width, int $height, array $boxes, string $alt = '', float $min_score = 0.0): array {
    return [
      '#theme' => 'ai_api_explorer_boxes',
      '#url' => $url,
      '#alt' => $alt,
      '#width' => $width,
      '#height' => $height,
      '#boxes' => $boxes,
      '#min_score' => $min_score,
      '#attached' => ['library' => ['ai_api_explorer/media']],
    ];
  }

  /**
   * Whether image data has an alpha channel or a transparent colour.
   *
   * Reads the headers only, without decoding: PNG with an alpha colour type
   * or a tRNS chunk, GIF with a transparent colour, WebP with the alpha flag
   * and AVIF with an alpha auxiliary image. Other formats have no alpha.
   *
   * @param string $data
   *   The image bytes, or at least their start.
   *
   * @return bool
   *   TRUE when the image may show transparent pixels.
   */
  public static function hasAlpha(string $data): bool {
    // PNG: the colour type in IHDR, or a tRNS chunk before the image data.
    if (str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
      $offset = 8;
      while ($offset + 8 <= strlen($data)) {
        $length = unpack('N', substr($data, $offset, 4))[1];
        $type = substr($data, $offset + 4, 4);
        if ($type === 'IHDR' && in_array(ord($data[$offset + 17] ?? "\0"), [4, 6], TRUE)) {
          return TRUE;
        }
        if ($type === 'tRNS') {
          return TRUE;
        }
        if ($type === 'IDAT' || $type === 'IEND') {
          return FALSE;
        }
        $offset += 12 + $length;
      }
      return FALSE;
    }
    if (str_starts_with($data, 'GIF8')) {
      return self::gifHasTransparency($data);
    }
    // WebP: the alpha flag of the extended format, or of a lossless image.
    if (str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
      $chunk = substr($data, 12, 4);
      if ($chunk === 'VP8X') {
        return (bool) (ord($data[20] ?? "\0") & 0x10);
      }
      if ($chunk === 'VP8L' && strlen($data) >= 25) {
        return (bool) ((unpack('V', substr($data, 21, 4))[1] >> 28) & 1);
      }
      return FALSE;
    }
    // AVIF: an auxiliary image of the alpha type.
    if (substr($data, 4, 4) === 'ftyp' && preg_match('/^.{8}(avif|avis)/s', $data)) {
      return str_contains($data, 'auxiliary:alpha') || str_contains($data, 'urn:mpeg:hevc:2015:auxid:1');
    }
    return FALSE;
  }

  /**
   * Whether an image file has an alpha channel or a transparent colour.
   *
   * @param string $uri
   *   The file URI or path.
   *
   * @return bool
   *   TRUE when the image may show transparent pixels.
   *
   * @see self::hasAlpha()
   */
  public static function fileHasAlpha(string $uri): bool {
    // The headers that matter come first; 256 KB is plenty.
    $data = @file_get_contents($uri, FALSE, NULL, 0, 262144);
    return is_string($data) && self::hasAlpha($data);
  }

  /**
   * Whether GIF data has a transparent colour in any frame.
   *
   * @param string $data
   *   The GIF bytes.
   *
   * @return bool
   *   TRUE when a graphic control extension sets a transparent colour.
   */
  private static function gifHasTransparency(string $data): bool {
    $length = strlen($data);
    $flags = ord($data[10] ?? "\0");
    // The header, and the global colour table when there is one.
    $offset = 13 + (($flags & 0x80) ? 3 * (2 << ($flags & 0x07)) : 0);
    while ($offset < $length) {
      $block = ord($data[$offset]);
      if ($block === 0x21) {
        $label = ord($data[$offset + 1] ?? "\0");
        if ($label === 0xF9 && (ord($data[$offset + 3] ?? "\0") & 0x01)) {
          return TRUE;
        }
        $offset = self::skipGifSubBlocks($data, $offset + 2);
      }
      elseif ($block === 0x2C) {
        $flags = ord($data[$offset + 9] ?? "\0");
        $offset += 10 + (($flags & 0x80) ? 3 * (2 << ($flags & 0x07)) : 0);
        // The minimum code size, then the image data.
        $offset = self::skipGifSubBlocks($data, $offset + 1);
      }
      else {
        return FALSE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the offset after the data sub-blocks of a GIF block.
   */
  private static function skipGifSubBlocks(string $data, int $offset): int {
    $length = strlen($data);
    while ($offset < $length) {
      $size = ord($data[$offset]);
      $offset += 1 + $size;
      if ($size === 0) {
        break;
      }
    }
    return $offset;
  }

  /**
   * Formats a duration in milliseconds for people.
   *
   * @param int|float|null $milliseconds
   *   The duration.
   *
   * @return string
   *   For example "0.33 s" or "1 min 4 s".
   */
  public static function duration(int|float|null $milliseconds): string {
    if ($milliseconds === NULL) {
      return '';
    }
    $seconds = $milliseconds / 1000;
    // Round first, so 59.96 s reads "1 min 0 s" and not "60.0 s", and
    // 119.6 s reads "2 min 0 s" and not "1 min 60 s". The decimals follow the
    // rounded value too, so 9.999 s reads "10.0 s" like 10 s does.
    $decimals = round($seconds, 2) < 10 ? 2 : 1;
    if (round($seconds, $decimals) < 60) {
      return number_format($seconds, $decimals) . ' s';
    }
    $whole = (int) round($seconds);
    return intdiv($whole, 60) . ' min ' . ($whole % 60) . ' s';
  }

  /**
   * Isolates a text inside a label that holds other words as well.
   *
   * A label such as "T2 · the text" takes its direction from the "T", so a
   * right-to-left text inside it would show its punctuation at the wrong
   * end. The two characters around the text ask the bidirectional algorithm
   * to lay it out on its own, as <bdi> does, and unlike <bdi> they also work
   * in an attribute and in an option, where markup cannot go.
   *
   * @param string $text
   *   The text to isolate.
   *
   * @return string
   *   The text between a first strong isolate and a pop directional
   *   isolate, or an empty string when there is nothing to isolate.
   */
  public static function isolate(string $text): string {
    return $text === '' ? '' : "\u{2068}" . $text . "\u{2069}";
  }

  /**
   * Returns the text direction of a language code.
   *
   * @param string $code
   *   A language code, such as "ar" or "pt-pt".
   *
   * @return string|null
   *   "rtl" or "ltr", or NULL for a code core does not know. The direction
   *   then comes from the text itself, through the stylesheet.
   */
  public static function languageDirection(string $code): ?string {
    $list = LanguageManager::getStandardLanguageList();
    $names = $list[$code] ?? $list[strtolower(strtok($code, '-_') ?: $code)] ?? NULL;
    if ($names === NULL) {
      return NULL;
    }
    return ($names[2] ?? LanguageInterface::DIRECTION_LTR) === LanguageInterface::DIRECTION_RTL
      ? LanguageInterface::DIRECTION_RTL
      : LanguageInterface::DIRECTION_LTR;
  }

}
