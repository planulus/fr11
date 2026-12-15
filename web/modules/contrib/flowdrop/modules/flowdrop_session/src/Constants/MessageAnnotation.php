<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Constants;

/**
 * Allowed values for server-emitted playground message annotations.
 *
 * Mirrors the contract published by @flowdrop/flowdrop 1.13.0:
 * - `hierarchy`: ordered path rendered as a chevron-separated trail
 *   (e.g. workflow > sub-workflow > iteration).
 * - `tags`: classification chips with closed-enum color and variant.
 * - `display`: layout hint that overrides the role-based default.
 *
 * Values outside these enums are dropped silently by the wire
 * serializer rather than rejected, so an older or malformed emitter
 * cannot break the playground response.
 *
 * @internal
 */
final class MessageAnnotation {

  public const DISPLAY_BUBBLE = 'bubble';
  public const DISPLAY_LOG = 'log';
  public const DISPLAY_NOTICE = 'notice';
  public const DISPLAY_CARD = 'card';

  /**
   * Not rendered by default; presentation only, never access control.
   *
   * The row still reaches the browser, so it hides noise, never secrets.
   * See Display::Hidden.
   */
  public const DISPLAY_HIDDEN = 'hidden';

  /**
   * The display hints the session API serves; Display has the same values.
   */
  public const DISPLAYS = [
    self::DISPLAY_BUBBLE,
    self::DISPLAY_LOG,
    self::DISPLAY_NOTICE,
    self::DISPLAY_CARD,
    self::DISPLAY_HIDDEN,
  ];

  public const COLOR_MUTED = 'muted';
  public const COLOR_PRIMARY = 'primary';
  public const COLOR_SUCCESS = 'success';
  public const COLOR_WARNING = 'warning';
  public const COLOR_ERROR = 'error';
  public const COLOR_INFO = 'info';

  public const COLORS = [
    self::COLOR_MUTED,
    self::COLOR_PRIMARY,
    self::COLOR_SUCCESS,
    self::COLOR_WARNING,
    self::COLOR_ERROR,
    self::COLOR_INFO,
  ];

  public const VARIANT_SOLID = 'solid';
  public const VARIANT_OUTLINE = 'outline';
  public const VARIANT_SUBTLE = 'subtle';

  public const VARIANTS = [
    self::VARIANT_SOLID,
    self::VARIANT_OUTLINE,
    self::VARIANT_SUBTLE,
  ];

  /**
   * Metadata key carrying the hierarchy trail before the serializer lifts it.
   */
  public const METADATA_KEY_HIERARCHY = 'hierarchy';

  /**
   * Metadata key that carries the classification tag list.
   */
  public const METADATA_KEY_TAGS = 'tags';

  /**
   * Metadata key that carries the layout hint.
   */
  public const METADATA_KEY_DISPLAY = 'display';

  /**
   * Metadata key carrying typed tool-call artifacts before the API lifts them.
   *
   * A list of `{type, payload, tool_call_id}` maps. Written onto the last
   * assistant message a turn produces, drained from the request-scoped
   * `flowdrop_runtime.tool_artifact_collector` by
   * TurnReplyMapper::map() at the end of every stop. Surfaced by
   * SessionApiNormalizer::normalizeMessage() as the top-level `toolArtifacts`
   * wire field (same lift-and-unset pattern as hierarchy/tags/display), and
   * aggregated across a turn's assistant messages onto
   * TurnResult::artifacts.
   */
  public const METADATA_KEY_TOOL_ARTIFACTS = 'tool_artifacts';

  /**
   * Metadata key parking a run's artifacts until a message can carry them.
   *
   * Same `{type, payload, tool_call_id}` list as
   * self::METADATA_KEY_TOOL_ARTIFACTS, but internal bookkeeping rather than
   * a delivery: a run that stops at a HITL pause has already produced
   * artifacts and has no assistant message to attach them to yet (the
   * collector is in-memory and the resume happens in a later request, so
   * holding them there would lose them). They are parked on the turn's
   * trigger message under this key and picked up by the next write-back for
   * the same execution id — the resumed run's — which moves them onto the
   * assistant message under the real key. Never lifted to the wire:
   * SessionApiNormalizer::normalizeMessage() strips it like the annotations.
   */
  public const METADATA_KEY_PENDING_TOOL_ARTIFACTS = 'pending_tool_artifacts';

}
