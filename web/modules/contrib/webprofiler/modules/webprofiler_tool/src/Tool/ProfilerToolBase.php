<?php

declare(strict_types=1);

namespace Drupal\webprofiler_tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Exception\InputException;
use Drupal\tool\Tool\ToolBase;
use Drupal\webprofiler\DataCollector\StructuredDataCollectorInterface;
use Drupal\webprofiler\Profiler\Profiler;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Base class for the tools that read WebProfiler profiles.
 */
abstract class ProfilerToolBase extends ToolBase {

  /**
   * The WebProfiler profiler.
   */
  protected Profiler $profiler;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container to pull out services used in the plugin.
   * @param array<mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   *
   * @return static
   *   Returns an instance of this plugin.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->profiler = $container->get('webprofiler.profiler');

    return $instance;
  }

  /**
   * Loads a profile, without profiling the request that runs the tool.
   *
   * @param string $token
   *   The profile token.
   *
   * @return \Symfony\Component\HttpKernel\Profiler\Profile
   *   The profile.
   *
   * @throws \Drupal\tool\Exception\InputException
   *   When no profile exists for the token.
   */
  protected function loadProfile(string $token): Profile {
    $this->profiler->disable();

    $profile = $this->profiler->loadProfile($token);
    if ($profile === NULL) {
      throw new InputException(
        new TranslatableMarkup('No profile exists for the token @token. A profile is stored after its response is sent, so retry in a moment if the page was just loaded. Find recent profiles with the webprofiler_find_profiles tool, or read the X-Debug-Token response header of the page.', ['@token' => $token]),
        inputNames: ['token'],
      );
    }

    return $profile;
  }

  /**
   * Returns a collector of a profile that provides structured data.
   *
   * @param \Symfony\Component\HttpKernel\Profiler\Profile $profile
   *   The profile.
   * @param string $name
   *   The collector name.
   * @param string $input
   *   The input to report an error on.
   *
   * @return \Drupal\webprofiler\DataCollector\StructuredDataCollectorInterface
   *   The collector.
   *
   * @throws \Drupal\tool\Exception\InputException
   *   When the profile has no such collector, or it has no structured data.
   */
  protected function getStructuredCollector(Profile $profile, string $name, string $input): StructuredDataCollectorInterface {
    if (!$profile->hasCollector($name)) {
      throw new InputException(
        new TranslatableMarkup('The profile @token has no data from the @collector collector. Collectors in this profile: @collectors. If the collector was disabled, enable it with the webprofiler_configure_collectors tool, then load the page again.', [
          '@token' => $profile->getToken(),
          '@collector' => $name,
          '@collectors' => \implode(', ', \array_keys($profile->getCollectors())),
        ]),
        inputNames: [$input],
      );
    }

    $collector = $profile->getCollector($name);
    if (!$collector instanceof StructuredDataCollectorInterface) {
      $structured = \array_keys(\array_filter(
        $profile->getCollectors(),
        static fn(object $collector): bool => $collector instanceof StructuredDataCollectorInterface,
      ));

      throw new InputException(
        new TranslatableMarkup('The @collector collector does not provide structured data. Collectors with structured data in this profile: @collectors.', [
          '@collector' => $name,
          '@collectors' => \implode(', ', $structured),
        ]),
        inputNames: [$input],
      );
    }

    return $collector;
  }

}
