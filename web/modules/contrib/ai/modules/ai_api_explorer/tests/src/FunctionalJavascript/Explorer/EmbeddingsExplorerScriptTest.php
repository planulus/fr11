<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Explorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the script of the Embeddings explorer in a browser.
 *
 * @group 3586404
 */
#[Group('ai_api_explorer')]
#[Group('3586404')]
#[RunTestsInSeparateProcesses]
final class EmbeddingsExplorerScriptTest extends BaseClassFunctionalJavascriptTests {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test', 'ai_test'];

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
  private const PATH = 'admin/config/ai/explorers/embeddings_generator';

  /**
   * The test provider, which counts the letters a, b and c.
   */
  private const PROVIDER = 'ai_api_explorer_test_embeddings';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Picks a model and waits for the provider element to reload.
   */
  private function pickModel(string $value): void {
    $this->getSession()->getPage()->selectFieldOption('provider[provider_model]', $value);
    $this->assertSession()->assertWaitOnAjaxRequest();
  }

  /**
   * Returns whether a text row shows.
   */
  private function rowShows(int $index): bool {
    return $this->getSession()->getPage()->find('css', '[data-aie-embeddings-row="' . $index . '"]')->isVisible();
  }

  /**
   * Tests One text and Compare, the text rows and the nearest texts.
   */
  public function testTextRowsAndNearestTexts(): void {
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $this->drupalGet(self::PATH);

    // One text: one box and the image picker, no rows to add.
    $add = $page->find('css', '[data-aie-embeddings-add]');
    $image = $page->find('css', '[data-aie-embeddings-image]');
    $this->assertTrue($this->rowShows(0));
    $this->assertFalse($this->rowShows(1));
    $this->assertFalse($add->isVisible());
    $this->assertTrue($image->isVisible());
    $page->fillField('texts[0]', 'c');
    $this->takeScreenshot('1_one_text');

    // Compare: two rows to start with, and no image.
    $page->find('css', 'label[for="edit-mode-compare"]')->click();
    $this->assertTrue($this->rowShows(1));
    $this->assertFalse($this->rowShows(2));
    $this->assertTrue($add->isVisible());
    $this->assertFalse($image->isVisible());
    $session->fieldValueEquals('texts[0]', 'c');

    // Add a text puts the cursor in the new row.
    $add->click();
    $this->assertTrue($this->rowShows(2));
    $this->assertJsCondition('document.activeElement.name === "texts[2]"');
    $page->fillField('texts[1]', 'a');
    $page->fillField('texts[2]', 'ab');
    $add->click();
    $page->fillField('texts[3]', 'b');
    $this->takeScreenshot('2_compare_rows');

    // Removing a text moves the later ones up.
    $page->find('css', '[data-aie-embeddings-row="0"] [data-aie-embeddings-remove]')->click();
    $session->fieldValueEquals('texts[0]', 'a');
    $session->fieldValueEquals('texts[1]', 'ab');
    $session->fieldValueEquals('texts[2]', 'b');
    $session->fieldValueEquals('texts[3]', '');
    $this->assertTrue($this->rowShows(2));
    $this->assertFalse($this->rowShows(3));

    // The texts survive a look at One text.
    $page->find('css', 'label[for="edit-mode-one"]')->click();
    $this->assertFalse($this->rowShows(1));
    $page->find('css', 'label[for="edit-mode-compare"]')->click();
    $this->assertTrue($this->rowShows(2));
    $session->fieldValueEquals('texts[2]', 'b');

    $this->pickModel(self::PROVIDER . '__letters');
    $page->pressButton('Embed');
    $card = $session->waitForElementVisible('css', '#embeddings-results .aie-run');
    $this->assertNotNull($card);
    $session->elementTextContains('css', '#embeddings-results .aie-run .aie-badge', 'Compared 3 texts');

    // "Nearest to" starts with the first text and follows the select.
    $near = fn (int $index) => $card->find('css', '[data-aie-embeddings-near="' . $index . '"]');
    $this->assertTrue($near(0)->isVisible());
    $this->assertFalse($near(2)->isVisible());
    // The text of the label is isolated, so it keeps "T2" on its left.
    $label = "T2 · \u{2068}ab\u{2069}";
    $this->assertStringContainsString($label, $near(0)->find('css', '.aie-bar--top')->getText());
    $card->find('css', '[data-aie-embeddings-anchor]')->selectOption('2');
    $this->assertFalse($near(0)->isVisible());
    $this->assertTrue($near(2)->isVisible());
    $this->assertStringContainsString($label, $near(2)->find('css', '.aie-bar--top')->getText());
    $this->takeScreenshot('3_nearest');
  }

  /**
   * Tests the facts of the picked model and the image picker.
   */
  public function testModelFactsAndImagePicker(): void {
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $this->drupalGet(self::PATH);
    $fieldset = '[data-aie-embeddings-image] fieldset';
    $hint = '[data-aie-embeddings-image-hint]';

    // A model that reads text only: the picker is off and says why. The
    // label of the model shows as it is, not with entities.
    $this->pickModel(self::PROVIDER . '__letters');
    $this->assertJsCondition('document.querySelector("' . $fieldset . '").disabled');
    $session->elementTextEquals('css', $hint, 'Letters a, b & c reads text only, so images are off.');
    $this->takeScreenshot('1_image_off');

    // A model that reads images.
    $this->pickModel(self::PROVIDER . '__pixels');
    $this->assertJsCondition('!document.querySelector("' . $fieldset . '").disabled');
    $session->elementTextEquals('css', $hint, 'Embedded with the text, for models that read images.');

    // A model that does not say, as real providers today: the picker is off
    // too, since such providers drop the image.
    $this->pickModel('echoai__gpt-test');
    $this->assertJsCondition('document.querySelector("' . $fieldset . '").disabled');
    $session->elementTextEquals('css', $hint, 'GPT Test does not say that it reads images, so images are off.');

    // After a run the vector size of the model is known, and shows when
    // the model is picked.
    $this->pickModel(self::PROVIDER . '__letters');
    $page->fillField('texts[0]', 'abc');
    $page->pressButton('Embed');
    $this->assertNotNull($session->waitForElementVisible('css', '#embeddings-results .aie-run'));
    $this->drupalGet(self::PATH);
    $this->pickModel(self::PROVIDER . '__letters');
    $session->elementTextEquals('css', '[data-aie-embeddings-chips]', '4 dimensions');
    $this->pickModel(self::PROVIDER . '__pixels');
    $session->elementNotExists('css', '[data-aie-embeddings-chips] .aie-chip');
    $this->takeScreenshot('2_model_facts');
  }

}
