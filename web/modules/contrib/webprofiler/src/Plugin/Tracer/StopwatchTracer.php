<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Plugin\Tracer;

use Drupal\tracer\TracerInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Component\Stopwatch\StopwatchEvent;

/**
 * Tracer that uses Symfony Stopwatch as a backend.
 */
class StopwatchTracer implements TracerInterface {

  /**
   * The Stopwatch instance.
   *
   * @var \Symfony\Component\Stopwatch\Stopwatch
   */
  private Stopwatch $tracer;

  /**
   * StopwatchTracer constructor.
   */
  public function __construct() {
    $this->tracer = new Stopwatch();
  }

  /**
   * {@inheritdoc}
   *
   * @param string $category
   *   Span category.
   * @param string $name
   *   Span name.
   * @param array<mixed> $attributes
   *   Span extra attributes.
   *
   * @return object
   *   The new span.
   */
  public function start(string $category, string $name, array $attributes = []): object {
    return $this->tracer->start($name, $category);
  }

  /**
   * {@inheritdoc}
   */
  public function openSection(object $span): object {
    $this->tracer->openSection();

    return $span;
  }

  /**
   * {@inheritdoc}
   */
  public function closeSection(object $span): object {
    $this->tracer->stopSection('__root__');

    return $span;
  }

  /**
   * {@inheritdoc}
   */
  public function stop(object $span): void {
    \assert($span instanceof StopwatchEvent);
    try {
      $span->stop();
    }
    catch (\Exception $e) {

    }
  }

  /**
   * {@inheritdoc}
   *
   * @return \Symfony\Component\Stopwatch\StopwatchEvent[]
   *   All traced spans.
   */
  public function getEvents(): array {
    return $this->tracer->getSectionEvents('__root__');
  }

}
