<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Unit;

use Drupal\ai_automators\AiPromptHelper;
use Drupal\ai_automators\PluginBaseClasses\RuleBase;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that token mode passes automator placeholders via Token API.
 *
 * @group ai_automators
 * @coversDefaultClass \Drupal\ai_automators\PluginBaseClasses\RuleBase
 */
#[Group('ai_automators')]
class RuleBaseTokenModeTest extends UnitTestCase {

  /**
   * Tests token mode passes automator tokens to renderTokenPrompt().
   *
   * Verifies that generateTokens() output is passed as the third argument
   * to renderTokenPrompt(), enabling [ai_automator:*] token replacement.
   *
   * @covers ::generate
   * @covers ::generateTokens
   */
  public function testTokenModeAutomatorPlaceholders(): void {
    $rule = new class () extends RuleBase {

      /**
       * {@inheritdoc}
       */
      public function __construct() {}

      /**
       * {@inheritdoc}
       */
      public function rpiOperationType() {
        return 'chat';
      }

      /**
       * {@inheritdoc}
       */
      public function helpText() {
        return '';
      }

      /**
       * {@inheritdoc}
       */
      public function placeholderText() {
        return '';
      }

    };

    $storageDefinition = $this->createStub(FieldStorageDefinitionInterface::class);
    $storageDefinition->method('getCardinality')->willReturn(3);
    $fieldDefinition = $this->createStub(FieldDefinitionInterface::class);
    $fieldDefinition->method('getFieldStorageDefinition')->willReturn($storageDefinition);

    $entity = $this->createMock(ContentEntityInterface::class);
    // Entity::get() should never be called — no base_field in token mode.
    $entity->expects($this->never())->method('get');

    $promptHelper = $this->createMock(AiPromptHelper::class);
    // renderTokenPrompt() should receive the automator tokens as third arg.
    $promptHelper->expects($this->once())->method('renderTokenPrompt')
      ->with(
        'Title: [node:title]. Max: [ai_automator:max_amount]',
        $entity,
        $this->callback(function ($tokens) {
          // max_amount should be passed from field cardinality.
          // context/raw_context should NOT be present (base-mode only).
          return $tokens['max_amount'] === 3
            && !isset($tokens['context'])
            && !isset($tokens['raw_context']);
        })
      )
      ->willReturn('Title: My Article. Max: 3');
    // renderPrompt (Twig) should NOT be called in token mode.
    $promptHelper->expects($this->never())->method('renderPrompt');

    $moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $moduleHandler->method('moduleExists')->with('token')->willReturn(TRUE);

    $container = new ContainerBuilder();
    $container->set('module_handler', $moduleHandler);
    $container->set('ai_automator.prompt_helper', $promptHelper);
    \Drupal::setContainer($container);

    $prompts = $rule->generate($entity, $fieldDefinition, [
      'mode' => 'token',
      'token' => 'Title: [node:title]. Max: [ai_automator:max_amount]',
      'base_field' => '',
    ]);

    $this->assertCount(1, $prompts);
    $this->assertSame('Title: My Article. Max: 3', $prompts[0]);
  }

}
