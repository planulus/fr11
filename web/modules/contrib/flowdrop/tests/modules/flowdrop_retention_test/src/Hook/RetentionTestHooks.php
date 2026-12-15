<?php

declare(strict_types=1);

namespace Drupal\flowdrop_retention_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_session\Constants\MessageStatus;

/**
 * Test implementation of hook_flowdrop_retention_info_alter().
 *
 * Gated on a state flag so a test can observe the declarations both with and
 * without the alter in the same container.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class RetentionTestHooks {

  /**
   * State key that arms the alter.
   */
  public const ALTER_FLAG = 'flowdrop_retention_test.alter';

  /**
   * State key that arms the status-vocabulary repoint.
   */
  public const REPOINT_FLAG = 'flowdrop_retention_test.repoint';

  /**
   * The label this hook stamps on the job declaration when armed.
   */
  public const ALTERED_LABEL = 'Altered jobs';

  /**
   * Constructs a RetentionTestHooks object.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(
    private readonly StateInterface $state,
  ) {}

  /**
   * Implements hook_flowdrop_retention_info_alter().
   *
   * @param array<string, array<string, mixed>> $info
   *   The retention declarations.
   */
  #[Hook('flowdrop_retention_info_alter')]
  public function retentionInfoAlter(array &$info): void {
    if ($this->state->get(self::REPOINT_FLAG) === TRUE) {
      // The status lists are resolved after this hook, so naming a different
      // vocabulary is enough — the values follow.
      $info['flowdrop_session']['status_enum'] = MessageStatus::class;
    }

    if ($this->state->get(self::ALTER_FLAG) !== TRUE) {
      return;
    }

    unset($info['state_checkpoint']);
    $info['flowdrop_job']['label'] = new TranslatableMarkup('Altered jobs');
  }

}
