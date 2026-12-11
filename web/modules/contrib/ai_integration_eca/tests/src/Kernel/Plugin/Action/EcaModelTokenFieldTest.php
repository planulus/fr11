<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use Drupal\Core\Form\FormState;
use Drupal\eca\Entity\Eca;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that token-taking action fields are accepted into an ECA model.
 *
 * A field flagged "#eca_token_reference" is contracted to hold the bare name
 * of an ECA token: a value written as "[name]" is refused and the model is not
 * saved. Fields that also accept a literal value, or that are run through
 * token replacement, must not carry that flag.
 *
 * This is the half of the coverage that runs on every supported ECA version:
 * it builds a model through the config entity, which is how a model is
 * assembled whatever put it together. ModelerTokenFieldTest is the other half,
 * covering the modeler's own pre-validation, and only runs where a modeler
 * that provides it is installed.
 *
 * Which component refuses a bracketed token reference moved between the two
 * supported ECA generations, and this module supports both (see the
 * "drupal/eca" constraint in composer.json), so the control cases below assert
 * against whichever is in force. See ::assertRefusesBrackets().
 *
 * @group ai
 *
 * @see \Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action\ModelerTokenFieldTest
 * @see \Drupal\eca\Entity\Eca::validatePlugin()
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class EcaModelTokenFieldTest extends AiActionTestBase {

  /**
   * {@inheritdoc}
   *
   * The ECA model owner plugin is what tells the two generations apart, and it
   * ships in "eca_ui". Without that module the probe in
   * ::assertRefusesBrackets() would report "absent" on an ECA version that does
   * have it, and the control would then assert against the wrong component.
   */
  protected static $modules = [
    'eca_ui',
  ];

  /**
   * The complaint a "#eca_token_reference" field makes about brackets.
   *
   * Both enforcement points word it the same way.
   *
   * @see \Drupal\eca\Entity\Eca::validatePlugin()
   * @see \Drupal\eca_ui\Plugin\ModelerApiModelOwner\Eca::prepareFormFieldForValidation()
   */
  protected const REFERENCE_ERROR = 'requires a token name, not a token';

  /**
   * A model the Echo provider offers for the operation types it advertises.
   *
   * The "Model" element is a select, so validation only passes for a value the
   * provider actually lists.
   */
  protected const MODEL = 'echoai__gpt-test';

  /**
   * Adds one action to a fresh model and reports whether it was accepted.
   *
   * @param string $pluginId
   *   The action plugin ID.
   * @param array $fields
   *   The action configuration, merged over the working defaults.
   *
   * @return bool
   *   TRUE when the configuration is valid, FALSE otherwise.
   */
  protected function addAction(string $pluginId, array $fields): bool {
    $this->container->get('messenger')->deleteAll();
    $eca = Eca::create([
      'id' => 'token_fields',
      'label' => 'Token fields',
    ]);
    return $eca->addAction('action', $pluginId, '', $fields + [
      'model' => self::MODEL,
      'token_result' => 'result',
    ], []);
  }

  /**
   * Reports what the validation complained about.
   *
   * @return string
   *   The collected errors, for an assertion message or an assertion of its
   *   own.
   */
  protected function validationErrors(): string {
    return implode(' | ', array_map(
      static fn ($message): string => (string) $message,
      $this->container->get('messenger')->messagesByType('error'),
    ));
  }

  /**
   * Runs the bracket check that is in force over one field of one action.
   *
   * Which component runs it depends on the ECA version. Where a modeler API
   * model owner plugin for ECA exists, that plugin pre-validates every form
   * field and the config entity no longer does; where it does not, the config
   * entity is the only enforcement point there is. Asking whichever is in
   * force, rather than skipping half the time, keeps these cases asserting the
   * same thing on both generations.
   *
   * @param string $pluginId
   *   The action plugin ID.
   * @param string $field
   *   The name of the form field.
   * @param string $value
   *   The bracketed value to offer it.
   *
   * @return string|null
   *   The complaint about the brackets, or NULL when the value is accepted.
   */
  protected function bracketError(string $pluginId, string $field, string $value): ?string {
    $ownerManager = $this->container->get('plugin.manager.modeler_api.model_owner');

    if ($ownerManager->hasDefinition('eca')) {
      $action = $this->actionManager->createInstance($pluginId, ['model' => self::MODEL]);
      $form = $action->buildConfigurationForm([], new FormState());
      $this->assertArrayHasKey($field, $form, sprintf('Action "%s" has a "%s" field.', $pluginId, $field));

      $replacement = NULL;
      $error = $ownerManager->createInstance('eca')
        ->prepareFormFieldForValidation($value, $replacement, $form[$field]);
      return $error === NULL ? NULL : (string) $error;
    }

    $this->addAction($pluginId, [$field => $value]);
    $errors = $this->validationErrors();
    // The model reports every complaint it has, and an action whose model
    // cannot be selected in a test environment always has one; pick out the
    // one this is about.
    return str_contains($errors, self::REFERENCE_ERROR) ? $errors : NULL;
  }

  /**
   * Fields that hold a token, a literal value, or a mix of both.
   *
   * Limited to the operation types the Echo provider advertises, because only
   * those have a model to select; see ::testBracketedMaskIsNotRefused() for the
   * rest.
   */
  public static function bracketedValueFields(): array {
    return [
      'token input' => [
        'ai_integration_eca_execute_embedding',
        ['token_input' => '[my_input]'],
      ],
      'token input, entity field' => [
        'ai_integration_eca_execute_embedding',
        ['token_input' => '[node:body]'],
      ],
      'token input, no model configuration' => [
        'ai_integration_eca_execute_moderation',
        ['token_input' => '[my_input]'],
      ],
      'chat files' => [
        'ai_integration_eca_execute_chat',
        ['files' => '[my_files]', 'prompt' => 'Describe this.'],
      ],
      'chat files, entity field' => [
        'ai_integration_eca_execute_chat',
        ['files' => '[node:field_images]', 'prompt' => 'Describe this.'],
      ],
    ];
  }

  /**
   * A field taking tokens accepts a value written with brackets.
   *
   * @dataProvider bracketedValueFields
   */
  #[DataProvider('bracketedValueFields')]
  public function testBracketedValueIsAccepted(string $pluginId, array $fields): void {
    $valid = $this->addAction($pluginId, $fields);
    $this->assertTrue($valid, sprintf(
      'The model accepts %s in "%s". Errors: %s',
      json_encode($fields),
      $pluginId,
      $this->validationErrors(),
    ));
  }

  /**
   * The same fields keep accepting a bare token name.
   *
   * The control for the case above: brackets were what got refused, not the
   * field being filled in at all.
   *
   * @dataProvider bracketedValueFields
   */
  #[DataProvider('bracketedValueFields')]
  public function testBareValueIsStillAccepted(string $pluginId, array $fields): void {
    $bare = array_map(
      static fn (string $value): string => trim($value, '[]'),
      $fields,
    );
    $this->assertTrue($this->addAction($pluginId, $bare), $this->validationErrors());
  }

  /**
   * The result token still refuses a value written with brackets.
   *
   * It names the token the action writes to, which ECA passes on as it is
   * given, so it stays a token reference.
   */
  public function testTokenResultStillRefusesBrackets(): void {
    $this->assertNotNull(
      $this->bracketError('ai_integration_eca_execute_embedding', 'token_result', '[my_result]'),
      'A bare name is still required in "Token result".',
    );
  }

  /**
   * A bracketed mask raises no complaint about being a token.
   *
   * The Echo provider advertises no image-to-image models, so the "Model"
   * select of this action cannot pass validation in a test environment and the
   * outcome of the whole validation says nothing. What the field is asserted
   * on instead is the one complaint this change is about, together with the
   * control below that proves the check does run for this action.
   */
  public function testBracketedMaskIsNotRefused(): void {
    $this->assertNull(
      $this->bracketError('ai_integration_eca_execute_image_to_image', 'token_mask', '[my_mask]'),
      'The mask takes a bracketed token.',
    );
  }

  /**
   * The same action still refuses a bracketed result token.
   *
   * The control for the case above: it proves the check does run for this
   * action, so the case above passing means the mask is exempt from it rather
   * than the check being absent.
   */
  public function testImageToImageTokenResultStillRefusesBrackets(): void {
    $this->assertNotNull(
      $this->bracketError('ai_integration_eca_execute_image_to_image', 'token_result', '[my_result]'),
      'A bare name is still required in "Token result".',
    );
  }

}
