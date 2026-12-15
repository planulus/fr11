<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Unit\Compiler;

use Drupal\Component\DependencyInjection\Container;
use Drupal\Component\DependencyInjection\Dumper\OptimizedPhpArrayDumper;
use Drupal\Tests\UnitTestCase;
use Drupal\webprofiler\Compiler\ServicePass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests the service data that ServicePass stores for the services collector.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
final class ServicePassTest extends UnitTestCase {

  /**
   * Tests that tag values with percent signs survive the container dump.
   *
   * Symfony tags a private service that replaces a deprecated alias with a
   * message such as 'The "%service_id%" service is deprecated'. The dumped
   * container must keep that text instead of reading it as a parameter.
   */
  public function testTagValuesWithPercentSignsSurviveTheDump(): void {
    $message = 'The "%service_id%" service is deprecated. Use 100% of the new one.';
    $container = new ContainerBuilder();
    $container->register('webprofiler.services', ServicesRecorder::class)->setPublic(TRUE);
    $container->register('deprecated_service', \stdClass::class)
      ->addTag('container.private', ['message' => $message]);

    (new ServicePass())->process($container);
    $dumped = new Container((new OptimizedPhpArrayDumper($container))->getArray());

    $services = $dumped->get('webprofiler.services')->services;
    self::assertSame($message, $services['deprecated_service']['value']['tags']['container.private'][0]['message']);

    // The container builder, used before the container is dumped, reads the
    // same text.
    $services = $container->get('webprofiler.services')->services;
    self::assertSame($message, $services['deprecated_service']['value']['tags']['container.private'][0]['message']);
  }

}

/**
 * Records the service data passed to the services collector.
 */
final class ServicesRecorder {

  /**
   * The recorded service data.
   */
  public array $services = [];

  /**
   * Records the service data.
   */
  public function setServices(array $services): void {
    $this->services = $services;
  }

}
