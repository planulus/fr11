<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Traits;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerRunArchive;
use Drupal\ai_api_explorer\ExplorerRunArchiveTooLargeException;
use Drupal\ai_api_explorer\ExplorerRunExport;
use Drupal\ai_api_explorer\ExplorerRunManager;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\file\FileInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Export and Import of explorer runs, as JSON or as a .tar.gz archive.
 *
 * @internal
 *   Part of \Drupal\ai_api_explorer\AiApiExplorerPluginBase, split out
 *   for readability. Explorers extend that class instead of using this
 *   trait.
 */
trait ExplorerImportExportTrait {

  /**
   * The form state key that holds the input read from an imported file.
   */
  protected const IMPORT_KEY = 'aie_import';

  /**
   * The name of the field the JSON is pasted into.
   */
  protected const IMPORT_FIELD = 'explorer_import';

  /**
   * The name of the checkbox that takes the provider from the file.
   */
  protected const IMPORT_SETTINGS_FIELD = 'explorer_import_settings';

  /**
   * The name of the button that submits the import dialog.
   */
  protected const IMPORT_BUTTON = 'aie_explorer_import';

  /**
   * The name of the archive field of the import dialog.
   */
  protected const IMPORT_ARCHIVE_FIELD = 'explorer_import_archive';

  /**
   * The start of the name of the Export button of a run.
   *
   * The UUID of the run follows it, so every card has its own button.
   */
  protected const EXPORT_ARCHIVE_BUTTON = 'aie_explorer_export_archive';

  /**
   * Returns whether this explorer offers Export JSON and Import JSON.
   *
   * A whole run of these explorers is text or numbers, so plain JSON holds
   * it. The explorers that take or return images, audio or video need an
   * archive instead; see issue #3586881.
   *
   * @return bool
   *   TRUE when the explorer exports and imports JSON.
   */
  protected function supportsJsonExport(): bool {
    return FALSE;
  }

  /**
   * Returns whether this explorer offers Export and Import as a .tar.gz.
   *
   * These explorers take or return images, audio or video. Plain JSON cannot
   * hold those, so a run travels as an archive of run.json and its files.
   *
   * @return bool
   *   TRUE when the explorer exports and imports an archive.
   */
  protected function supportsArchiveExport(): bool {
    return FALSE;
  }

  /**
   * Returns whether this explorer offers Export and Import at all.
   *
   * @return bool
   *   TRUE when either the JSON export or the archive is offered.
   */
  protected function supportsImportExport(): bool {
    return $this->supportsJsonExport() || $this->supportsArchiveExport();
  }

  /**
   * Returns the input keys that hold a file ID, with the kind of file.
   *
   * The key says where the file ID sits in the input of a run, with a dot
   * between the steps when it sits in a nested array. The value is the media
   * type, image, audio or video, which decides what an import takes.
   *
   * @return array
   *   Media types keyed by their place in the input.
   */
  protected function archiveFileKeys(): array {
    return [];
  }

  /**
   * Returns the extensions an import accepts for a kind of file.
   *
   * The same list the input picker offers, so an archive cannot carry a file
   * that could not have been uploaded in the first place.
   *
   * @param string $media_type
   *   The media type: image, audio or video.
   *
   * @return string
   *   The extensions, separated by spaces.
   */
  protected function archiveExtensions(string $media_type): string {
    foreach ((array) ($this->pluginDefinition['operation_types'] ?? []) as $operation) {
      if (isset(ExplorerFile::OPERATION_EXTENSIONS[$operation][$media_type])) {
        return ExplorerFile::OPERATION_EXTENSIONS[$operation][$media_type];
      }
    }
    return ExplorerFile::EXTENSIONS[$media_type] ?? '';
  }

