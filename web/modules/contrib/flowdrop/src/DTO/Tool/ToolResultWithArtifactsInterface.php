<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\Tool;

/**
 * A {@see ToolResultInterface} that can carry typed artifacts.
 *
 * An additive capability interface — kept separate from
 * {@see ToolResultInterface} itself so adding it never breaks a third-party
 * implementer of the base interface. An artifact is structured `{type,
 * payload}` data that survives the invoke/agent loop independent of the
 * prose message a tool-consuming processor feeds back to the model (see
 * the `ToolInvoke` node processor's `tool_artifacts` output port), and is
 * ultimately persisted on the session message the turn produced.
 *
 * **Trust contract.** An artifact is untrusted data. Its `payload` comes
 * from whatever the tool returned — which in an agent loop is frequently
 * shaped by model output, and beyond that by whatever remote system the
 * tool talked to. It is carried, stored and re-served verbatim: nothing on
 * the path from `withArtifact()` to the message metadata inspects, filters
 * or sanitizes it, and the `type` discriminator is no more trustworthy than
 * the payload. A consumer MUST therefore treat every value in it as plain
 * text of unknown origin — escape on output, never render it as markup, and
 * never feed it to anything that would evaluate it. The only guarantees the
 * pipeline makes are structural: `type` is a non-empty string, `payload` is
 * an array, and the payload is small enough to persist (oversized ones are
 * dropped at collection, never truncated).
 *
 * @see \Drupal\flowdrop\DTO\Tool\ToolResult::withArtifact()
 *
 * @api
 */
interface ToolResultWithArtifactsInterface extends ToolResultInterface {

  /**
   * The typed artifacts attached to this result.
   *
   * Always empty on a failed result — an errored tool call has no output to
   * carry artifacts from.
   *
   * @return list<array{type: string, payload: array<string, mixed>}>
   *   The attached artifacts, in attachment order.
   */
  public function getArtifacts(): array;

}
