<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Constants;

/**
 * How a viewer should render a session message.
 *
 * The presentation axis, beside `role` and Origin. The writer states it as
 * intent; only viewers read it. It is persisted the way it always was, as
 * the `display` key of the message metadata, and lifted to the top-level
 * `display` wire field by the session API (see MessageAnnotation).
 *
 * - Default: no hint; the viewer picks a layout from the role. Nothing is
 *   written for it.
 * - Bubble, Log, Notice, Card: the layouts the session API already carried.
 * - Hidden: the viewer should not render the row by default. **Hidden is not
 *   private**: the row still reaches the browser with the rest of the room.
 *   It hides noise, never secrets.
 *
 * @internal
 */
enum Display: string {

  case Default = 'default';

  case Bubble = 'bubble';

  case Log = 'log';

  case Notice = 'notice';

  case Card = 'card';

  case Hidden = 'hidden';

}
