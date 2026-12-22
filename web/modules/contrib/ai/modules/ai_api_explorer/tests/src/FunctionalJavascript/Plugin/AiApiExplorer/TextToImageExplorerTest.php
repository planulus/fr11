<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Plugin\AiApiExplorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the scripts of the Text to Image explorer.
 *
 * @group 3586412
 */
#[Group('ai_api_explorer')]
#[Group('3586412')]
#[RunTestsInSeparateProcesses]
final class TextToImageExplorerTest extends BaseClassFunctionalJavascriptTests {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test', 'media'];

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
   * Tests "Save to media" in the preview of an image, and the Grid view.
   */
  public function testSaveToMediaAndGrid(): void {
    $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'administer media']));
    $this->drupalGet('admin/config/ai/explorers/text_to_image_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_text_to_image__painter');
    $session->assertWaitOnAjaxRequest();
    $session->elementExists('css', '#text-to-image-last');
    $session->elementNotExists('css', '[data-aie-t2i-last]');
    $page->fillField('prompt', 'A lighthouse');
    $page->pressButton('Generate');
    $this->assertNotNull($session->waitForElement('css', '.aie-run .aie-image'));
    // The hint under Generate follows the run, without a reload.
    $this->assertNotNull($session->waitForElement('css', '#text-to-image-last [data-aie-t2i-last]'));
    $session->elementTextContains('css', '#text-to-image-last', 'The last run took');

    // A second run updates the hint. Test runs can take the same time, so
    // compare it with the time of the newest run, not with the first hint.
    $page->pressButton('Generate');
    $session->assertWaitOnAjaxRequest();
    $session->elementsCount('css', '#text-to-image-results [data-aie-runs] article.aie-run', 2);
    // The time is the last chip of the newest run, which comes first.
    $time = $this->getSession()->evaluateScript("[...document.querySelector('#text-to-image-results article.aie-run .aie-run__meta').querySelectorAll('.aie-chip')].pop().textContent.trim()");
    $this->assertMatchesRegularExpression('/^\d+\.\d+ s$/', $time);
    $session->elementTextEquals('css', '#text-to-image-last [data-aie-t2i-last]', 'The last run took ' . $time . '.');

    // The view switch shows once there are images; Grid marks the explorer.
    $switch = $session->waitForElementVisible('css', '[data-aie-view-switch="t2i-results"]');
    $this->assertNotNull($switch);
    $switch->find('css', '[data-aie-view="grid"]')->click();
    $this->assertSame('grid', $page->find('css', '.aie')->getAttribute('data-aie-view-t2i-results'));
    $switch->find('css', '[data-aie-view="runs"]')->click();

    // The preview offers saving; the button saves without leaving the page
    // and the preview opens again with a link to the media.
    $page->find('css', '.aie-run .aie-image__open')->click();
    $save = $session->waitForElementVisible('css', '.aie-lightbox[open] button[data-aie-t2i-media]');
    $this->assertNotNull($save);
    $this->assertEmpty(Media::loadMultiple());
    $save->click();
    $link = $session->waitForElementVisible('css', '.aie-lightbox[open] a[data-aie-t2i-media-saved]');
    $this->assertNotNull($link);
    $this->assertStringContainsString('/media/', $link->getAttribute('href'));
    $this->assertCount(1, Media::loadMultiple());
  }

  /**
   * Tests that a failed "Save to media" is read out and can be tried again.
   */
  public function testSaveToMediaError(): void {
    $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'administer media']));
    $this->drupalGet('admin/config/ai/explorers/text_to_image_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_text_to_image__painter');
    $session->assertWaitOnAjaxRequest();
    $page->fillField('prompt', 'A lighthouse');
    $page->pressButton('Generate');
    $this->assertNotNull($session->waitForElement('css', '.aie-run .aie-image'));

    $page->find('css', '.aie-run .aie-image__open')->click();
    $save = $session->waitForElementVisible('css', '.aie-lightbox[open] button[data-aie-t2i-media]');
    $this->assertNotNull($save);
    // The run file is gone, so saving it fails.
    $fid = $save->getAttribute('data-aie-t2i-media');
    unlink(File::load($fid)->getFileUri());
    $save->click();
    $this->assertNotNull($session->waitForElementVisible('css', '.aie-lightbox[open] [data-aie-t2i-media-failed] .aie-notice--error[role="alert"]'));
    $this->assertEmpty(Media::loadMultiple());

    // The error is read out, and focus is on the button to try again.
    $this->assertTrue($this->getSession()->wait(5000, "document.getElementById('drupal-live-announce') && document.getElementById('drupal-live-announce').textContent.includes('The image file of this run is gone.')"));
    $this->assertSame($fid, $this->getSession()->evaluateScript('document.activeElement.dataset.aieT2iMedia'));
  }

}
