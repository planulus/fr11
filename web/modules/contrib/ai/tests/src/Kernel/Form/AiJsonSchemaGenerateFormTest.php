<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Form;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Form\AiJsonSchemaGenerateForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests handing the written schema to the field.
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
final class AiJsonSchemaGenerateFormTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai'];

  /**
   * Tests that "Use this schema" sends an object without fields as an object.
   */
  public function testUseKeepsObjects(): void {
    $schema = $this->container->get('ai.json_schema_generator')->normalize([
      'type' => 'object',
      'properties' => ['price' => ['type' => 'object', 'properties' => []]],
      'required' => ['price'],
    ]);
    $form_state = (new FormState())->set('schema', $schema)->setValue('target', 'ai-json-schema');
    $form = [];
    $response = AiJsonSchemaGenerateForm::create($this->container)->useCallback($form, $form_state);

    $commands = $response->getCommands();
    $this->assertSame('aiJsonSchemaSetValue', $commands[0]['command']);
    $this->assertStringContainsString('"properties": {}', $commands[0]['value']);
    $this->assertStringNotContainsString('"properties": []', $commands[0]['value']);
    $this->assertSame('closeDialog', $commands[1]['command']);

    // A target that is not an editor ID only closes the dialog.
    $form_state->setValue('target', '"><script>');
    $commands = AiJsonSchemaGenerateForm::create($this->container)->useCallback($form, $form_state)->getCommands();
    $this->assertCount(1, $commands);
    $this->assertSame('closeDialog', $commands[0]['command']);
  }

}
