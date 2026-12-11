<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Form\FormState;
use Drupal\modeler_api\Plugin\ModelerApiModelOwner\ModelOwnerInterface;

/**
 * Tests that token-taking action fields are accepted by the ECA modeler.
 *
 * A field flagged "#eca_token_reference" is contracted to hold the bare name
 * of an ECA token: the modeler refuses a value written as "[name]". Fields
 * that also accept a literal value, or that are run through token replacement,
 * must not carry that flag, or the model cannot be saved at all.
 *
 * This is one of two complementary halves. It covers the modeler's own
 * pre-validation, which is where the newer ECA generation enforces the
 * contract, and is skipped where the installed ECA provides no "eca" model
 * owner plugin. EcaModelTokenFieldTest is the other half: it builds a model
 * through the config entity, runs on every supported ECA version, and asks
 * whichever of the two components is in force when it needs a refusal.
 *
 * @group ai
 *
 * @see \Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action\EcaModelTokenFieldTest
 * @see \Drupal\eca_ui\Plugin\ModelerApiModelOwner\Eca::prepareFormFieldForValidation()
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ModelerTokenFieldTest extends AiActionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'eca_ui',
  ];

  /**
   * The ECA model owner plugin the modeler validates models with.
   *
   * @var \Drupal\modeler_api\Plugin\ModelerApiModelOwner\ModelOwnerInterface
   */
  protected ModelOwnerInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $owner_manager = \Drupal::service('plugin.manager.modeler_api.model_owner');
    if (!$owner_manager->hasDefinition('eca')) {
      $this->markTestSkipped('The "eca" model owner plugin is not provided by the ECA version installed for this test environment.');
    }
    $this->owner = $owner_manager->createInstance('eca');
  }

  /**
   * Runs the modeler's pre-validation over one field of one action.
   *
   * @return string|null
   *   The error message the modeler would report, or NULL when the value is
   *   accepted.
   */
  protected function modelerError(string $actionId, string $field, string $value): ?string {
    $action = $this->actionManager->createInstance($actionId, [
      'model' => 'echoai__ai',
    ]);
    $form = $action->buildConfigurationForm([], new FormState());
    $this->assertArrayHasKey($field, $form, sprintf('Action "%s" has a "%s" field.', $actionId, $field));
    $replacement = NULL;
    return $this->owner->prepareFormFieldForValidation($value, $replacement, $form[$field]);
  }

  /**
   * Fields that hold a token, a literal value, or a mix of both.
   */
  public static function bracketedValueFields(): array {
    return [
      'chat files' => ['ai_integration_eca_execute_chat', 'files', '[my_files]'],
      'chat files, entity field' => ['ai_integration_eca_execute_chat', 'files', '[node:field_images]'],
      'token input' => ['ai_integration_eca_execute_embedding', 'token_input', '[my_input]'],
      'token input, entity field' => ['ai_integration_eca_execute_embedding', 'token_input', '[node:body]'],
      'image to image mask' => ['ai_integration_eca_execute_image_to_image', 'token_mask', '[my_mask]'],
      'image to image mask, entity field' => [
        'ai_integration_eca_execute_image_to_image',
        'token_mask',
        '[node:field_mask]',
      ],
      'image to image filename' => ['ai_integration_eca_execute_image_to_image', 'filename', '[node:title]'],
      'text to image filename' => ['ai_integration_eca_execute_text_to_image', 'filename', '[node:title]'],
      'image to image filename with extension' => [
        'ai_integration_eca_execute_image_to_image',
        'filename',
        '[node:title].png',
      ],
    ];
  }

  /**
   * A field taking tokens accepts a value written with brackets.
   *
   * @dataProvider bracketedValueFields
   */
  #[DataProvider('bracketedValueFields')]
  public function testBracketedValueIsAccepted(string $actionId, string $field, string $value): void {
    $this->assertNull(
      $this->modelerError($actionId, $field, $value),
      sprintf('The modeler accepts "%s" in the "%s" field of "%s".', $value, $field, $actionId),
    );
  }

  /**
   * A field naming an ECA token still refuses a value written with brackets.
   */
  public function testTokenNameFieldStillRefusesBrackets(): void {
    $this->assertNotNull(
      $this->modelerError('ai_integration_eca_execute_chat', 'token_result', '[my_result]'),
      'The modeler still requires a bare name in "Token result".',
    );
  }

}
