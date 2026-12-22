<?php

declare(strict_types=1);

namespace Drupal\ai_automators\Hook;

use Drupal\ai_automators\AutomatorFallbackUser;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Requirements for the AI Automators module.
 */
class AiAutomatorsRequirements {

  use StringTranslationTrait;

  public function __construct(
    #[Autowire(service: 'ai_automator.fallback_user')]
    protected readonly AutomatorFallbackUser $fallbackUser,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $title = $this->t('AI Automators fallback user');
    $args = [':url' => Url::fromRoute('ai_automators.settings')->toString()];
    $uid = $this->fallbackUser->getUid();
    if (!$uid) {
      return [
        'ai_automators_fallback_user' => [
          'title' => $title,
          'value' => $this->t('Anonymous'),
          'description' => $this->t('Automators for content saved without a logged-in user, for example from cron or drush, run as anonymous. Choose a <a href=":url">fallback user</a>: a dedicated account with only the text formats that content should get, not an administrator.', $args),
          'severity' => RequirementSeverity::Warning,
        ],
      ];
    }

    /** @var \Drupal\user\UserInterface|null $account */
    $account = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$account || !$account->isActive()) {
      return [
        'ai_automators_fallback_user' => [
          'title' => $title,
          'value' => $this->t('Missing or blocked'),
          'description' => $this->t('The <a href=":url">fallback user</a> is missing or blocked, so automators without a logged-in user run as anonymous.', $args),
          'severity' => RequirementSeverity::Warning,
        ],
      ];
    }

    $is_admin = (int) $account->id() === 1;
    /** @var \Drupal\user\RoleInterface $role */
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple($account->getRoles(TRUE)) as $role) {
      $is_admin = $is_admin || $role->isAdmin();
    }
    return [
      'ai_automators_fallback_user' => [
        'title' => $title,
        'value' => $account->getDisplayName(),
        'description' => $is_admin ? $this->t('The <a href=":url">fallback user</a> is an administrator. Output for any content saved without a logged-in user, whoever wrote it, can be stored in formats such as Full HTML. Choose a dedicated account with fewer rights.', $args) : NULL,
        'severity' => $is_admin ? RequirementSeverity::Warning : RequirementSeverity::OK,
      ],
    ];
  }

}
