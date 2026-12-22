<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\ai_api_explorer\Element\ExplorerFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerRunManager;
use Drupal\file\FileInterface;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\media_library\MediaLibraryState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests each source of the explorer input picker: recent, media and upload.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ExplorerFileTest extends KernelTestBase implements FormInterface {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'image',
    'field',
    'key',
    'ai',
    'ai_api_explorer',
  ];

  /**
   * The properties of the picker under test.
   */
  private array $properties = [];

  /**
   * The run manager.
   */
  private ExplorerRunManager $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('ai_api_explorer_run');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'image', 'ai_api_explorer']);
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->setUpCurrentUser([], ['access ai prompt']);
    $this->manager = $this->container->get('ai_api_explorer.run_manager');
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_api_explorer_file_test';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['image'] = $this->properties + [
      '#type' => 'ai_api_explorer_file',
      '#title' => 'Source image',
      '#media_type' => 'image',
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * Submits the picker with values and returns the form state.
   */
  private function submit(array $value): FormStateInterface {
    $form_state = (new FormState())->setValues(['image' => $value]);
    $this->container->get('form_builder')->submitForm($this, $form_state);
    return $form_state;
  }

  /**
   * Returns a PNG file of a size, owned by the current user.
   */
  private function png(int $width = 3, int $height = 2, string $name = 'pic.png'): FileInterface {
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);
    return $this->manager->saveFile((string) ob_get_clean(), $name, 'image/png');
  }

  /**
   * Returns a GIF file owned by the current user, stored by the explorers.
   */
  private function gif(string $name = 'anim.gif'): FileInterface {
    $image = imagecreatetruecolor(3, 2);
    ob_start();
    imagegif($image);
    return $this->manager->saveFile((string) ob_get_clean(), $name, 'image/gif');
  }

  /**
   * Stores a run that made files, so they are recent results.
   */
  private function storeRun(FileInterface ...$files): void {
    $this->manager->record($this->manager->create('text_to_image_generator', [
      'status' => ExplorerRunStatus::Success->value,
      'files' => $files,
    ]));
  }

  /**
   * Builds the picker form for a request with a ?file= query.
   */
  private function formWithFileQuery(int $fid): array {
    $request = Request::create('/', 'GET', ['file' => $fid]);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $this->container->get('request_stack')->push($request);
    $form = $this->container->get('form_builder')->getForm($this);
    $this->container->get('request_stack')->pop();
    return $form;
  }

  /**
   * Tests the recent results source.
   */
  public function testRecentSource(): void {
    $file = $this->png();
    $run = $this->manager->create('text_to_image_generator', [
      'status' => ExplorerRunStatus::Success->value,
      'files' => [$file],
    ]);
    $this->manager->record($run);

    $form = $this->container->get('form_builder')->getForm($this);
    $key = 'recent:' . $file->id();
    $this->assertArrayHasKey($key, $form['image']['choice']['#options']);
    $this->assertSame($key, $form['image']['choice']['#default_value']);
    // The preview gets the type, size and dimensions.
    $preview = Json::decode($form['image']['choice'][$key]['#wrapper_attributes']['data-aie-file-preview']);
    $this->assertSame('pic.png', $preview['name']);
    $this->assertSame('image/png', $preview['mime']);
    $this->assertSame((int) $file->getSize(), $preview['size']);
    $this->assertSame([3, 2], [$preview['width'], $preview['height']]);

    $form_state = $this->submit(['choice' => $key]);
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame(['fid' => (int) $file->id(), 'source' => 'recent'], $form_state->getValue('image'));

    // A file of another user cannot be picked.
    $other = $this->createUser(['access ai prompt']);
    $file->setOwnerId((int) $other->id())->save();
    $form_state = $this->submit(['choice' => $key]);
    $this->assertNotEmpty($form_state->getErrors());
  }

  /**
   * Tests that "Use as source" of an unsaved run picks its file.
   */
  public function testSourceWithoutHistory(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $file = $this->png();
    $request = Request::create('/', 'GET', ['file' => $file->id()]);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $this->container->get('request_stack')->push($request);

    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertSame('recent:' . $file->id(), $form['image']['choice']['#default_value']);

    // An optional picker, such as a mask, stays empty.
    $this->properties = ['#required' => FALSE];
    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertSame('none', $form['image']['choice']['#default_value']);

    // Nor is a file of another user taken.
    $this->properties = [];
    $file->setOwnerId((int) $this->createUser()->id())->save();
    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertSame('upload', $form['image']['choice']['#default_value']);
  }

  /**
   * Tests the upload source and the extensions it accepts.
   */
  public function testUploadSource(): void {
    $this->properties = ['#operation_type' => 'speech_to_text', '#media_type' => 'audio'];
    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertSame('.mp3,.m4a,.mp4,.wav,.webm,.ogg,.flac', $form['image']['upload']['upload']['#attributes']['accept']);
    $this->assertSame('mp3 m4a mp4 wav webm ogg flac', $form['image']['upload']['#upload_validators']['FileExtension']['extensions']);
    $this->assertStringContainsString('accept=".mp3,.m4a,.mp4,.wav,.webm,.ogg,.flac"', (string) $this->render($form));

    // Explicit extensions win; without either the media type decides.
    $this->properties = ['#operation_type' => 'speech_to_text', '#media_type' => 'audio', '#extensions' => 'wav'];
    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertSame('.wav', $form['image']['upload']['upload']['#attributes']['accept']);
    $this->assertSame(ExplorerFile::EXTENSIONS['image'], ExplorerFile::extensions(['#media_type' => 'image']));

    $this->properties = [];
    $file = $this->png();
    $form_state = $this->submit(['choice' => 'upload', 'upload' => ['fids' => (string) $file->id()]]);
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame(['fid' => (int) $file->id(), 'source' => 'upload'], $form_state->getValue('image'));

    // The preview of the uploaded file is on the upload part.
    $upload = $form_state->getCompleteForm()['image']['upload'];
    $this->assertSame('pic.png', Json::decode($upload['#wrapper_attributes']['data-aie-file-preview'])['name']);

    $form_state = $this->submit(['choice' => 'upload']);
    $this->assertStringContainsString('pick or upload a file', (string) current($form_state->getErrors()));
  }

  /**
   * Tests the media source through the media library.
   */
  public function testMediaLibrarySource(): void {
    $media = $this->setUpMedia(['media', 'media_library', 'views', 'filter']);
    $this->assertTrue(ExplorerFile::hasMediaLibrary());
    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertArrayHasKey('media', $form['image']['choice']['#options']);
    $url = $form['image']['media_library']['open']['#url'];
    $this->assertSame('media_library.ui', $url->getRouteName());
    $state = MediaLibraryState::fromRequest(Request::create('/', 'GET', $url->getOption('query')));
    $this->assertSame(ExplorerFile::MEDIA_LIBRARY_OPENER, $state->getOpenerId());
    $this->assertSame(['image'], $state->getAllowedTypeIds());

    // Only users who may use the explorers may open it.
    $opener = $this->container->get(ExplorerFile::MEDIA_LIBRARY_OPENER);
    $this->assertTrue($opener->checkAccess($state, $this->container->get('current_user'))->isAllowed());
    $this->assertFalse($opener->checkAccess($state, $this->createUser())->isAllowed());

    // Picking an item sets the value and the preview.
    $commands = $opener->getSelectionResponse($state, [$media->id()])->getCommands();
    $this->assertCount(3, $commands);
    $this->assertSame([(string) $media->id()], $commands[0]['args']);
    $this->assertSame('pic.png', Json::decode($commands[1]['args'][1])['name']);
    $this->assertSame((new InvokeCommand('', 'val'))->render()['command'], $commands[0]['command']);
    // It clears a refusal of an earlier pick, in the picker.
    $messages = '[data-aie-file-messages="' . $form['image']['media_library']['#attributes']['data-aie-file-media'] . '"]';
    $this->assertSame('insert', $commands[2]['command']);
    $this->assertSame('html', $commands[2]['method']);
    $this->assertSame($messages, $commands[2]['selector']);
    $this->assertSame('', $commands[2]['data']);

    $this->assertMediaSubmit($media);
  }

  /**
   * Tests the media source as autocomplete when Media Library is off.
   */
  public function testMediaAutocompleteSource(): void {
    $media = $this->setUpMedia(['media']);
    $this->assertFalse(ExplorerFile::hasMediaLibrary());
    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertSame('entity_autocomplete', $form['image']['media']['#type']);
    $this->assertSame(['image' => 'image'], $form['image']['media']['#selection_settings']['target_bundles']);
    $this->assertMediaSubmit($media, $media->label() . ' (' . $media->id() . ')');
  }

  /**
   * Tests that the media source is off without a media type of the kind.
   */
  public function testMediaWithoutType(): void {
    $this->setUpMedia(['media']);
    $this->properties = ['#media_type' => 'audio'];
    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertArrayNotHasKey('media', $form['image']['choice']['#options']);
    $this->assertStringContainsString('no media type holds audio files', (string) $form['image']['media_off']['#value']);
  }

  /**
   * Turns on media and returns an image media item.
   */
  private function setUpMedia(array $modules): MediaInterface {
    $this->enableModules($modules);
    $this->installEntitySchema('media');
    $this->installConfig(['media']);
    if (in_array('media_library', $modules, TRUE)) {
      $this->installConfig(['views', 'media_library']);
    }
    $this->setCurrentUser($this->createUser(['access ai prompt', 'view media']));
    $this->createMediaType('image', ['id' => 'image']);
    $this->createMediaType('file', ['id' => 'document']);
    $media = Media::create(['bundle' => 'image', 'name' => 'Sunset', 'field_media_image' => $this->png()]);
    $media->save();
    return $media;
  }

  /**
   * Asserts that a media item resolves to its file, and other items do not.
   */
  private function assertMediaSubmit(MediaInterface $media, mixed $value = NULL): void {
    $form_state = $this->submit(['choice' => 'media', 'media' => $value ?? (string) $media->id()]);
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame(['fid' => (int) $media->get('field_media_image')->target_id, 'source' => 'media'], $form_state->getValue('image'));

    // An item of a media type for other files is refused.
    $document = Media::create([
      'bundle' => 'document',
      'name' => 'Notes',
      'field_media_file' => $this->png(name: 'notes.png'),
    ]);
    $document->save();
    $form_state = $this->submit(['choice' => 'media', 'media' => (string) $document->id()]);
    $this->assertNotEmpty($form_state->getErrors());
  }

  /**
   * The upload source only takes the user's own upload.
   *
   * The managed file element accepts any public file ID, so a file of
   * another user, or one the explorers did not store, is refused.
   */
  public function testUploadRejectsOtherFiles(): void {
    $this->properties = [];
    $repository = $this->container->get('file.repository');
    $other = $repository->writeData('x', 'public://other.png');
    $other->setOwnerId($this->createUser()->id());
    $other->setPermanent();
    $other->save();
    $form_state = $this->submit(['choice' => 'upload', 'upload' => ['fids' => (string) $other->id()]]);
    $this->assertStringContainsString('That upload is not available', (string) current($form_state->getErrors()));
    $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('file')->loadUnchanged($other->id()));

    // Owned by the user, but not stored by the explorers.
    $mine = $repository->writeData('x', 'public://mine.png');
    $form_state = $this->submit(['choice' => 'upload', 'upload' => ['fids' => (string) $mine->id()]]);
    $this->assertStringContainsString('That upload is not available', (string) current($form_state->getErrors()));
  }

  /**
   * Tests that recent results only offer and take files the picker accepts.
   *
   * Upload checks the extensions, so the other sources must too. Otherwise a
   * provider gets a format the operation does not take.
   */
  public function testRecentRespectsExtensions(): void {
    $png = $this->png();
    $gif = $this->gif();
    $wav = $this->manager->saveFile('RIFF', 'voice.wav', 'audio/wav');
    $this->storeRun($png, $gif, $wav);
    $this->properties = ['#extensions' => 'png jpg jpeg'];

    $options = $this->container->get('form_builder')->getForm($this)['image']['choice']['#options'];
    $this->assertArrayHasKey('recent:' . $png->id(), $options);
    $this->assertArrayNotHasKey('recent:' . $gif->id(), $options);
    $this->assertArrayNotHasKey('recent:' . $wav->id(), $options);

    // A crafted choice is refused too, also for a file of another kind.
    foreach ([$gif, $wav] as $file) {
      $form_state = $this->submit(['choice' => 'recent:' . $file->id()]);
      $this->assertNotEmpty($form_state->getErrors(), $file->getFilename());
    }
    $this->assertSame([], $this->submit(['choice' => 'recent:' . $png->id()])->getErrors());
  }

  /**
   * Tests that an audio picker offers MP4 and WebM again from Recent.
   */
  public function testRecentAudioInVideoContainers(): void {
    $mp4 = $this->manager->saveFile('audio', 'talk.mp4', 'video/mp4');
    $webm = $this->manager->saveFile('audio', 'talk.webm', 'video/webm');
    $mov = $this->manager->saveFile('video', 'clip.mov', 'video/quicktime');
    $this->storeRun($mp4, $webm, $mov);
    $this->properties = ['#media_type' => 'audio', '#operation_type' => 'speech_to_text'];

    $options = $this->container->get('form_builder')->getForm($this)['image']['choice']['#options'];
    $this->assertArrayHasKey('recent:' . $mp4->id(), $options);
    $this->assertArrayHasKey('recent:' . $webm->id(), $options);
    $this->assertArrayNotHasKey('recent:' . $mov->id(), $options);

    // An image picker still offers no video.
    $this->properties = [];
    $options = $this->container->get('form_builder')->getForm($this)['image']['choice']['#options'];
    $this->assertArrayNotHasKey('recent:' . $mp4->id(), $options);
  }

  /**
   * Tests that an upload value cannot bring in a run file of another kind.
   */
  public function testUploadRespectsExtensions(): void {
    $this->properties = ['#extensions' => 'png'];
    $form_state = $this->submit(['choice' => 'upload', 'upload' => ['fids' => (string) $this->gif()->id()]]);
    $this->assertSame('Source image accepts PNG. Pick another file.', (string) current($form_state->getErrors()));
  }

  /**
   * Tests that an audio picker takes MP4 and WebM, which Drupal calls video.
   */
  public function testAudioPickerAcceptsVideoContainers(): void {
    $this->properties = ['#operation_type' => 'speech_to_text', '#media_type' => 'audio'];
    foreach (['speech.mp4' => 'video/mp4', 'speech.webm' => 'video/webm'] as $name => $mime) {
      $file = $this->manager->saveFile('audio', $name, $mime);
      $this->assertSame($mime, $file->getMimeType());
      $form_state = $this->submit(['choice' => 'upload', 'upload' => ['fids' => (string) $file->id()]]);
      $this->assertSame([], $form_state->getErrors(), $name);
      $this->assertSame(['fid' => (int) $file->id(), 'source' => 'upload'], $form_state->getValue('image'));
    }

    // Other video files are still refused, and an image picker takes none.
    $movie = $this->manager->saveFile('video', 'clip.mov', 'video/quicktime');
    $this->assertFalse(ExplorerFile::accepts($movie, ['#media_type' => 'audio', '#extensions' => 'mov mp4']));
    $clip = $this->manager->saveFile('video', 'clip.mp4', 'video/mp4');
    $this->assertFalse(ExplorerFile::accepts($clip, ['#media_type' => 'image', '#extensions' => 'png mp4']));
  }

  /**
   * Tests that media items only give files the picker accepts.
   */
  public function testMediaRespectsExtensions(): void {
    $this->setUpMedia(['media', 'media_library', 'views', 'filter']);
    $gif = Media::create(['bundle' => 'image', 'name' => 'Anim', 'field_media_image' => $this->gif()]);
    $gif->save();
    $this->properties = ['#extensions' => 'png jpg jpeg'];

    $form_state = $this->submit(['choice' => 'media', 'media' => (string) $gif->id()]);
    $this->assertSame('Source image accepts PNG, JPG, JPEG. Pick another file.', (string) current($form_state->getErrors()));

    // The media library knows the extensions and refuses the item with a
    // message, instead of picking it.
    $form = $this->container->get('form_builder')->getForm($this);
    $state = MediaLibraryState::fromRequest(Request::create('/', 'GET', $form['image']['media_library']['open']['#url']->getOption('query')));
    $commands = $this->container->get(ExplorerFile::MEDIA_LIBRARY_OPENER)->getSelectionResponse($state, [$gif->id()])->getCommands();
    $this->assertCount(1, $commands);
    $this->assertSame('message', $commands[0]['command']);
    $this->assertSame('That media item has a GIF file. Accepted: PNG, JPG, JPEG.', (string) $commands[0]['message']);
    // It shows in the picker, not at the top of the page.
    $this->assertSame('[data-aie-file-messages="' . $form['image']['media_library']['#attributes']['data-aie-file-media'] . '"]', $commands[0]['messageWrapperQuerySelector']);
    $this->assertArrayHasKey('messages', $form['image']['media_library']);

    // A rebuild does not show the refused item as picked.
    $this->properties += ['#value' => ['choice' => 'media', 'media' => (string) $gif->id()]];
    $form = $this->container->get('form_builder')->getForm($this);
    $this->assertArrayNotHasKey('data-aie-file-preview', $form['image']['media_library']['#attributes']);
  }

  /**
   * Tests that ?file= only picks run files of the user the picker accepts.
   *
   * "Use as source" links to files of runs, so other files of the user, such
   * as one uploaded elsewhere on the site, are not picked.
   */
  public function testFileFromQueryOnlyTakesRunFiles(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->properties = ['#extensions' => 'png'];
    $png = $this->png();
    $this->assertSame('recent:' . $png->id(), $this->formWithFileQuery((int) $png->id())['image']['choice']['#default_value']);

    $elsewhere = $this->container->get('file.repository')->writeData('x', 'public://mine.png');
    $this->assertSame((int) $this->container->get('current_user')->id(), (int) $elsewhere->getOwnerId());
    $gif = $this->gif();
    foreach ([$elsewhere, $gif] as $file) {
      $form = $this->formWithFileQuery((int) $file->id());
      $this->assertSame('upload', $form['image']['choice']['#default_value'], $file->getFilename());
      $this->assertArrayNotHasKey('recent:' . $file->id(), $form['image']['choice']['#options']);
    }
  }

}
