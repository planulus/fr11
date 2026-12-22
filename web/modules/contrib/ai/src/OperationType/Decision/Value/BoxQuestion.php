<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * A box question: where one target is in an image file.
 *
 * The answer is the smallest box around the target, given as four edges in
 * fractions of the image size. Box questions take no criteria and need at
 * least one image file in the request. Name the target and, when the request
 * has several images, the image to search in the instructions.
 *
 * A box is always returned, even when the target is absent, so ask a noul
 * question about whether the target is present next to it. Each box question
 * finds one target; ask one question per target.
 */
final class BoxQuestion extends QuestionBase {

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return self::TYPE_BOX;
  }

  /**
   * {@inheritdoc}
   */
  public function getCriteria(): ?array {
    return NULL;
  }

}
