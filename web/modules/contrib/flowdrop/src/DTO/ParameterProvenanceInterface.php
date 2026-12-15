<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO;

/**
 * Exposes where each resolved parameter value came from.
 *
 * The resolver walks a fixed cascade — runtime input, then the author's
 * config, then a manufactured default (CFG-4/5/6) — and the winning tier is
 * the value's provenance. The bag has always carried the values; this
 * interface lets a consumer ask which tier answered, because two questions
 * the values alone cannot separate are load-bearing:
 *
 * - "was this parameter SUPPLIED, or did the resolver manufacture a
 *   fallback?" — every schema property is present in the bag, NULL when
 *   unresolved (CFG-14), so has() answers key existence, never supply. A
 *   boundary that relays values onward (WorkflowNode's named-input
 *   forwarding) must forward only supplied values: a relayed default lands
 *   in the receiving resolver's Priority-1 slot and outranks the receiver's
 *   own config — the silent shadowing of issue #3592438 (spec-registry:
 *   CFG-19, MAN-22).
 * - "may a secret be substituted into this value?" — already answered by
 *   provenance internally; this interface makes the same fact consumable.
 *
 * NULL-ness is deliberately not a substitute for this: an explicit NULL
 * delivered on a wire is a supplied value and beats config (CFG-7), so a
 * NULL check would repeal that contract where a provenance check preserves
 * it.
 *
 * Kept separate from ParameterBagInterface so existing @api implementors are
 * untouched; a bag that does not implement this simply cannot answer, and
 * consumers fall back to key existence.
 *
 * @see \Drupal\flowdrop\DTO\ParameterBag
 * @see \Drupal\flowdrop_runtime\Service\ParameterResolver
 *
 * @api
 */
interface ParameterProvenanceInterface {

  /**
   * Provenance: a runtime input.
   *
   * A wire delivery, caller initialData, or an internal injection.
   * Untrusted; the one tier that is always "supplied".
   */
  public const SOURCE_RUNTIME = 'runtime';

  /**
   * Provenance: the author's stored node config (the workflow value).
   */
  public const SOURCE_CONFIG = 'config';

  /**
   * Provenance: a manufactured default.
   *
   * The entity/schema fallback the resolver mints when Priorities 1 and 2
   * had nothing (CFG-3's E ?? P). A verdict, not a place: it records that
   * nobody supplied the value.
   */
  public const SOURCE_DEFAULT = 'default';

  /**
   * The provenance of a resolved parameter value.
   *
   * @param string $name
   *   The parameter name.
   *
   * @return string|null
   *   One of the SOURCE_* constants, or NULL when the bag records no
   *   provenance for the name — a name not in the bag, or a bag built
   *   without provenance (hand-constructed, or a value replaced via with()).
   */
  public function sourceOf(string $name): ?string;

}
