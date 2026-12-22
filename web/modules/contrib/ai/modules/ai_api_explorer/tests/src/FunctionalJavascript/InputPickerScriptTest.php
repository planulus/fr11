<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript;

use Drupal\Tests\TestFileCreationTrait;
use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the script of the explorer input picker in a browser.
 *
 * @group 3586778
 * @group 3586871
 */
#[Group('ai_api_explorer')]
#[Group('3586778')]
#[Group('3586871')]
#[RunTestsInSeparateProcesses]
final class InputPickerScriptTest extends BaseClassFunctionalJavascriptTests {

  use MediaTypeCreationTrait;
  use TestFileCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_api_explorer',
    'ai_api_explorer_test',
    'media',
    'media_library',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * {@inheritdoc}
   */
  protected string $screenshotModuleName = 'ai_api_explorer';

  /**
   * {@inheritdoc}
   */
  protected bool $videoRecording = TRUE;

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/picker_test';

  /**
   * The first PNG test file.
   */
  private object $png;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Recent results come from the run history, which is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->png = array_values(array_filter($this->getTestFiles('image'), fn ($file) => str_ends_with($file->filename, '.png')))[0];
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'view media']));
  }

  /**
   * Clicks the label of a choice of the Source image picker.
   */
  private function choose(string $value): void {
    $label = $this->getSession()->getPage()->find('css', '[data-drupal-selector="edit-image"] .aie-file__choices input[value="' . $value . '"] + label');
    $this->assertNotNull($label, $value);
    $label->click();
  }

  /**
   * Runs the explorer and returns the text of the newest result.
   */
  private function inspect(): string {
    $this->getSession()->getPage()->pressButton('Inspect');
    $this->assertSession()->assertWaitOnAjaxRequest();
    $output = $this->assertSession()->waitForElementVisible('css', '#picker-results .aie-run:first-child .aie-output');
    $this->assertNotNull($output);
    return $output->getText();
  }

  /**
   * Tests picking a recent result: preview, switching sources and removal.
   */
  public function testPickRecentResult(): void {
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    // An upload previews the file the server got, and the run keeps it.
    $this->drupalGet(self::PATH);
    $this->takeScreenshot('1_empty');
    $page->attachFileToField('files[image_upload]', \Drupal::service('file_system')->realpath($this->png->uri));
    $session->assertWaitOnAjaxRequest();
    $name = $session->waitForElementVisible('css', '[data-drupal-selector="edit-image"] .aie-file__preview-name');
    $this->assertNotNull($name);
    $this->assertSame($this->png->filename, $name->getText());
    $this->takeScreenshot('2_uploaded');
    $this->assertStringContainsString('from upload', $this->inspect());

    // On the next visit it is the default pick, shown in the preview.
    $this->drupalGet(self::PATH);
    $preview = $session->waitForElementVisible('css', '[data-drupal-selector="edit-image"] .aie-file__preview');
    $this->assertNotNull($preview);
    $this->takeScreenshot('3_recent_picked');
    $this->assertSame($this->png->filename, $preview->find('css', '.aie-file__preview-name')->getText());
    $this->assertMatchesRegularExpression('/^PNG · \d+ × \d+ · [\d.]+ (B|KB)$/', $preview->find('css', '.aie-file__preview-meta')->getText());
    $this->assertSame('From Picker test', $preview->find('css', '.aie-file__preview-from')->getText());
    // Thumbnails name their file and explorer on hover.
    $session->elementAttributeContains('css', '[data-drupal-selector="edit-image"] .aie-file__recent label', 'title', $this->png->filename . ', from Picker test');

    // Only the part of the chosen source shows.
    $this->choose('upload');
    $this->assertTrue($page->find('css', '[data-drupal-selector="edit-image"] [data-aie-file-part="upload"]')->isVisible());
    $this->assertFalse($preview->isVisible());
    $this->takeScreenshot('4_upload_chosen');
    // Mink's getValue() of a radio is the checked value of its group.
    $recent = $page->find('css', '[data-drupal-selector="edit-image"] .aie-file__recent input')->getAttribute('value');
    $this->choose($recent);
    $this->assertFalse($page->find('css', '[data-drupal-selector="edit-image"] [data-aie-file-part="upload"]')->isVisible());
    $this->assertTrue($preview->isVisible());
    $this->assertStringContainsString('from recent', $this->inspect());

    // Removing it takes it out of both pickers, and the pick falls back.
    $this->drupalGet(self::PATH);
    $this->assertCount(2, $page->findAll('css', '.aie-file__recent'));
    $this->getSession()->executeScript('window.confirm = () => true;');
    $item = $page->find('css', '[data-drupal-selector="edit-image"] .aie-file__recent');
    $item->mouseOver();
    $item->find('css', '.aie-file__forget')->click();
    $this->assertJsCondition('document.querySelectorAll(".aie-file__recent").length === 0');
    $this->assertJsCondition('document.querySelector("[data-drupal-selector=\'edit-image\'] .aie-file__choices input[value=\'upload\']").checked');
    $this->takeScreenshot('5_removed');
  }

  /**
   * Tests picking from the media library: preview, refusal and Clear.
   */
  public function testPickFromMediaLibrary(): void {
    $this->createMediaType('image', ['id' => 'image']);
    foreach (['Sunset' => $this->png->uri, 'Anim' => NULL] as $label => $uri) {
      $target = 'public://' . ($uri ? 'sunset.png' : 'anim.gif');
      if ($uri) {
        \Drupal::service('file_system')->copy($uri, $target);
      }
      else {
        $image = imagecreatetruecolor(4, 3);
        imagegif($image, \Drupal::service('file_system')->realpath('public://') . '/anim.gif');
      }
      $file = File::create(['uri' => $target]);
      $file->setPermanent();
      $file->save();
      Media::create([
        'bundle' => 'image',
        'name' => $label,
        'field_media_image' => ['target_id' => $file->id(), 'alt' => $label],
      ])->save();
    }
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $this->drupalGet(self::PATH);
    $this->choose('media');

    // A GIF is refused: Source image takes PNG and JPEG only.
    $this->pickMedia('Anim');
    $this->assertNotNull($session->waitForText('That media item has a GIF file. Accepted: PNG, JPG, JPEG.'));
    // The refusal shows in the picker, not at the top of the page.
    $session->elementTextContains('css', '[data-drupal-selector="edit-image"] [data-aie-file-messages]', 'That media item has a GIF file.');
    $this->assertFalse($page->find('css', '[data-drupal-selector="edit-image"] .aie-file__preview')->isVisible());
    $this->takeScreenshot('1_gif_refused');

    // A PNG is picked and previewed.
    $this->pickMedia('Sunset');
    $preview = $session->waitForElementVisible('css', '[data-drupal-selector="edit-image"] .aie-file__preview');
    $this->assertNotNull($preview);
    $this->assertSame('sunset.png', $preview->find('css', '.aie-file__preview-name')->getText());
    $this->assertSame('From the media library', $preview->find('css', '.aie-file__preview-from')->getText());
    // A picked item clears the refusal. Drupal.announce() keeps the text in
    // its live region, so only the picker is checked.
    $session->elementTextNotContains('css', '[data-drupal-selector="edit-image"] [data-aie-file-messages]', 'That media item has a GIF file.');
    $this->takeScreenshot('2_media_picked');

    // Clear takes the pick back.
    $clear = $page->find('css', '[data-drupal-selector="edit-image"] .aie-file__clear');
    $this->assertTrue($clear->isVisible());
    $clear->click();
    $this->assertJsCondition('document.querySelector("[data-aie-file-media-value]").value === ""');
    $this->assertFalse($preview->isVisible());
    $this->assertFalse($clear->isVisible());
    $this->takeScreenshot('3_cleared');

    $this->pickMedia('Sunset');
    $this->assertStringContainsString('from media', $this->inspect());
  }

  /**
   * Tests removing an upload from the preview card.
   */
  public function testRemoveFromCard(): void {
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $this->drupalGet(self::PATH);
    $remove = $page->find('css', '[data-drupal-selector="edit-image"] .aie-file__preview-remove');
    $this->assertFalse($remove->isVisible());

    // The card names the upload and has its Remove; the core one is hidden.
    $page->attachFileToField('files[image_upload]', \Drupal::service('file_system')->realpath($this->png->uri));
    $session->assertWaitOnAjaxRequest();
    $remove = $session->waitForElementVisible('css', '[data-drupal-selector="edit-image"] .aie-file__preview-remove');
    $this->assertNotNull($remove);
    $this->assertSame('Remove ' . $this->png->filename, $remove->getAttribute('aria-label'));
    $this->assertFalse($page->find('css', '[data-drupal-selector="edit-image-upload-remove-button"]')->isVisible());
    $this->takeScreenshot('1_card_remove');

    // It removes the upload, and focus goes to the file field.
    $remove->click();
    $session->assertWaitOnAjaxRequest();
    $this->assertJsCondition('!document.querySelector("[data-drupal-selector=\'edit-image-upload-remove-button\']")');
    $this->assertFalse($page->find('css', '[data-drupal-selector="edit-image"] .aie-file__preview')->isVisible());
    $this->assertJsCondition('document.activeElement && document.activeElement.name === "files[image_upload]"');
    $this->takeScreenshot('2_removed');

    // A new upload runs as usual.
    $page->attachFileToField('files[image_upload]', \Drupal::service('file_system')->realpath($this->png->uri));
    $session->assertWaitOnAjaxRequest();
    $this->assertNotNull($session->waitForElementVisible('css', '[data-drupal-selector="edit-image"] .aie-file__preview-remove'));
    $this->assertStringContainsString('from upload', $this->inspect());
  }

  /**
   * Picks a media item by name in the media library dialog.
   */
  private function pickMedia(string $name): void {
    $session = $this->assertSession();
    $this->getSession()->getPage()->find('css', '[data-aie-file-media] a.aie-file__choose')->click();
    $this->assertNotNull($session->waitForElementVisible('css', '.js-media-library-item'));
    $item = $this->getSession()->getPage()->find('xpath', '//*[contains(@class, "js-media-library-item")][.//*[contains(text(), "' . $name . '")]]');
    $this->assertNotNull($item, $name);
    $item->find('css', 'input[type="checkbox"]')->click();
    $session->elementExists('css', '.ui-dialog-buttonpane')->pressButton('Insert selected');
    $session->assertWaitOnAjaxRequest();
    $this->assertJsCondition('!document.querySelector(".media-library-widget-modal")');
  }

}