  /**
   * Builds the archive of a run.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run to export.
   *
   * @return array
   *   What run.json holds, and the contents of the files keyed by their path
   *   in the archive.
   */
  protected function buildArchive(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $provider = is_array($input['provider'] ?? NULL) ? $input['provider'] : NULL;
    unset($input['provider']);
    $files = [];
    $input = $this->exportArchiveInput($run, $input, $files);
    foreach (array_values($this->archiveOutputFiles($run)) as $index => $file) {
      $contents = self::fileContents($file);
      if ($contents !== NULL) {
        $files[ExplorerRunArchive::OUTPUT_DIRECTORY . $index . '-' . self::archiveFileName($file)] = $contents;
      }
    }
    return [$this->exportEnvelope($run, $input, $provider), $files];
  }

  /**
   * Puts the input files in the archive and names them in the input.
   *
   * A file ID means nothing on another site, so it is replaced by the path
   * of the file in the archive, its name and its MIME type. An explorer that
   * has to shape its input further overrides this.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run being exported.
   * @param array $input
   *   The stored input, without the provider.
   * @param array $files
   *   The files of the archive so far, keyed by path. Files are added here.
   *
   * @return array
   *   The input as run.json holds it.
   */
  protected function exportArchiveInput(ExplorerRunInterface $run, array $input, array &$files): array {
    $run_files = [];
    foreach ($run->getFiles() as $file) {
      $run_files[(int) $file->id()] = $file;
    }
    $index = 0;
    foreach ($this->archiveFileKeys() as $key => $media_type) {
      $path = explode('.', $key);
      $file = $run_files[(int) (NestedArray::getValue($input, $path) ?? 0)] ?? NULL;
      $contents = $file instanceof FileInterface ? self::fileContents($file) : NULL;
      if ($contents === NULL) {
        // A file that is gone leaves no trace in the export, so an import
        // simply has nothing to put in that field.
        NestedArray::unsetValue($input, $path);
        continue;
      }
      $in_archive = ExplorerRunArchive::INPUT_DIRECTORY . $index++ . '-' . self::archiveFileName($file);
      $files[$in_archive] = $contents;
      NestedArray::setValue($input, $path, [
        'path' => $in_archive,
        'filename' => (string) $file->getFilename(),
        'mime_type' => (string) $file->getMimeType(),
      ]);
    }
    return $input;
  }

  /**
   * Returns the files a run got back from the provider.
   *
   * Every file of the run that is not one of its inputs.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   The files.
   */
  protected function archiveOutputFiles(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $used = [];
    foreach (array_keys($this->archiveFileKeys()) as $key) {
      $fid = (int) (NestedArray::getValue($input, explode('.', $key)) ?? 0);
      if ($fid !== 0) {
        $used[$fid] = TRUE;
      }
    }
    return array_filter($run->getFiles(), fn (FileInterface $file): bool => !isset($used[(int) $file->id()]));
  }

  /**
   * Reads a file, or returns NULL when it cannot be read.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   *
   * @return string|null
   *   The contents, or NULL.
   *
   * @throws \Drupal\ai_api_explorer\ExplorerRunArchiveTooLargeException
   *   When the file is larger than an import reads.
   */
  protected static function fileContents(FileInterface $file): ?string {
    if ((int) $file->getSize() > ExplorerRunArchive::MAX_BYTES) {
      throw ExplorerRunArchive::fileTooLarge((string) $file->getFilename());
    }
    $contents = @file_get_contents($file->getFileUri());
    return is_string($contents) ? $contents : NULL;
  }

