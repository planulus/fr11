<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Kernel;

use Drupal\Component\DependencyInjection\Dumper\OptimizedPhpArrayDumper;
use Drupal\Core\DependencyInjection\Container;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webprofiler\Access\AccessPolicyProcessorWrapper;
use Drupal\webprofiler\Access\CalculatedPermissionsWrapper;
use Drupal\webprofiler\DataCollector\UserDataCollector;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the access policy processor wrapper with permission-aware services.
 *
 * The wrapper reports to the user data collector, which needs every
 * authentication provider. A provider that checks permissions, as Simple OAuth
 * does, needs the access policy processor in turn.
 *
 * Kernel tests use the container builder, which creates these services in any
 * order. This test dumps the container as the DrupalKernel does on sites, and
 * creates the services from the dumped definition.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
class AccessPolicyProcessorWrapperTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'tracer',
    'webprofiler',
    'webprofiler_authentication_test',
  ];

  /**
   * Tests creating the access policy processor first.
   */
  public function testAccessPolicyProcessorFirst(): void {
    $processor = $this->getDumpedContainer()->get('access_policy_processor');
    self::assertInstanceOf(AccessPolicyProcessorWrapper::class, $processor);

    $permissions = $processor->processAccessPolicies(new AnonymousUserSession());
    self::assertInstanceOf(CalculatedPermissionsWrapper::class, $permissions);
  }

  /**
   * Tests creating the user data collector first, as the profiler does.
   */
  public function testUserDataCollectorFirst(): void {
    $container = $this->getDumpedContainer();

    self::assertInstanceOf(UserDataCollector::class, $container->get('webprofiler.user'));
    self::assertInstanceOf(AccessPolicyProcessorWrapper::class, $container->get('access_policy_processor'));
  }

  /**
   * Returns a container built from the dumped container definition.
   *
   * @return \Drupal\Core\DependencyInjection\Container
   *   The container.
   */
  private function getDumpedContainer(): Container {
    /** @var \Drupal\Core\DependencyInjection\ContainerBuilder $builder */
    $builder = $this->container;
    $container = new Container((new OptimizedPhpArrayDumper($builder))->getArray());

    // The dump leaves out the synthetic services that kernel tests set, such
    // as the key/value factory on Drupal 11.3.
    foreach ($builder->getDefinitions() as $id => $definition) {
      if ($definition->isSynthetic() && $builder->initialized($id) && !$container->initialized($id)) {
        $container->set($id, $builder->get($id));
      }
    }

    return $container;
  }

}
