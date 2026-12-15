<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Routing;

use Drupal\Core\ParamConverter\ParamConverterInterface;
use Symfony\Component\Routing\Route;

/**
 * Param converter to convert the token to a profile.
 */
class TokenConverter implements ParamConverterInterface {

  /**
   * {@inheritdoc}
   *
   * @param mixed $value
   *   The raw value.
   * @param mixed $definition
   *   The parameter definition provided in the route options.
   * @param string $name
   *   The name of the parameter.
   * @param array<mixed> $defaults
   *   The route defaults array.
   *
   * @return mixed|null
   *   The converted parameter value.
   */
  public function convert($value, $definition, $name, array $defaults): mixed {
    // "profiler" service isn't injected to prevent circular reference when
    // more than one language is active and "Account administration pages" is
    // enabled on admin/config/regional/language/detection. See #2710787 for
    // more information.
    /** @var \Drupal\webprofiler\Profiler\Profiler $profiler */
    // @phpstan-ignore-next-line
    $profiler = \Drupal::service('webprofiler.profiler');

    $profile = $profiler->loadProfile($value);

    if (NULL === $profile) {
      return NULL;
    }

    return $profile;
  }

  /**
   * {@inheritdoc}
   */
  public function applies($definition, $name, Route $route): bool {
    if (
      \is_array($definition) &&
      \array_key_exists('type', $definition) &&
      $definition['type'] === 'webprofiler:token'
    ) {
      return TRUE;
    }

    return FALSE;
  }

}
