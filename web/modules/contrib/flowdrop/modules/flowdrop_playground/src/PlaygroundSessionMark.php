<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\RoomSpec;

/**
 * The third-party setting that marks a session the Playground created.
 *
 * Stored on the session as `flowdrop_playground: { created: true }`. Only the
 * Playground's own creators stamp it (its API door and its add form), and the
 * post-update that marks the sessions that held Playground messages. Unmarked
 * sessions are never wrong to open on the plain session page.
 *
 * @internal
 */
final class PlaygroundSessionMark {

  /**
   * The module that owns the setting.
   */
  public const string MODULE = 'flowdrop_playground';

  /**
   * The setting's key.
   */
  public const string KEY = 'created';

  /**
   * Stamps the mark on a room spec.
   *
   * @param \Drupal\flowdrop_session\Room\RoomSpec $spec
   *   The spec of the room about to be created.
   *
   * @return \Drupal\flowdrop_session\Room\RoomSpec
   *   A new spec carrying the mark.
   */
  public static function stamp(RoomSpec $spec): RoomSpec {
    return $spec->thirdPartySetting(self::MODULE, self::KEY, TRUE);
  }

  /**
   * Whether the Playground created (or was marked as having used) a session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   */
  public static function isMarked(FlowDropSessionInterface $session): bool {
    return $session->getThirdPartySetting(self::MODULE, self::KEY, FALSE) === TRUE;
  }

}
