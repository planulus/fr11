<?php

declare(strict_types=1);

namespace Drupal\Tests\views_bulk_operations\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Utility\CallableResolver;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Drupal\views_bulk_operations\Plugin\Action\CancelUserAction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Cancel user action test.
 */
#[CoversClass(CancelUserAction::class)]
#[Group('views_bulk_operations')]
#[RunTestsInSeparateProcesses]
final class CancelUserActionTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'views',
    'views_bulk_operations',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installConfig(['user']);
  }

  /**
   * Tests the configuration form and cancelling accounts.
   */
  public function testCancelUserAction(): void {
    // The action refuses to cancel user 1.
    $this->createUser();
    $account = $this->createUser();
    $own_account = $this->createUser();

    $action = $this->container->get('plugin.manager.views_bulk_operations_action')->createInstance('vbo_cancel_user_action', [
      'user_cancel_method' => 'user_cancel_block',
      'user_cancel_confirm' => FALSE,
      'user_cancel_notify' => FALSE,
    ]);
    $action = \unserialize(\serialize($action));

    $form = $action->buildConfigurationForm([], new FormState());
    static::assertArrayHasKey('user_cancel_block', $form['user_cancel_method']);
    static::assertArrayHasKey('user_cancel_delete', $form['user_cancel_method']);

    $action->execute($account);
    $this->processBatch();
    static::assertTrue($this->loadUnchangedUser($account)->isBlocked());

    // Cancelling the current user's account also regenerates the session in
    // the batch finished callback. The session manager skips regeneration on
    // CLI, so only the callback is checked.
    $this->setCurrentUser($own_account);
    $context = ['list' => [[$own_account->id()]]];
    $action->setContext($context);
    $action->execute($own_account);
    static::assertArrayHasKey('finished', \batch_get()['sets'][0]);
    $this->processBatch();
    static::assertTrue($this->loadUnchangedUser($own_account)->isBlocked());
    static::assertTrue($this->container->get('current_user')->isAnonymous());
  }

  /**
   * Runs the operations and finished callbacks of all batch sets.
   *
   * The batch_process() function needs a routed request, which kernel tests
   * don't have.
   */
  private function processBatch(): void {
    $batch = &\batch_get();
    $resolver = $this->container->get(CallableResolver::class);
    foreach ($batch['sets'] as $set) {
      foreach ($set['operations'] as [$callback, $arguments]) {
        $resolver->getCallableFromDefinition($callback)(...$arguments);
      }
      if (\array_key_exists('finished', $set)) {
        $resolver->getCallableFromDefinition($set['finished'])();
      }
    }
    $batch = [];
  }

  /**
   * Loads a user account from storage, bypassing the entity cache.
   */
  private function loadUnchangedUser(UserInterface $account): UserInterface {
    return $this->container->get('entity_type.manager')->getStorage('user')->loadUnchanged($account->id());
  }

}
