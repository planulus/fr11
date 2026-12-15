<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the status-report warning for the Call and Wait callback route.
 *
 * The callback route admits `basic_auth` and nothing else, but `basic_auth`
 * is not a dependency of this module — a hard dependency would enable an
 * authentication provider on every human-in-the-loop site that will never
 * call the route. Without it the route 403s anonymously and the run silently
 * expires, which is a failure mode no log line explains, so the status report
 * has to.
 *
 * The warning is gated on the callback permission actually being granted:
 * that grant is the moment a site is provisioning the service account, and
 * gating on it is what stops the check nagging every install.
 *
 * Covers spec-registry: INT-21 (basic_auth is a reported operator prerequisite)
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
class CallbackAuthRequirementTest extends KernelTestBase {

  /**
   * The requirement key this module reports.
   */
  private const REQUIREMENT = 'flowdrop_interrupt_callback_auth';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_session',
    'flowdrop_interrupt',
  ];

  /**
   * A site that never granted the callback permission is not nagged.
   */
  public function testSilentWhenTheCallbackPermissionIsUngranted(): void {
    $this->assertArrayNotHasKey(
      self::REQUIREMENT,
      $this->requirements(),
      'A human-in-the-loop-only site has no use for basic_auth and must not be warned about it.',
    );
  }

  /**
   * Granting the callback permission without basic_auth warns the operator.
   */
  public function testWarnsWhenBasicAuthIsMissing(): void {
    $this->grantCallbackPermission();

    $requirements = $this->requirements();
    $this->assertArrayHasKey(
      self::REQUIREMENT,
      $requirements,
      'The callback route cannot authenticate anyone without basic_auth; the status report is the only place that says so.',
    );
    $this->assertSame(RequirementSeverity::Warning, $requirements[self::REQUIREMENT]['severity']);
  }

  /**
   * With basic_auth enabled the prerequisite is met and nothing is reported.
   */
  public function testSilentWhenBasicAuthIsEnabled(): void {
    $this->grantCallbackPermission();
    $this->container->get('module_installer')->install(['basic_auth']);

    $this->assertArrayNotHasKey(
      self::REQUIREMENT,
      $this->requirements(),
      'The prerequisite is satisfied; a warning that never clears is noise.',
    );
  }

  /**
   * Grants the machine-callback permission to a non-admin role.
   */
  private function grantCallbackPermission(): void {
    $role = Role::create(['id' => 'flowdrop_callback', 'label' => 'FlowDrop callback']);
    $role->grantPermission('resolve flowdrop interrupts via callback');
    $role->save();
  }

  /**
   * Collects the runtime requirements this module reports.
   *
   * Invoked through the module handler rather than by calling the class
   * directly: half of what is under test is that the implementation is
   * registered as a `runtime_requirements` hook at all. Scoped to this module
   * so core's own implementations — which query tables a kernel test has no
   * reason to install — stay out of it.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements keyed by machine name.
   */
  private function requirements(): array {
    /** @var array<string, array<string, mixed>> $requirements */
    $requirements = \Drupal::moduleHandler()
      ->invoke('flowdrop_interrupt', 'runtime_requirements') ?? [];
    return $requirements;
  }

}
