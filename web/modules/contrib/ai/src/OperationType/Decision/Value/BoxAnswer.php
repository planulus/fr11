<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * The answer to a box question: the edges of a box around one target.
 *
 * Each edge is a fraction of the image size measured from its top-left
 * corner: left and right of the width, top and bottom of the height. The
 * image is the one the provider received. Edges may be equal, because
 * rounding can collapse a very thin box, but never inverted. A box is
 * returned even when the target is absent; check presence with a noul
 * question. Confidence summarizes how sure the model is of the box.
 */
final class BoxAnswer implements AnswerInterface {

  /**
   * Constructs a box answer.
   *
   * @param float $top
   *   The top edge, as a fraction of the image height.
   * @param float $bottom
   *   The bottom edge, as a fraction of the image height.
   * @param float $left
   *   The left edge, as a fraction of the image width.
   * @param float $right
   *   The right edge, as a fraction of the image width.
   * @param float $confidence
   *   The confidence between 0 and 1.
   * @param array $raw
   *   The raw decoded answer.
   *
   * @throws \InvalidArgumentException
   *   When an edge or the confidence is outside 0 to 1, or the box is
   *   inverted.
   */
  public function __construct(
    private readonly float $top,
    private readonly float $bottom,
    private readonly float $left,
    private readonly float $right,
    private readonly float $confidence,
    private readonly array $raw = [],
  ) {
    foreach (['top' => $top, 'bottom' => $bottom, 'left' => $left, 'right' => $right] as $name => $edge) {
      self::edge($edge, $name);
    }
    if ($left > $right) {
      throw new \InvalidArgumentException('The left box edge must not be right of the right edge.');
    }
    if ($top > $bottom) {
      throw new \InvalidArgumentException('The top box edge must not be below the bottom edge.');
    }
    AnswerValidation::probability($confidence);
  }

  /**
   * Creates a box answer from a decoded API answer.
   *
   * @param array $answer
   *   The decoded answer with a "box" map of the four edges and "confidence".
   *
   * @return self
   *   The answer.
   *
   * @throws \InvalidArgumentException
   *   When required values are missing or invalid.
   */
  public static function fromArray(array $answer): self {
    if (!isset($answer['box']) || !is_array($answer['box'])) {
      throw new \InvalidArgumentException('A box answer requires a "box" map with "top", "bottom", "left" and "right".');
    }
    $box = $answer['box'];
    $edges = [];
    foreach (['top', 'bottom', 'left', 'right'] as $name) {
      $edges[$name] = self::edge($box[$name] ?? NULL, $name);
    }
    return new self(
      $edges['top'],
      $edges['bottom'],
      $edges['left'],
      $edges['right'],
      AnswerValidation::probability($answer['confidence'] ?? NULL),
      $answer,
    );
  }

  /**
   * Returns a finite edge between 0 and 1.
   */
  private static function edge(mixed $value, string $name): float {
    try {
      $value = AnswerValidation::number($value);
    }
    catch (\InvalidArgumentException) {
      throw new \InvalidArgumentException(sprintf('Box edge "%s" must be a finite number.', $name));
    }
    if ($value < 0 || $value > 1) {
      throw new \InvalidArgumentException(sprintf('Box edge "%s" must be between 0 and 1.', $name));
    }
    return $value;
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return QuestionInterface::TYPE_BOX;
  }

  /**
   * Gets the top edge, as a fraction of the image height.
   */
  public function getTop(): float {
    return $this->top;
  }

  /**
   * Gets the bottom edge, as a fraction of the image height.
   */
  public function getBottom(): float {
    return $this->bottom;
  }

  /**
   * Gets the left edge, as a fraction of the image width.
   */
  public function getLeft(): float {
    return $this->left;
  }

  /**
   * Gets the right edge, as a fraction of the image width.
   */
  public function getRight(): float {
    return $this->right;
  }

  /**
   * Gets the four edges.
   *
   * @return array{top: float, bottom: float, left: float, right: float}
   *   The edges as fractions of the image size.
   */
  public function getBox(): array {
    return [
      'top' => $this->top,
      'bottom' => $this->bottom,
      'left' => $this->left,
      'right' => $this->right,
    ];
  }

  /**
   * Gets the confidence.
   *
   * @return float
   *   A value between 0 and 1.
   */
  public function getConfidence(): float {
    return $this->confidence;
  }

  /**
   * Whether the confidence reaches a threshold.
   *
   * @param float $threshold
   *   The inclusive threshold.
   *
   * @return bool
   *   TRUE when the confidence is at or above the threshold.
   */
  public function isConfident(float $threshold): bool {
    return $this->confidence >= $threshold;
  }

  /**
   * Converts the box to pixels for an image of the given size.
   *
   * Pass the size of the image the box refers to, or of a copy with the same
   * aspect ratio and orientation: edges are fractions, so they scale. Edges
   * are rounded outward (left and top down, right and bottom up), so the
   * pixel box always contains the answered box and a crop to it never cuts
   * the target off. Right and bottom are exclusive, as in a crop rectangle:
   * the width is right minus left. Because every edge is between 0 and 1, the
   * box lies within the image. Equal edges give an empty box.
   *
   * For example, to crop with Drupal's image toolkit:
   * @code
   * $box = $answer->toPixels($image->getWidth(), $image->getHeight());
   * $image->crop($box['left'], $box['top'], $box['right'] - $box['left'], $box['bottom'] - $box['top']);
   * @endcode
   *
   * @param int $width
   *   The image width in pixels.
   * @param int $height
   *   The image height in pixels.
   *
   * @return array{left: int, top: int, right: int, bottom: int}
   *   The box in pixels.
   *
   * @throws \InvalidArgumentException
   *   When the width or height is below 1.
   */
  public function toPixels(int $width, int $height): array {
    if ($width < 1 || $height < 1) {
      throw new \InvalidArgumentException('The image width and height must be at least 1 pixel.');
    }
    // Drop floating-point noise before rounding outward: 0.29 * 100 is
    // 28.999…, which must give 29, not 28.
    $scale = static fn (float $edge, int $size): float => round($edge * $size, 6);
    return [
      'left' => (int) floor($scale($this->left, $width)),
      'top' => (int) floor($scale($this->top, $height)),
      'right' => (int) ceil($scale($this->right, $width)),
      'bottom' => (int) ceil($scale($this->bottom, $height)),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getRaw(): array {
    return $this->raw;
  }

  /**
   * {@inheritdoc}
   */
  public function toArray(): array {
    return [
      'type' => $this->getType(),
      'box' => $this->getBox(),
      'confidence' => $this->confidence,
    ];
  }

}