  /**
   * Returns the name a file gets inside the archive.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   *
   * @return string
   *   A short name with nothing in it but letters, digits, dot, dash and
   *   underscore, so the path in the archive stays simple everywhere.
   */
  protected static function archiveFileName(FileInterface $file): string {
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $file->getFilename()) ?? '';
    return trim(substr($name, 0, 80), '-.') ?: 'file';
  }

  /**
   * Returns the format name this explorer writes and accepts.
   *
   * @return string
   *   The format name, such as ai_api_explorer_rerank.
   */
  protected function exportFormat(): string {
    return ExplorerRunExport::format($this->getPluginId());
  }

  /**
   * Builds the export of a run, which Import JSON reads back.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run to export.
   *
   * @return array
   *   The export, ready to be written as JSON.
   */
  protected function exportRun(ExplorerRunInterface $run): array {
    $input = $run->getInput();
    $provider = is_array($input['provider'] ?? NULL) ? $input['provider'] : NULL;
    unset($input['provider']);
    return $this->exportEnvelope($run, $this->exportInput($run, $input), $provider);
  }

  /**
   * Wraps an input in what every export writes around it.
   *
   * The JSON export and the archive write the same run.json, so they share
   * this. Only the way the files inside the input are named differs.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run being exported.
   * @param array $input
   *   The input, already shaped for the file.
   * @param array|null $provider
   *   The provider settings of the run, or NULL when it has none.
   *
   * @return array
   *   The export.
   */
  private function exportEnvelope(ExplorerRunInterface $run, array $input, ?array $provider): array {
    $export = [
      'format' => $this->exportFormat(),
      'version' => ExplorerRunExport::VERSION,
      'title' => (string) $run->label(),
      'input' => $input,
    ];
    if ($provider !== NULL) {
      $export['settings']['provider'] = $provider;
    }
    if ($run->getStatus() === ExplorerRunStatus::Success && $run->getOutput()) {
      $export['response'] = $run->getOutput();
    }
    return $export;
  }

  /**
   * Shapes the input of a run for the export.
   *
   * The provider is taken out before this runs, as it is exported under the
   * settings. Explorers that keep something in the input which only means
   * something on this site, such as a file ID, drop it here.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run being exported.
   * @param array $input
   *   The stored input, without the provider.
   *
   * @return array
   *   The input as the file holds it.
   */
  protected function exportInput(ExplorerRunInterface $run, array $input): array {
    return $input;
  }

  /**
   * Builds the Export JSON action of a run card.
   *
   * Explorers add this beside parent::runActions(), which returns nothing
   * for a run that was never saved: without run history a run stays unsaved,
   * and the export works all the same.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run to export.
   *
   * @return array
   *   The action, or an empty array when there is nothing to export.
   */
  protected function exportRunAction(ExplorerRunInterface $run): array {
    if (!$run->getInput()) {
      return [];
    }
    $name = preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $run->label())) ?: $this->getPluginId();
    return [
      'export' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => ExplorerUi::icon('download', 15),
        '#attributes' => [
          'type' => 'button',
          'class' => ['aie-icon-btn'],
          'aria-label' => (string) $this->t('Export JSON'),
          'title' => (string) $this->t('Export JSON'),
          'data-aie-export' => Json::encode($this->exportRun($run)),
          'data-aie-export-name' => trim(substr($name, 0, 60), '-') . '.json',
        ],
        '#attached' => ['library' => ['ai_api_explorer/explorer.export']],
      ],
    ];
  }

  /**
   * Builds the Export button of a run card.
   *
   * It is a submit button rather than a link, because with run history off,
   * which is the default, the run is only in the form state and no URL can
   * reach it. Nothing is validated: an export does not need the form to be
   * filled in.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   The button, or an empty array for a run with no input.
   */
  protected function exportArchiveAction(ExplorerRunInterface $run): array {
    if (!$run->getInput()) {
      return [];
    }
    return [
      'export_archive' => [
        '#type' => 'submit',
        '#value' => $this->t('Export'),
        '#name' => self::EXPORT_ARCHIVE_BUTTON . '__' . $run->uuid(),
        '#submit' => ['::submitForm'],
        '#limit_validation_errors' => [],
        '#attributes' => [
          'class' => ['aie-btn', 'aie-btn--sm', 'aie-btn--ghost'],
          'title' => (string) $this->t('Export this run and its files as a .tar.gz archive'),
        ],
      ],
    ];
  }

  /**
   * Returns the UUID of the run whose Export button was pressed.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return string|null
   *   The UUID, or NULL when this is not an export.
   */
  protected function archiveExportRequest(FormStateInterface $form_state): ?string {
    $name = (string) ($form_state->getTriggeringElement()['#name'] ?? '');
    $prefix = self::EXPORT_ARCHIVE_BUTTON . '__';
    if (!str_starts_with($name, $prefix)) {
      // When the form has no button by the posted name, the form API takes
      // its first button, which is the run, so a stale form would send the
      // question again. The browser posts only the button that was pressed,
      // so its name in the input still says this was an export.
      $name = '';
      foreach (array_keys((array) $form_state->getUserInput()) as $key) {
        if (is_string($key) && str_starts_with($key, $prefix)) {
          $name = $key;
          break;
        }
      }
    }
    return $name !== '' ? substr($name, strlen($prefix)) : NULL;
  }

  /**
   * Answers an export with the archive as a download.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $uuid
   *   The UUID of the run to export.
   */
  protected function exportArchiveResponse(FormStateInterface $form_state, string $uuid): void {
    $run = NULL;
    foreach ($this->runManager()->getRuns($this->getPluginId(), $form_state, 100) as $candidate) {
      if ($candidate->uuid() === $uuid) {
        $run = $candidate;
        break;
      }
    }
    if (!$run instanceof ExplorerRunInterface) {
      $form_state->setRebuild();
      $this->messenger()->addError($this->t('That run is not there any more.'));
      return;
    }
    try {
      [$export, $files] = $this->buildArchive($run);
    }
    catch (ExplorerRunArchiveTooLargeException $exception) {
      $form_state->setRebuild();
      $this->messenger()->addError($exception->getMessage());
      return;
    }
    $path = $this->runManager()->temporaryPath('aie-export-');
    if ($path === NULL) {
      $form_state->setRebuild();
      $this->messenger()->addError($this->t('The archive could not be built.'));
      return;
    }
    try {
      ExplorerRunArchive::write($path, $export, $files);
    }
    catch (ExplorerRunArchiveTooLargeException $exception) {
      @unlink($path);
      $form_state->setRebuild();
      $this->messenger()->addError($exception->getMessage());
      return;
    }
    catch (\RuntimeException) {
      @unlink($path);
      $form_state->setRebuild();
      $this->messenger()->addError($this->t('The archive could not be built.'));
      return;
    }
    $response = new BinaryFileResponse($path);
    $response->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $this->exportArchiveName($run), $this->getPluginId() . '.' . ExplorerRunArchive::EXTENSION);
    $response->deleteFileAfterSend(TRUE);
    // The form builder removes a cached form once a submit is answered with
    // a response. The page stays open while the archive downloads, and
    // without run history its runs are only in that cached form, so the next
    // Export or run on the page needs it to still be there.
    $form_state->disableCache();
    $form_state->setResponse($response);
  }

  /**
   * Returns the name the exported archive is downloaded under.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return string
   *   The file name.
   */
  protected function exportArchiveName(ExplorerRunInterface $run): string {
    $name = preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $run->label())) ?: $this->getPluginId();
    return (trim(substr($name, 0, 60), '-') ?: $this->getPluginId()) . '.' . ExplorerRunArchive::EXTENSION;
  }

  /**
   * Returns the ID of this explorer's import dialog.
   *
   * @return string
   *   The element ID.
   */
  protected function importDialogId(): string {
    return 'aie-import-' . Html::getId($this->getPluginId());
  }

  /**
   * Returns the title of the import, for the dialog and the button opening it.
   *
   * An explorer that imports files imports an archive, not JSON.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The title.
   */
  protected function importTitle(): TranslatableMarkup {
    return $this->supportsArchiveExport() ? $this->t('Import archive') : $this->t('Import JSON');
  }

  /**
   * Builds the button that opens the import dialog.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   The label, or NULL for the title of the dialog it opens.
   *
   * @return array
   *   The button.
   */
  protected function importButton(string|TranslatableMarkup|null $label = NULL): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => Markup::create(ExplorerUi::icon('upload', 16) . Html::escape((string) ($label ?? $this->importTitle()))),
      '#attributes' => [
        'type' => 'button',
        'class' => ['aie-btn'],
        'data-aie-dialog-open' => $this->importDialogId(),
        'aria-haspopup' => 'dialog',
      ],
      '#attached' => ['library' => ['ai_api_explorer/explorer.export']],
    ];
  }

  /**
   * Returns what the import dialog says above the field.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The text, or NULL for the default.
   */
  protected function importIntro(): string|TranslatableMarkup|null {
    return NULL;
  }

  /**
   * Builds the dialog that takes a file or pasted JSON.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $intro
   *   What the dialog says above the field, or NULL for the default.
   *
   * @return array
   *   The dialog.
   */
  protected function buildImportDialog(string|TranslatableMarkup|null $intro = NULL): array {
    $id = $this->importDialogId();
    $archive = $this->supportsArchiveExport();
    $title = $this->importTitle();
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-import']],
      // Filtered markup would drop the dialog element.
      '#prefix' => Markup::create('<dialog id="' . Html::escape($id) . '" class="aie-dialog" aria-labelledby="' . Html::escape($id) . '-title">'),
      '#suffix' => Markup::create('</dialog>'),
      'head' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => Markup::create('<h2 id="' . Html::escape($id) . '-title">' . Html::escape((string) $title) . '</h2>'
          . '<button type="button" class="aie-icon-btn" data-aie-dialog-close aria-label="' . Html::escape((string) $this->t('Close')) . '">' . ExplorerUi::icon('close', 18) . '</button>'),
        '#attributes' => ['class' => ['aie-dialog__head']],
      ],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-dialog__body']],
        'intro' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $intro ?? ($archive
            ? $this->t('Open a run from an archive made with Export.')
            : $this->t('Open a run from a file made with Export JSON, or paste the same JSON.')),
        ],
      ] + ($archive ? [
        self::IMPORT_ARCHIVE_FIELD => [
          '#type' => 'managed_file',
          '#title' => $this->t('Archive'),
          '#upload_location' => $this->runManager()->getImportDirectory(),
          '#upload_validators' => [
            'FileExtension' => ['extensions' => ExplorerRunArchive::EXTENSION],
            'FileSizeLimit' => ['fileLimit' => ExplorerRunArchive::MAX_BYTES],
          ],
          '#accept' => '.' . ExplorerRunArchive::EXTENSION,
          '#description' => $this->t('A .tar.gz archive of at most @size.', [
            '@size' => ByteSizeMarkup::create(ExplorerRunArchive::MAX_BYTES),
          ]),
        ],
      ] : [
        'file' => [
          '#type' => 'html_tag',
          '#tag' => 'label',
          '#value' => Markup::create('<span>' . Html::escape((string) $this->t('Choose a JSON file')) . '</span> <input type="file" accept=".json,application/json" data-aie-import-file>'),
          '#attributes' => ['class' => ['aie-import__file']],
        ],
        self::IMPORT_FIELD => [
          '#type' => 'textarea',
          '#title' => $this->t('JSON'),
          '#rows' => 8,
          '#attributes' => [
            'class' => ['aie-import__code'],
            'spellcheck' => 'false',
            'data-aie-import-json' => '',
          ],
        ],
      ]) + [
        self::IMPORT_SETTINGS_FIELD => [
          '#type' => 'checkbox',
          '#title' => $this->t('Also use the provider and model saved in the file'),
          '#default_value' => TRUE,
        ],
      ],
      'foot' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['aie-dialog__foot']],
        'submit' => [
          '#type' => 'submit',
          '#value' => $this->t('Import'),
          '#name' => self::IMPORT_BUTTON,
          '#button_type' => 'primary',
          '#submit' => ['::submitForm'],
          '#limit_validation_errors' => [
            [self::IMPORT_FIELD],
            [self::IMPORT_SETTINGS_FIELD],
            [self::IMPORT_ARCHIVE_FIELD],
          ],
        ],
      ],
      '#attached' => ['library' => ['ai_api_explorer/explorer.export']],
    ];
  }

  /**
   * Returns whether the form was submitted by the Import button.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return bool
   *   TRUE when this is an import.
   */
  protected function isImportRequest(FormStateInterface $form_state): bool {
    return ($form_state->getTriggeringElement()['#name'] ?? '') === self::IMPORT_BUTTON;
  }

  /**
   * Reads the pasted JSON and fills the form with it.
   *
   * The imported input is put in the form state, where getEditedRunInput()
   * finds it, so every field that already shows a stored run shows this too.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function importRun(FormStateInterface $form_state): void {
    $form_state->setRebuild();
    if ($this->supportsArchiveExport()) {
      $this->importRunArchive($form_state);
      return;
    }
    try {
      $read = ExplorerRunExport::read((string) $form_state->getValue(self::IMPORT_FIELD), $this->exportFormat());
    }
    catch (\InvalidArgumentException $exception) {
      $this->messenger()->addError($exception->getMessage());
      return;
    }
    $input = $this->importInput($read['input']);
    if (!$input) {
      $this->messenger()->addError($this->t('The file holds nothing this explorer can use.'));
      return;
    }
    $this->applyImportedInput($form_state, $input, $read['settings']);
  }

  /**
   * Reads the uploaded archive and fills the form with it.
   *
   * The archive itself is deleted once it has been read: it was uploaded to
   * be imported, and its files are saved again as run files.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function importRunArchive(FormStateInterface $form_state): void {
    $uploaded = (array) $form_state->getValue(self::IMPORT_ARCHIVE_FIELD);
    $file = $this->runManager()->loadOwnUpload((int) (reset($uploaded) ?: 0));
    $path = $file instanceof FileInterface ? $this->runManager()->filePath($file) : NULL;
    if ($path === NULL) {
      $this->messenger()->addError($this->t('Choose an archive to import.'));
      return;
    }
    try {
      $archive = ExplorerRunArchive::open($path, $this->exportFormat());
      $input = $this->importArchiveInput($archive);
    }
    catch (\InvalidArgumentException $exception) {
      $this->messenger()->addError($exception->getMessage());
      $file->delete();
      return;
    }
    $settings = $archive->getSettings();
    $file->delete();
    if (!$input) {
      $this->messenger()->addError($this->t('The archive holds nothing this explorer can use.'));
      return;
    }
    $this->applyImportedInput($form_state, $input, $settings);
  }

  /**
   * Turns an archive into the input to fill the form with.
   *
   * The keys that hold a file are replaced by the ID of the file saved from
   * the archive. Everything else goes through importInput(), the same way a
   * JSON import does.
   *
   * A run is imported whole or not at all. When one file the archive names
   * cannot be taken, the files already saved from it are deleted again and
   * the import fails, so the form never shows half a run as imported.
   *
   * @param \Drupal\ai_api_explorer\ExplorerRunArchive $archive
   *   The archive.
   *
   * @return array
   *   The input, or an empty array when there is nothing usable in it.
   *
   * @throws \InvalidArgumentException
   *   When the archive names a file that it does not hold, that cannot be
   *   read, or that this explorer does not take.
   */
  protected function importArchiveInput(ExplorerRunArchive $archive): array {
    $raw = $archive->getInput();
    $input = $this->importInput($raw);
    if (!$input) {
      return [];
    }
    $saved = [];
    try {
      foreach ($this->archiveFileKeys() as $key => $media_type) {
        $path = explode('.', $key);
        NestedArray::unsetValue($input, $path);
        $entry = NestedArray::getValue($raw, $path);
        // Export leaves out a file the run no longer has, so a missing key
        // is a field without a file. Anything else must name a file.
        if (empty($entry)) {
          continue;
        }
        if (!is_array($entry) || !is_string($entry['path'] ?? NULL)) {
          throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive names a file for "@key" without saying where it is.', ['@key' => $key]));
        }
        $file = $this->importArchiveFile($archive, $entry, $media_type);
        $saved[] = $file;
        NestedArray::setValue($input, $path, (int) $file->id());
      }
    }
    catch (\Throwable $exception) {
      foreach ($saved as $file) {
        $file->delete();
      }
      throw $exception;
    }
    return $input;
  }

  /**
   * Saves one file out of an archive, when the explorer accepts it.
   *
   * @param \Drupal\ai_api_explorer\ExplorerRunArchive $archive
   *   The archive.
   * @param array $entry
   *   The file as run.json names it: path, filename and mime_type.
   * @param string $media_type
   *   The media type the field takes: image, audio or video.
   *
   * @return \Drupal\file\FileInterface
   *   The saved file.
   *
   * @throws \InvalidArgumentException
   *   When the archive does not hold the file, it cannot be read, or the
   *   explorer does not take it. The message says which.
   */
  protected function importArchiveFile(ExplorerRunArchive $archive, array $entry, string $media_type): FileInterface {
    $in_archive = (string) $entry['path'];
    $name = basename((string) ($entry['filename'] ?? '')) ?: basename($in_archive);
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?? '';
    $name = trim(substr($name, 0, 80), '-.');
    $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    $allowed = array_filter(explode(' ', $this->archiveExtensions($media_type)));
    if ($name === '' || !in_array($extension, $allowed, TRUE)) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds "@name", which this explorer does not take. Accepted: @allowed.', [
        '@name' => is_scalar($entry['filename'] ?? NULL) ? (string) $entry['filename'] : $in_archive,
        '@allowed' => implode(', ', $allowed),
      ]));
    }
    if (!$archive->has($in_archive)) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive names "@name" but does not hold it.', ['@name' => $in_archive]));
    }
    // Throws \InvalidArgumentException itself when the entry cannot be read.
    $contents = $archive->read($in_archive);
    // The extension says what the file should be; for an image the bytes are
    // read as well, so a renamed file is not saved as something it is not.
    if ($media_type === 'image' && @getimagesizefromstring($contents) === FALSE) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The file "@name" in the archive is not an image.', ['@name' => $name]));
    }
    if ($contents === '') {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The file "@name" in the archive is empty.', ['@name' => $name]));
    }
    return $this->runManager()->saveFile($contents, $name);
  }

  /**
   * Puts an imported input in the form state for the fields to pick up.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $input
   *   The input to fill the form with.
   * @param array $settings
   *   The settings from the file, which may hold the provider.
   */
  private function applyImportedInput(FormStateInterface $form_state, array $input, array $settings): void {
    $provider = $settings['provider'] ?? NULL;
    if ($form_state->getValue(self::IMPORT_SETTINGS_FIELD) && is_array($provider)) {
      $input['provider'] = array_intersect_key($provider, array_flip(['provider', 'model', 'config', 'use_default']));
    }

    // The fields show the imported values, not what was typed before. Only
    // these keys go: the form ID and build ID must stay, or an AJAX request
    // is answered with a whole page. The picked model goes only when the
    // file's provider replaces it.
    // A file picker is named after its field, not after the input key that
    // holds the file ID ("audio" shows "fid"), so the pickers are cleared by
    // name. An import replaces every file the form shows.
    // Other fields are named unlike their input key too ("label_mode" shows
    // "mode"), so every field of the form is cleared: an import replaces the
    // run, as Edit on a stored run does, and a field the file says nothing
    // about shows its default.
    $user_input = $form_state->getUserInput();
    $keys = [
      ...$this->importFormKeys($input),
      ...self::filePickerNames($form_state->getCompleteForm()),
      ...array_diff(self::fieldNames($form_state->getCompleteForm()), ['provider']),
      self::IMPORT_FIELD,
      self::IMPORT_ARCHIVE_FIELD,
    ];
    foreach ($keys as $key) {
      unset($user_input[$key]);
    }
    $form_state->setUserInput($user_input);
    $form_state->set(self::IMPORT_KEY, $input);
    $this->messenger()->addStatus($this->t('Imported the run from the file.'));
  }

  /**
   * Keeps the parts of an imported input this explorer knows.
   *
   * The JSON can come from anyone, so each explorer keeps only the keys and
   * the types it expects and drops the rest.
   *
   * @param array $input
   *   The input as the file holds it.
   *
   * @return array
   *   The input to fill the form with, or an empty array when there is
   *   nothing usable in it.
   */
  protected function importInput(array $input): array {
    return $input;
  }

  /**
   * Returns the form fields an import fills, by their top-level name.
   *
   * What was typed in these fields is dropped, so they show the imported
   * values. The fields are named like the keys of the input; an explorer
   * with a field that is worked out from another value adds it here.
   *
   * @param array $input
   *   The input from importInput(), with the provider when the file's
   *   provider is used.
   *
   * @return string[]
   *   The top-level names of the fields.
   */
  protected function importFormKeys(array $input): array {
    return array_keys($input);
  }

  /**
   * Returns the top-level names of the file pickers in a form.
   *
   * @param array $element
   *   The form, or a part of it.
   *
   * @return string[]
   *   The first part of the #parents of each ai_api_explorer_file element.
   */
  protected static function filePickerNames(array $element): array {
    $names = [];
    if (($element['#type'] ?? NULL) === 'ai_api_explorer_file' && isset($element['#parents'][0])) {
      $names[] = (string) $element['#parents'][0];
    }
    foreach (Element::children($element) as $key) {
      if (is_array($element[$key])) {
        $names = [...$names, ...self::filePickerNames($element[$key])];
      }
    }
    return array_values(array_unique($names));
  }

  /**
   * Returns the top-level names of the fields in a form.
   *
   * Buttons and the values the form API posts for itself, such as the build
   * ID and the token, are left out.
   *
   * @param array $element
   *   The form, or a part of it.
   *
   * @return string[]
   *   The first part of the #parents of each field.
   */
  protected static function fieldNames(array $element): array {
    $names = [];
    $name = $element['#parents'][0] ?? NULL;
    if (!empty($element['#input']) && empty($element['#is_button']) && is_string($name) && !str_starts_with($name, 'form_')) {
      $names[] = $name;
    }
    foreach (Element::children($element) as $key) {
      if (is_array($element[$key])) {
        $names = [...$names, ...self::fieldNames($element[$key])];
      }
    }
    return array_values(array_unique($names));
  }

  /**
   * Keeps the entries of an imported input that are plain values.
   *
   * An archive can come from anyone, so only scalars and lists of scalars
   * survive. Anything deeper is dropped, and the file entries are put back
   * afterwards by importArchiveInput() from the archive itself.
   *
   * @param array $input
   *   The input as the file holds it.
   * @param array $drop
   *   Keys to leave out, such as ones that only mean something on the site
   *   the run came from.
   *
   * @return array
   *   The entries to fill the form with.
   */
  protected static function importPlainValues(array $input, array $drop = []): array {
    $kept = [];
    foreach ($input as $key => $value) {
      if (!is_string($key) || in_array($key, $drop, TRUE)) {
        continue;
      }
      if (is_scalar($value)) {
        $kept[$key] = $value;
      }
      elseif (is_array($value) && count($value) === count(array_filter($value, 'is_scalar'))) {
        $kept[$key] = array_values($value);
      }
    }
    return $kept;
  }

  /**
   * Returns a value from an imported file as text.
   *
   * @param mixed $value
   *   The value from the file.
   *
   * @return string
   *   The text, or an empty string when the value is not a scalar.
   */
  protected static function importText(mixed $value): string {
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Returns a value from an imported file as a list of texts.
   *
   * @param mixed $value
   *   The value from the file.
   * @param bool $keep_empty
   *   Whether to keep the entries that are empty.
   *
   * @return string[]
   *   The texts, as a list.
   */
  protected static function importTextList(mixed $value, bool $keep_empty = FALSE): array {
    if (!is_array($value)) {
      return [];
    }
    $texts = array_map(static fn (mixed $item): string => self::importText($item), $value);
    return array_values($keep_empty ? $texts : array_filter($texts, static fn (string $item): bool => $item !== ''));
  }

  /**
   * Returns the run manager.
   */
  abstract protected function runManager(): ExplorerRunManager;

}
