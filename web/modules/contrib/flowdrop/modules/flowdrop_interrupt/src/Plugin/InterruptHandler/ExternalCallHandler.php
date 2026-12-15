<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Plugin\InterruptHandler;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_interrupt\Attribute\FlowDropInterruptHandler;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;

/**
 * Handler for outbound call-and-wait interrupts.
 *
 * Created by `CallAndWaitNode` when a workflow calls another system and
 * pauses for the answer. Resolved by that system through the machine-facing
 * callback route, or — if the answer never comes — by expiry, which ends the
 * run rather than leaving it paused.
 *
 * Operational only. It deliberately does NOT implement
 * {@see HitlInterruptHandlerInterface}, so it never appears in the human
 * interrupt inbox: there is no question here for a person to answer, and an
 * operator resolving it by hand would hand the workflow a fabricated
 * response as though the remote system had sent it.
 *
 * The response is whatever the caller posted, passed through untouched —
 * the node that made the call is the only thing that knows what shape it
 * expects back, so normalising here would only corrupt it. A non-array
 * response is wrapped so downstream consumers always see a mapping.
 *
 * @internal
 */
#[FlowDropInterruptHandler(
  id: 'external_call',
  label: new TranslatableMarkup('External call'),
  description: 'Workflow paused while an external system is called',
)]
final class ExternalCallHandler extends AbstractInterruptHandler {

  /**
   * {@inheritdoc}
   */
  public function normalizeResponse(mixed $raw, FlowDropInterruptInterface $interrupt): mixed {
    return is_array($raw) ? $raw : ['value' => $raw];
  }

}
