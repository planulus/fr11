<?php

declare(strict_types=1);

namespace Drupal\webprofiler_tool;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\webprofiler\DataCollector\StructuredDataCollectorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reads and changes which WebProfiler data collectors are enabled.
 *
 * Only enabled collectors are added to the profiler, so only they record
 * data. The profiler is built for every request, so a change applies to the
 * next request without a container rebuild.
 */
final class CollectorSettings {

  /**
   * The collector that is always enabled.
   */
  private const string ALWAYS_ENABLED = 'drupal';

  /**
   * CollectorSettings constructor.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container, to inspect the collector services.
   * @param array<string, array{string, string, string}|null> $templates
   *   The registered collectors, keyed by service ID. Each value holds the
   *   collector ID, its template and its label.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ContainerInterface $container,
    private readonly array $templates,
  ) {}

  /**
   * Returns the collectors that can be enabled or disabled.
   *
   * @return list<array{id: string, label: string, enabled: bool, structured_data: bool}>
   *   A list of collectors sorted by label. Each one has an id, a label,
   *   whether it is enabled, and whether it provides structured data.
   */
  public function getCollectors(): array {
    $items = $this->configFactory->get('webprofiler.settings')->get('active_toolbar_items') ?? [];

    $collectors = [];
    foreach ($this->templates as $service_id => $template) {
      if ($template === NULL || $template[0] === self::ALWAYS_ENABLED) {
        continue;
      }

      $collectors[] = [
        'id' => $template[0],
        'label' => (string) $template[2],
        'enabled' => \array_key_exists($template[0], $items) && (string) $items[$template[0]] !== '0',
        'structured_data' => $this->container->get($service_id) instanceof StructuredDataCollectorInterface,
      ];
    }

    \usort($collectors, static fn(array $a, array $b): int => \strcasecmp($a['label'], $b['label']));

    return $collectors;
  }

  /**
   * Enables and disables collectors.
   *
   * @param string[] $enable
   *   The IDs of the collectors to enable.
   * @param string[] $disable
   *   The IDs of the collectors to disable.
   *
   * @throws \InvalidArgumentException
   *   When a collector does not exist or is both enabled and disabled.
   */
  public function update(array $enable, array $disable): void {
    $known = \array_column($this->getCollectors(), 'id');

    $unknown = \array_diff([...$enable, ...$disable], $known);
    if ($unknown !== []) {
      throw new \InvalidArgumentException(\sprintf(
        'Unknown collectors: %s. Available collectors: %s.',
        \implode(', ', $unknown),
        \implode(', ', $known),
      ));
    }

    $both = \array_intersect($enable, $disable);
    if ($both !== []) {
      throw new \InvalidArgumentException(\sprintf(
        'Collectors cannot be enabled and disabled at once: %s.',
        \implode(', ', $both),
      ));
    }

    if ($enable === [] && $disable === []) {
      return;
    }

    $config = $this->configFactory->getEditable('webprofiler.settings');
    $items = $config->get('active_toolbar_items') ?? [];
    foreach ($enable as $id) {
      $items[$id] = $id;
    }
    foreach ($disable as $id) {
      $items[$id] = '0';
    }
    $config->set('active_toolbar_items', $items)->save();
  }

}
