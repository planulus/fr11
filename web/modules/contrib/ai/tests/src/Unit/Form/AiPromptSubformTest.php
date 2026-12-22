<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Form;

use Drupal\ai\Entity\AiPromptInterface;
use Drupal\ai\Entity\AiPromptTypeInterface;
use Drupal\ai\Form\AiPromptSubform;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the AI prompt subform helper.
 */
#[Group('ai')]
#[CoversMethod(AiPromptSubform::class, 'validateForm')]
class AiPromptSubformTest extends UnitTestCase {

  /**
   * Tests validation uses the prompt type attached to the validated subform.
   *
   * This prevents a regression where multiple ai_prompt elements on the same
   * parent form could leave the shared subform helper with a stale prompt type.
   */
  public function testValidateFormDoesNotUseStalePromptTypeWhenMultipleInlinePromptElementsExist(): void {
    $stale_prompt_type = $this->createPromptType('stale_type', [
      [
        'name' => 'stale_variable',
        'help_text' => 'Stale variable.',
        'required' => TRUE,
      ],
    ]);
    $current_prompt_type = $this->createPromptType('current_type', [
      [
        'name' => 'current_variable',
        'help_text' => 'Current variable.',
        'required' => TRUE,
      ],
    ]);

    $subform = $this->createSubform($current_prompt_type, $stale_prompt_type);
    $form = $subform->buildForm(
      [],
      $this->createStub(FormStateInterface::class),
      $this->createPrompt('current_prompt'),
      $current_prompt_type,
    );
    $subform->buildForm(
      [],
      $this->createStub(FormStateInterface::class),
      $this->createPrompt('stale_prompt'),
      $stale_prompt_type,
    );

    $values = [
      'label' => 'Current prompt',
      'id' => 'current_prompt',
      'prompt' => 'This prompt contains {current_variable}.',
    ];

    $form_state = $this->createMock(FormStateInterface::class);
    $form_state->expects($this->never())->method('setErrorByName');

    $subform->validateForm($form, $values, $form_state);
  }

  /**
   * Tests validation errors are based on the current subform prompt type.
   */
  public function testValidateFormReportsMissingRequiredVariableFromCurrentInlinePromptType(): void {
    $stale_prompt_type = $this->createPromptType('stale_type');
    $current_prompt_type = $this->createPromptType('current_type', [
      [
        'name' => 'current_variable',
        'help_text' => 'Current variable.',
        'required' => TRUE,
      ],
    ]);

    $subform = $this->createSubform($current_prompt_type, $stale_prompt_type);
    $form = $subform->buildForm(
      [],
      $this->createStub(FormStateInterface::class),
      $this->createPrompt('current_prompt'),
      $current_prompt_type,
    );
    $subform->buildForm(
      [],
      $this->createStub(FormStateInterface::class),
      $this->createPrompt('stale_prompt'),
      $stale_prompt_type,
    );

    $values = [
      'label' => 'Current prompt',
      'id' => 'current_prompt',
      'prompt' => 'This prompt is missing the required variable.',
    ];

    $form_state = $this->createMock(FormStateInterface::class);
    $form_state->expects($this->once())
      ->method('setErrorByName')
      ->with(
        'prompt',
        $this->callback(static fn ($message): bool => str_contains((string) $message, '{current_variable}'))
      );

    $subform->validateForm($form, $values, $form_state);
  }

  /**
   * Creates the subform helper under test.
   */
  protected function createSubform(AiPromptTypeInterface ...$prompt_types): AiPromptSubform {
    $prompt_types_by_id = [];
    foreach ($prompt_types as $prompt_type) {
      $prompt_types_by_id[$prompt_type->id()] = $prompt_type;
    }

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')
      ->willReturnCallback(
        static fn ($id): ?AiPromptTypeInterface => $prompt_types_by_id[$id] ?? NULL
      );

    $entity_type_manager = $this->createStub(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')
      ->willReturn($storage);

    $subform = new class(
      $this->createStub(FormBuilderInterface::class),
      $entity_type_manager,
      $this->createStub(TimeInterface::class),
    ) extends AiPromptSubform {

      /**
       * {@inheritdoc}
       */
      public function exists(string $id, array $element): bool {
        return FALSE;
      }

    };
    $subform->setStringTranslation($this->getStringTranslationStub());

    return $subform;
  }

  /**
   * Creates a prompt entity test double.
   */
  protected function createPrompt(string $id): AiPromptInterface {
    $prompt = $this->createStub(AiPromptInterface::class);
    $prompt->method('isNew')->willReturn(TRUE);
    $prompt->method('id')->willReturn($id);
    $prompt->method('getPrompt')->willReturn('');

    return $prompt;
  }

  /**
   * Creates a prompt type test double.
   */
  protected function createPromptType(string $id, array $variables = [], array $tokens = []): AiPromptTypeInterface {
    $prompt_type = $this->createStub(AiPromptTypeInterface::class);
    $prompt_type->method('id')->willReturn($id);
    $prompt_type->method('getVariables')->willReturn($variables);
    $prompt_type->method('getTokens')->willReturn($tokens);

    return $prompt_type;
  }

}
