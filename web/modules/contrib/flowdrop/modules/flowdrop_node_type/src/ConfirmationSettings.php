<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type;

/**
 * The confirmation governance settings of a node type.
 *
 * Requiring operator confirmation is a governance decision, not a processor
 * property: a node may need confirmation for purely business reasons nothing
 * in its code can know. So every node type carries these settings, and the
 * executor plugin's HasSideEffectsInterface is only the fail-safe fallback
 * when governance has not spoken (an unset policy).
 *
 * Who may change the answer, and from where, is also governance — declared
 * here per mode instead of hardcoded in the runtime:
 * - $authorControls lists what a workflow author's instance-level choice
 *   (the reserved `requiresConfirmation` config key) is allowed to do;
 * - $dynamicControls lists what a runtime input delivered on the
 *   `requiresConfirmation` port is allowed to do.
 *
 * A stored choice whose control has since been unchecked is ignored at
 * resolution time — governance can revoke. CONTROL_WAIVE is representable in
 * $dynamicControls but deliberately has no form checkbox: dynamic waiving
 * would let model-controllable data disarm the gate, and adding it later is
 * an additive decision that needs its own use case.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class ConfirmationSettings {

  public const POLICY_ASK = 'ask';
  public const POLICY_SKIP = 'skip';

  public const CONTROL_WAIVE = 'waive';
  public const CONTROL_REQUIRE = 'require';

  /**
   * Constructs the settings.
   *
   * @param string|null $policy
   *   POLICY_ASK, POLICY_SKIP, or NULL to derive from the executor plugin's
   *   HasSideEffectsInterface at gate time (fail closed).
   * @param list<string> $authorControls
   *   The controls available to the instance-level author choice.
   * @param list<string> $dynamicControls
   *   The controls available to the runtime input.
   */
  public function __construct(
    public readonly ?string $policy,
    public readonly array $authorControls,
    public readonly array $dynamicControls,
  ) {}

  /**
   * The defaults for a node type that has no stored confirmation settings.
   *
   * Authors keep the full instance-level choice (matching what 2.1.x
   * allowed); no dynamic surface exists until an admin opts in.
   */
  public static function defaults(): self {
    return new self(
      policy: NULL,
      authorControls: [self::CONTROL_WAIVE, self::CONTROL_REQUIRE],
      dynamicControls: [],
    );
  }

  /**
   * The governance meaning of a stored 2.1.x requires_confirmation value.
   *
   * The single source of the legacy tri-state's translation, shared by the
   * one-shot migrate post_update and the entity's preSave() fold-forward so
   * both paths carry the stored value over with its meaning intact:
   * - TRUE ("Always") becomes `ask` with the author `waive` control
   *   withheld — the 2.1.x lock, now expressed as governance;
   * - FALSE ("Never") becomes `skip` with the default controls — instances
   *   kept the full choice on 2.1.x.
   * The tri-state's unset value has no translation on purpose: it means
   * governance never spoke, so callers leave the mapping absent and the
   * policy keeps deriving from the plugin at gate time — never resolved (or
   * stamped) here, which keeps an unresolvable plugin fail closed.
   *
   * @param bool $legacy
   *   The stored legacy value.
   */
  public static function fromLegacyTriState(bool $legacy): self {
    $defaults = self::defaults();
    return $legacy
      ? new self(
        policy: self::POLICY_ASK,
        authorControls: [self::CONTROL_REQUIRE],
        dynamicControls: $defaults->dynamicControls,
      )
      : new self(
        policy: self::POLICY_SKIP,
        authorControls: $defaults->authorControls,
        dynamicControls: $defaults->dynamicControls,
      );
  }

  /**
   * Builds settings from the stored config mapping.
   *
   * @param array<string, mixed>|null $values
   *   The stored `confirmation` mapping, or NULL/[] when the node type has
   *   never stored one (full defaults apply). A present mapping is taken
   *   literally: a missing or empty controls list means the admin unchecked
   *   everything, not "use the default".
   */
  public static function fromArray(?array $values): self {
    if ($values === NULL || $values === []) {
      return self::defaults();
    }
    $policy = $values['policy'] ?? NULL;
    if ($policy !== self::POLICY_ASK && $policy !== self::POLICY_SKIP) {
      $policy = NULL;
    }
    return new self(
      policy: $policy,
      authorControls: self::normalizeControls($values['author_controls'] ?? NULL),
      dynamicControls: self::normalizeControls($values['dynamic_controls'] ?? NULL),
    );
  }

  /**
   * The stored shape for the config entity.
   *
   * @return array<string, mixed>
   *   The mapping, ready for the `confirmation` config key.
   */
  public function toArray(): array {
    $values = [
      'author_controls' => $this->authorControls,
      'dynamic_controls' => $this->dynamicControls,
    ];
    if ($this->policy !== NULL) {
      $values['policy'] = $this->policy;
    }
    return $values;
  }

  /**
   * Whether the instance-level author choice may exercise a control.
   */
  public function authorMay(string $control): bool {
    return in_array($control, $this->authorControls, TRUE);
  }

  /**
   * Whether the runtime input may exercise a control.
   */
  public function dynamicMay(string $control): bool {
    return in_array($control, $this->dynamicControls, TRUE);
  }

  /**
   * The policy as the gate's boolean question, when set.
   *
   * @return bool|null
   *   TRUE (ask), FALSE (skip), or NULL when governance has not spoken and
   *   the answer derives from the plugin at gate time.
   */
  public function policyAsBool(): ?bool {
    return match ($this->policy) {
      self::POLICY_ASK => TRUE,
      self::POLICY_SKIP => FALSE,
      default => NULL,
    };
  }

  /**
   * Keeps only known control names, deduplicated, order-normalized.
   *
   * @return list<string>
   *   The normalized control list.
   */
  private static function normalizeControls(mixed $controls): array {
    if (!is_array($controls)) {
      return [];
    }
    $known = [self::CONTROL_WAIVE, self::CONTROL_REQUIRE];
    return array_values(array_intersect($known, array_filter(array_values($controls), 'is_string')));
  }

}
