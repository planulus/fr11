<?php

declare(strict_types=1);

namespace Drupal\webprofiler\DataCollector;

use Drupal\tracer\TracerFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;

/**
 * Collects timed events data.
 */
class TimeDataCollector extends DataCollector implements HasPanelInterface, LateDataCollectorInterface, StructuredDataCollectorInterface {

  use PanelTrait;

  /**
   * TimeDataCollector constructor.
   *
   * @param \Drupal\tracer\TracerFactory $tracerFactory
   *   The tracer factory.
   */
  public function __construct(protected TracerFactory $tracerFactory) {
  }

  /**
   * {@inheritdoc}
   */
  public function collect(Request $request, Response $response, ?\Throwable $exception = NULL): void {
    $startTime = $request->server->get('REQUEST_TIME_FLOAT');

    $this->data = [
      'start_time' => $startTime * 1000,
      'events' => [],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getName(): string {
    return 'time';
  }

  /**
   * Reset the collected data.
   */
  public function reset(): void {
    $this->data = [];
  }

  /**
   * {@inheritdoc}
   */
  public function lateCollect(): void {
    $this->setEvents($this->tracerFactory->getEvents());
  }

  /**
   * Set collected events to data.
   *
   * @param \Symfony\Component\Stopwatch\StopwatchEvent[] $events
   *   The request events.
   */
  public function setEvents(array $events): void {
    foreach ($events as $event) {
      $event->ensureStopped();
    }

    $this->data['events'] = $events;
  }

  /**
   * Retrieve collected events from data.
   *
   * @return \Symfony\Component\Stopwatch\StopwatchEvent[]
   *   The collected events from data.
   */
  public function getEvents(): array {
    return $this->data['events'];
  }

  /**
   * Gets the request elapsed time.
   *
   * @return float
   *   The request elapsed time.
   */
  public function getDuration(): float {
    if (!isset($this->data['events']['__section__'])) {
      return 0;
    }

    $lastEvent = $this->data['events']['__section__'];

    return $lastEvent->getOrigin() + $lastEvent->getDuration() - $this->getStartTime();
  }

  /**
   * Gets the initialization time.
   *
   * This is the time spent until the beginning of the request handling.
   *
   * @return float
   *   The initialization time.
   */
  public function getInitTime(): float {
    if (!isset($this->data['events']['__section__'])) {
      return 0;
    }

    return $this->data['events']['__section__']->getOrigin() - $this->getStartTime();
  }

  /**
   * Gets the start time.
   *
   * @return float
   *   The start time.
   */
  public function getStartTime(): float {
    return $this->data['start_time'];
  }

  /**
   * {@inheritdoc}
   */
  public function getMetrics(): array {
    $metrics = ['events' => \count($this->getTracedEvents())];

    if (isset($this->data['events']['__section__'])) {
      $metrics['total_ms'] = \round($this->getDuration(), 2);
      $metrics['initialization_ms'] = \round($this->getInitTime(), 2);
    }

    return $metrics;
  }

  /**
   * {@inheritdoc}
   */
  public function getStructuredData(): array {
    $data = [];

    if (isset($this->data['events']['__section__'])) {
      $data['total_ms'] = \round($this->getDuration(), 2);
      $data['initialization_ms'] = \round($this->getInitTime(), 2);
    }

    $events = [];
    foreach ($this->getTracedEvents() as $name => $event) {
      $events[] = [
        'name' => (string) $name,
        'category' => $event->getCategory(),
        'start_ms' => \round($event->getOrigin() + $event->getStartTime() - $this->getStartTime(), 2),
        'duration_ms' => \round($event->getDuration(), 2),
        'memory_bytes' => $event->getMemory(),
      ];
    }

    \usort($events, static fn(array $a, array $b): int => $b['duration_ms'] <=> $a['duration_ms']);
    $data['events'] = $events;

    return $data;
  }

  /**
   * Returns the traced events, without the events of the request section.
   *
   * @return \Symfony\Component\Stopwatch\StopwatchEvent[]
   *   The traced events keyed by name.
   */
  private function getTracedEvents(): array {
    return \array_filter(
      $this->data['events'] ?? [],
      static fn(string|int $name): bool => !\str_starts_with((string) $name, '__section__'),
      \ARRAY_FILTER_USE_KEY,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getPanel(): array {
    $rows = [
      [
        $this->t('Total time'),
        $this->renderTime($this->getDuration()),
      ],
      [
        $this->t('Initialization time'),
        $this->renderTime($this->getInitTime()),
      ],
    ];

    return [
      '#theme' => 'webprofiler_dashboard_section',
      '#data' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Metric'),
          $this->t('Value'),
        ],
        '#rows' => $rows,
        '#attributes' => [
          'class' => [
            'webprofiler__table',
          ],
        ],
      ],
    ];
  }

}
