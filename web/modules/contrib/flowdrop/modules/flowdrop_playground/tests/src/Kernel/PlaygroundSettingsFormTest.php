<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_playground\Form\PlaygroundSettingsForm;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Playground settings form and who may open it.
 *
 * The form edits the three keys of flowdrop_playground.settings (#3592465,
 * D6): auto_run, persist_job_logs, notice_level. The route is guarded by
 * `administer flowdrop_playground`, with the global `administer flowdrop`
 * bypass every FlowDrop route carries.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
final class PlaygroundSettingsFormTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_playground']);
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
  }

  /**
   * The form shows the stored values and saves all three keys.
   */
  public function testFormEditsAllThreeKeys(): void {
    $formBuilder = $this->container->get('form_builder');

    $form = $formBuilder->getForm(PlaygroundSettingsForm::class);
    $this->assertFalse($this->element($form, 'execution', 'auto_run')['#default_value']);
    $this->assertTrue($this->element($form, 'reporting', 'persist_job_logs')['#default_value']);
    $level = $this->element($form, 'reporting', 'notice_level');
    $this->assertSame('full', $level['#default_value']);
    $this->assertIsArray($level['#options']);
    $this->assertSame(['full', 'outcome_only', 'none'], array_keys($level['#options']));

    // A programmed submission unchecks a checkbox with NULL, not 0.
    $formState = (new FormState())->setValues([
      'execution' => ['auto_run' => 1],
      'reporting' => ['persist_job_logs' => NULL, 'notice_level' => 'outcome_only'],
    ]);
    $formBuilder->submitForm(PlaygroundSettingsForm::class, $formState);
    $this->assertSame([], $formState->getErrors());

    $config = $this->config('flowdrop_playground.settings');
    $this->assertTrue($config->get('auto_run'));
    $this->assertFalse($config->get('persist_job_logs'));
    $this->assertSame('outcome_only', $config->get('notice_level'));
  }

  /**
   * A level outside the list is refused by the form.
   */
  public function testUnknownLevelIsRefused(): void {
    $formState = (new FormState())->setValues([
      'execution' => ['auto_run' => 0],
      'reporting' => ['persist_job_logs' => 1, 'notice_level' => 'loud'],
    ]);
    $this->container->get('form_builder')->submitForm(PlaygroundSettingsForm::class, $formState);
    $this->assertNotSame([], $formState->getErrors());
    $this->assertSame('full', $this->config('flowdrop_playground.settings')->get('notice_level'));
  }

  /**
   * The settings route needs `administer flowdrop_playground`.
   */
  public function testSettingsRouteAccess(): void {
    $accessManager = $this->container->get('access_manager');
    $route = 'flowdrop_playground.settings';

    $this->assertTrue($accessManager->checkNamedRoute($route, [], $this->createUser(['administer flowdrop_playground'])));
    $this->assertTrue($accessManager->checkNamedRoute($route, [], $this->createUser(['administer flowdrop'])));
    $this->assertFalse($accessManager->checkNamedRoute($route, [], $this->createUser(['execute session workflow'])));
    $this->assertFalse($accessManager->checkNamedRoute($route, [], $this->createUser([])));
  }

  /**
   * A nested form element.
   *
   * @param array<mixed> $form
   *   The form.
   * @param string ...$keys
   *   The parents of the element.
   *
   * @return array<mixed>
   *   The element.
   */
  private function element(array $form, string ...$keys): array {
    $element = $form;
    foreach ($keys as $key) {
      $element = $element[$key] ?? NULL;
      $this->assertIsArray($element, "The form has the element $key.");
    }
    return $element;
  }

}
