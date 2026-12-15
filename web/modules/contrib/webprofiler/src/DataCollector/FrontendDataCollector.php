<?php

declare(strict_types=1);

namespace Drupal\webprofiler\DataCollector;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Collects frontend data.
 */
class FrontendDataCollector extends DataCollector implements HasPanelInterface, StructuredDataCollectorInterface {

  use StringTranslationTrait, DataCollectorTrait, PanelTrait;

  /**
   * Navigation timing entries reported as metrics, keyed by metric name.
   */
  private const array NAVIGATION_METRICS = [
    'ttfb_ms' => 'responseStart',
    'dom_content_loaded_ms' => 'domContentLoadedEventEnd',
    'load_ms' => 'loadEventEnd',
  ];

  /**
   * Web vitals reported in milliseconds; the others have no unit.
   */
  private const array TIMED_WEB_VITALS = ['FCP', 'FID', 'INP', 'LCP', 'TTFB'];

  /**
   * {@inheritdoc}
   */
  public function collect(Request $request, Response $response, ?\Throwable $exception = NULL): void {
  }

  /**
   * {@inheritdoc}
   */
  public function getName(): string {
    return 'frontend';
  }

  /**
   * Reset the collected data.
   */
  public function reset(): void {
    $this->data = [];
  }

  /**
   * Set navigation data.
   *
   * @param array<string, mixed> $data
   *   The performance data.
   */
  public function setNavigationData(array $data): void {
    $this->data['performance'] = $data;
  }

  /**
   * Set Core Web Vitals data.
   *
   * @param list<array<string, mixed>> $data
   *   The Core Web Vitals data.
   */
  public function setCwvData(array $data): void {
    $this->data['cwv'] = $data;
  }

  /**
   * {@inheritdoc}
   *
   * The metrics are empty until the browser reports on the page.
   */
  public function getMetrics(): array {
    $data = $this->getStructuredData();

    $metrics = \array_intersect_key($data['navigation'], self::NAVIGATION_METRICS);
    foreach ($data['web_vitals'] as $vital) {
      $key = \strtolower($vital['name']);
      $unit = \in_array($vital['name'], self::TIMED_WEB_VITALS, TRUE) ? '_ms' : '';
      $metrics[$key . $unit] = $vital['value'];
      $metrics[$key . '_rating'] = $vital['rating'];
    }

    return $metrics;
  }

  /**
   * {@inheritdoc}
   */
  public function getStructuredData(): array {
    $timing = $this->data['performance']['navigation'] ?? [];

    $navigation = [];
    foreach (self::NAVIGATION_METRICS as $key => $entry) {
      if (isset($timing[$entry])) {
        $navigation[$key] = $timing[$entry];
      }
    }
    if (isset($timing['transferSize'])) {
      $navigation['transfer_bytes'] = $timing['transferSize'];
    }

    $web_vitals = [];
    foreach ($this->data['cwv'] ?? [] as $vital) {
      if (isset($vital['name'], $vital['value'])) {
        $web_vitals[] = [
          'name' => $vital['name'],
          'value' => $vital['value'],
          'rating' => $vital['rating'] ?? NULL,
        ];
      }
    }

    return [
      'navigation' => $navigation,
      'web_vitals' => $web_vitals,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getPanel(): array {
    return [
      '#theme' => 'webprofiler_dashboard_frontend',
      '#cwv' => $this->data['cwv'],
      '#performance' => $this->data['performance'],
    ];
  }

}
