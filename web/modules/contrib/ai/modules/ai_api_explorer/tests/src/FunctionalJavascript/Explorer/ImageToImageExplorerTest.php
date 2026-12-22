<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Explorer;

use Drupal\Tests\TestFileCreationTrait;
use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the script of the Image to Image explorer in a browser.
 *
 * @group 3586413
 */
#[Group('ai_api_explorer')]
#[Group('3586413')]
#[RunTestsInSeparateProcesses]
final class ImageToImageExplorerTest extends BaseClassFunctionalJavascriptTests {

  use TestFileCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test'];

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
   * Tests that Retry presses the run button of the picked task.
   */
  public function testRetryRunsThePickedTask(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/image_to_image_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    $png = array_values(array_filter($this->getTestFiles('image'), fn ($file) => str_ends_with($file->filename, '.png')))[0];
    $page->attachFileToField('files[image_upload]', \Drupal::service('file_system')->realpath($png->uri));
    $session->assertWaitOnAjaxRequest();
    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_image_to_image__greyscale');
    $session->assertWaitOnAjaxRequest();

    // Each task shows its own run button.
    $this->assertTrue($page->findButton('Edit image')->isVisible());
    $page->find('css', 'input[name="task"][value="nobg"] + label')->click();
    $remove = $page->findButton('Remove background');
    $this->assertTrue($remove->isVisible());
    $this->assertFalse($page->findButton('Edit image')->isVisible());
    $this->takeScreenshot('1_remove_background');

    // The test provider fails on this prompt.
    $page->fillField('nobg_prompt', 'fail');
    $remove->click();
    $session->assertWaitOnAjaxRequest();
    $retry = $session->waitForElementVisible('css', '#image-to-image-results .aie-run--error [data-aie-rerun]');
    $this->assertNotNull($retry);
    $this->takeScreenshot('2_failed');

    // Retry presses the button of the picked task, not the first one, so
    // the running card says what runs.
    $this->getSession()->executeScript("window.aiePressed = []; document.addEventListener('mousedown', (event) => { if (event.target.matches('[data-aie-run-submit]')) { window.aiePressed.push(event.target.value); } }, true);");
    $retry->click();
    $session->assertWaitOnAjaxRequest();
    $this->assertSame(['Remove background'], $this->getSession()->evaluateScript('window.aiePressed'));
    $this->assertJsCondition('document.querySelectorAll("#image-to-image-results .aie-run--error").length === 2');
    $session->elementTextEquals('css', '#image-to-image-results .aie-run:first-child .aie-badge', 'Remove background');
    $this->takeScreenshot('3_retried');
  }

}
