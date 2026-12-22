<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\MediaLibrary;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\HtmlCommand;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Ajax\MessageCommand;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\media\MediaInterface;
use Drupal\media_library\MediaLibraryOpenerInterface;
use Drupal\media_library\MediaLibraryState;

/**
 * Opens the media library from the explorer input picker.
 *
 * Registered by AiApiExplorerServiceProvider when Media Library is on.
 */
class ExplorerFileOpener implements MediaLibraryOpenerInterface {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function checkAccess(MediaLibraryState $state, AccountInterface $account) {
    return AccessResult::allowedIfHasPermission($account, 'access ai prompt');
  }

  /**
   * {@inheritdoc}
   */
  public function getSelectionResponse(MediaLibraryState $state, array $selected_ids) {
    $id = (string) ($state->getOpenerParameters()['field_id'] ?? '');
    if (!preg_match('/^[\w-]+$/', $id)) {
      throw new \InvalidArgumentException('The field_id parameter is missing or invalid.');
    }
    $response = new AjaxResponse();
    // Refusals show in the picker, not at the top of the page.
    $messages = '[data-aie-file-messages="' . $id . '"]';
    $media = $selected_ids ? $this->entityTypeManager->getStorage('media')->load((int) reset($selected_ids)) : NULL;
    $file = $media instanceof MediaInterface && $media->access('view') && in_array($media->bundle(), $state->getAllowedTypeIds(), TRUE) ? ExplorerFile::mediaFile($media) : NULL;
    if (!$file) {
      return $response;
    }
    // The media type may allow formats that the picker does not, such as a
    // GIF for an operation that only takes PNG and JPEG.
    $parameters = $state->getOpenerParameters();
    $picker = [
      '#media_type' => $parameters['media_type'] ?? 'image',
      '#extensions' => $parameters['extensions'] ?? NULL,
    ];
    if (!ExplorerFile::accepts($file, $picker)) {
      return $response->addCommand(new MessageCommand((string) new TranslatableMarkup('That media item has a @type file. Accepted: @extensions.', [
        '@type' => strtoupper(pathinfo((string) $file->getFilename(), PATHINFO_EXTENSION)),
        '@extensions' => ExplorerFile::extensionsLabel(ExplorerFile::extensions($picker)),
      ]), $messages, ['type' => 'error']));
    }
    // The picker shows the preview when the attribute changes.
    $preview = Json::encode(ExplorerFile::previewData($file, (string) new TranslatableMarkup('the media library')));
    return $response
      ->addCommand(new InvokeCommand('[data-aie-file-media-value="' . $id . '"]', 'val', [(string) $media->id()]))
      ->addCommand(new InvokeCommand('[data-aie-file-media="' . $id . '"]', 'attr', ['data-aie-file-preview', $preview]))
      // A refusal from an earlier pick no longer applies.
      ->addCommand(new HtmlCommand($messages, ''));
  }

}
