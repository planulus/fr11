<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\user\RoleInterface;

/**
 * Status-report requirements for the FlowDrop Interrupt module.
 *
 * The Call and Wait node's callback route declares
 * `options._auth: ['basic_auth']`, but `basic_auth` is *not* a declared
 * dependency of this module: human-in-the-loop interrupts — the large
 * majority of installs — never touch that route, and a hard dependency would
 * enable an authentication provider site-wide for them. Call and Wait is an
 * optional capability, so the prerequisite is reported here instead.
 *
 * Without `basic_auth` no listed provider resolves on that route, the request
 * stays anonymous, the permission check fails and every callback is a 403 —
 * so the wait is never answered and the run silently expires at its TTL.
 * Nothing about that failure points at a missing module, which is exactly why
 * it belongs on the status report.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  /**
   * The permission a machine caller needs to answer an outbound wait.
   */
  private const CALLBACK_PERMISSION = 'resolve flowdrop interrupts via callback';

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * Runtime phase only: a missing optional provider must never block install
   * or update.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements keyed by machine name, empty when nothing is wrong.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    if ($this->moduleHandler->moduleExists('basic_auth')) {
      return [];
    }
    if (!$this->callbackPermissionIsGranted()) {
      return [];
    }

    return [
      'flowdrop_interrupt_callback_auth' => [
        'title' => $this->t('FlowDrop Call and Wait callback'),
        'value' => $this->t('HTTP Basic Authentication is not enabled'),
        'description' => $this->t('The Call and Wait node pauses a workflow until an external system POSTs its answer to <code>/api/flowdrop/interrupts/{uuid}/callback</code>. That route accepts HTTP Basic Authentication only, so without the <em>HTTP Basic Authentication</em> (<code>basic_auth</code>) module no caller can authenticate: every callback is refused with 403, the wait is never answered, and the run is cancelled once the interrupt expires. Enable the module (<code>drush en basic_auth</code>) to make the callback reachable.'),
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

  /**
   * Whether any role has been granted the machine-callback permission.
   *
   * Used as the relevance gate, so sites that only run human-in-the-loop
   * interrupts are never nagged about a module they have no use for. The
   * permission is `restrict access` and granted to nobody by default, so a
   * grant is a deliberate act: someone is provisioning the service account
   * that answers an outbound wait, which is precisely when the missing
   * provider is about to bite.
   *
   * Roles are config entities and already in the config cache, so this costs
   * no query on a status-report load.
   *
   * Admin roles are deliberately not counted. `Role::hasPermission()` returns
   * TRUE for everything on an admin role, which would make the check fire on
   * every site; reading the stored grants instead keeps it a signal.
   *
   * @return bool
   *   TRUE if at least one role explicitly holds the callback permission.
   */
  private function callbackPermissionIsGranted(): bool {
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple();
    foreach ($roles as $role) {
      if ($role instanceof RoleInterface && in_array(self::CALLBACK_PERMISSION, $role->getPermissions(), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
