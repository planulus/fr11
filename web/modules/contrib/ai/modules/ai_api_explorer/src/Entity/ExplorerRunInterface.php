<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * One run of an AI API Explorer, kept for the user who made it.
 */
interface ExplorerRunInterface extends ContentEntityInterface, EntityOwnerInterface, EntityChangedInterface {

  /**
   * Returns the ID of the explorer plugin that made the run.
   */
  public function getExplorer(): string;

  /**
   * Returns the status.
   */
  public function getStatus(): ExplorerRunStatus;

  /**
   * Sets the status.
   *
   * @return $this
   */
  public function setStatus(ExplorerRunStatus $status): static;

  /**
   * Returns the provider ID, or an empty string.
   */
  public function getProvider(): string;

  /**
   * Returns the model ID, or an empty string.
   */
  public function getModel(): string;

  /**
   * Returns the form values needed to show and re-run the run.
   */
  public function getInput(): array;

  /**
   * Returns the normalized output needed to render the result again.
   */
  public function getOutput(): array;

  /**
   * Returns the token usage and other metadata from the provider.
   */
  public function getUsage(): array;

  /**
   * Returns the error message of a failed run.
   */
  public function getError(): string;

  /**
   * Returns the duration in milliseconds, or NULL when unknown.
   */
  public function getDuration(): ?int;

  /**
   * Returns the files of the run: uploaded sources and generated output.
   *
   * @return \Drupal\file\FileInterface[]
   *   The files, keyed by delta.
   */
  public function getFiles(): array;

  /**
   * Returns the run this one was built from, if any.
   */
  public function getSource(): ?ExplorerRunInterface;

  /**
   * Returns the time the run was made.
   */
  public function getCreatedTime(): int;

}
