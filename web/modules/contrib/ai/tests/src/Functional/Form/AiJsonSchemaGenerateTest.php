<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Functional\Form;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests "Create with AI" on JSON schema fields.
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
final class AiJsonSchemaGenerateTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_json_schema_test', 'dblog'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * Tests that only fields that ask for it, and permitted users, get it.
   */
  public function testButton(): void {
    $this->drupalLogin($this->drupalCreateUser([]));
    $this->drupalGet('ai-json-schema-test');
    $this->assertSession()->linkNotExists('Create with AI');
    $this->assertSession()->elementNotExists('css', '.ai-json-schema--generate');
    $this->drupalGet('admin/config/ai/json-schema/generate');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['use ai json schema generator']));
    $this->drupalGet('ai-json-schema-test');
    $this->assertSession()->elementsCount('css', 'a.ai-json-schema-generate-button', 1);
    $link = $this->assertSession()->elementExists('css', '.js-form-item-schema a.ai-json-schema-generate-button');
    $this->assertSame('modal', $link->getAttribute('data-dialog-type'));
    $options = json_decode($link->getAttribute('data-dialog-options'), TRUE);
    $this->assertSame(['ui-dialog' => 'ai-json-schema-generate-dialog'], $options['classes']);
    $target = $this->assertSession()->elementExists('css', '.js-form-item-schema [data-ai-json-schema-textarea]')->getAttribute('data-ai-json-schema-textarea');
    $this->assertStringContainsString('target=' . $target, $link->getAttribute('href'));
    // The button sits on the label row and carries the answer to start from.
    $this->assertSession()->elementExists('css', '.js-form-item-schema.ai-json-schema--generate > label + a.ai-json-schema-generate-button');
    $this->assertStringContainsString('answer=1', $link->getAttribute('href'));
    $this->assertSame($target, $link->getAttribute('data-ai-json-schema-generate'));
    $this->assertSame('{"name": "Tent", "weight_kg": 2}', $link->getAttribute('data-ai-json-schema-answer'));
  }

  /**
   * Tests describing, checking and changing a schema.
   */
  public function testGenerate(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai json schema generator']));
    $this->drupalGet('admin/config/ai/json-schema/generate', ['query' => ['target' => 'ai-json-schema']]);
    $session = $this->assertSession();
    $session->pageTextContains('Uses Fake · schema-writer, the default chat model.');
    $session->elementExists('css', 'input[name="target"][value="ai-json-schema"]');

    $this->submitForm(['description' => 'A product with a name'], 'Generate schema');
    $session->elementTextContains('css', '.ai-json-schema-generate__recap', 'A product with a name');
    $session->elementTextContains('css', '.ai-json-schema-generate__fields', 'Product name');
    $session->elementTextContains('css', '.ai-json-schema-generate__fields', 'Required');
    $session->elementTextContains('css', '.ai-json-schema-generate__json', '"additionalProperties": false');
    $session->pageTextContains('fields that can be empty accept null');
    $session->pageTextContains('Follows OpenAI strict mode');
    $session->elementTextContains('css', '.ai-json-schema-generate__check--valid', 'Valid for OpenAI strict mode');
    $session->elementTextContains('css', '.ai-json-schema-generate__changes', 'The top level no longer allows extra fields.');

    // A change needs words.
    $this->submitForm([], 'Update');
    $session->pageTextContains('Say what to change first.');
    $this->submitForm(['change' => 'Add a SKU'], 'Update');
    $session->elementTextContains('css', '.ai-json-schema-generate__fields', 'Stock keeping unit');
    $session->elementTextContains('css', '.ai-json-schema-generate__fields', 'Can be empty');
    $session->elementTextContains('css', '.ai-json-schema-generate__changes', 'sku was optional. It is now required and accepts null.');

    // Edit goes back to the description.
    $this->submitForm([], 'Edit');
    $session->fieldValueEquals('description', 'A product with a name');
    // Without an answer from the field, only a pasted example is offered.
    $session->optionNotExists('start_from', 'answer');
    $session->optionExists('start_from', 'example');
  }

  /**
   * Tests starting from the answer the field offers.
   */
  public function testStartFromAnswer(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai json schema generator']));
    $this->drupalGet('admin/config/ai/json-schema/generate', ['query' => ['target' => 'ai-json-schema', 'answer' => 1]]);
    $session = $this->assertSession();
    $session->optionExists('start_from', 'answer');
    $session->optionExists('start_from', 'example');
    // The browser copies the answer from the button; do it by hand here.
    $session->hiddenFieldExists('answer')->setValue('{"name": "Tent", "weight_kg": 2}');
    $this->submitForm(['description' => 'A tent', 'start_from' => 'answer'], 'Generate schema');
    $session->elementTextContains('css', '.ai-json-schema-generate__fields', 'Weight in kilograms');
  }

  /**
   * Tests that values from the schema are shown escaped once.
   */
  public function testEscapedOnce(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai json schema generator']));
    $this->drupalGet('admin/config/ai/json-schema/generate', ['query' => ['target' => 'ai-json-schema']]);
    $this->submitForm(['description' => 'A product for R&D'], 'Generate schema');
    $session = $this->assertSession();
    $session->elementTextContains('css', '.ai-json-schema-generate__fields', 'One of: R&D, Sales');
    $session->elementTextContains('css', '.ai-json-schema-generate__changes', 'r&d_budget was optional. It is now required and accepts null.');
    $session->responseNotContains('&amp;amp;');
  }

  /**
   * Tests that the JSON view keeps an object without fields an object.
   */
  public function testJsonViewKeepsObjects(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai json schema generator']));
    $this->drupalGet('admin/config/ai/json-schema/generate', ['query' => ['target' => 'ai-json-schema']]);
    $this->submitForm(['description' => 'A product with an empty price'], 'Generate schema');
    $json = $this->assertSession()->elementExists('css', '.ai-json-schema-generate__json')->getText();
    $this->assertStringContainsString('"properties": {}', $json);
    $this->assertStringNotContainsString('"properties": []', $json);
  }

  /**
   * Tests that a failing model shows its message and is logged.
   */
  public function testGeneratorError(): void {
    $this->drupalLogin($this->drupalCreateUser(['use ai json schema generator']));
    $this->drupalGet('admin/config/ai/json-schema/generate', ['query' => ['target' => 'ai-json-schema']]);
    $this->submitForm(['description' => 'break the writer'], 'Generate schema');
    $session = $this->assertSession();
    $session->pageTextContains('The schema could not be written: The writer is down.');
    // The dialog stays on the describe step with the text kept.
    $session->fieldValueEquals('description', 'break the writer');
    $session->elementNotExists('css', '.ai-json-schema-generate__fields');

    $rows = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message', 'variables', 'severity'])
      ->condition('type', 'ai')
      ->execute()
      ->fetchAll();
    $this->assertCount(1, $rows);
    $variables = unserialize($rows[0]->variables, ['allowed_classes' => FALSE]);
    $this->assertSame('The writer is down.', $variables['@message']);
    $this->assertSame('RuntimeException', $variables['%type']);
    $this->assertEquals(RfcLogLevel::ERROR, $rows[0]->severity);
  }

}
