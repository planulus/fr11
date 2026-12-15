<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler_tool\Kernel;

use Drupal\Core\Database\Event\StatementExecutionEndEvent;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\Tool\ToolInvocation;
use Drupal\tool\ToolResultInterface;
use Drupal\webprofiler\DataCollector\DatabaseDataCollector;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Base class for the WebProfiler tool kernel tests.
 */
abstract class WebprofilerToolKernelTestBase extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'tracer',
    'webprofiler',
    'tool',
    'webprofiler_tool',
  ];

  /**
   * An account with the 'access webprofiler' permission.
   */
  protected AccountInterface $profilerUser;

  /**
   * An account without the 'access webprofiler' permission.
   */
  protected AccountInterface $otherUser;

  /**
   * The directory the profiles are stored in.
   */
  private string $profilesDirectory;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);

    $this->profilesDirectory ??= \sys_get_temp_dir() . '/webprofiler_tool_' . $this->randomMachineName();
    $container->setParameter('webprofiler.file_profiler_storage_dns', 'file:' . $this->profilesDirectory);
    // The drupal collector, which the profiler always holds, needs the install
    // profile. Kernel tests install no profile.
    $container->setParameter('install_profile', 'testing');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installConfig(['webprofiler']);

    // The first account gets uid 1, which passes every permission check.
    $this->createUser();
    $this->profilerUser = $this->createUser(['access webprofiler']);
    $this->otherUser = $this->createUser();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->serviceContainer()->get('file_system')->deleteRecursive($this->profilesDirectory);

    parent::tearDown();
  }

  /**
   * Stores a profile with the given collectors.
   *
   * @param string $token
   *   The profile token.
   * @param string $url
   *   The profiled URL.
   * @param \Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface[] $collectors
   *   The collectors that hold the profile data.
   * @param string $method
   *   The HTTP method.
   * @param int $status_code
   *   The HTTP status code.
   * @param int|null $time
   *   The request time, as a Unix timestamp. Defaults to now. The storage
   *   deletes profiles older than two days, at random, when it writes one.
   * @param \Symfony\Component\HttpKernel\Profiler\Profile|null $parent
   *   The profile of the main request, when this one is a sub-request.
   *
   * @return \Symfony\Component\HttpKernel\Profiler\Profile
   *   The stored profile.
   */
  protected function saveProfile(string $token, string $url, array $collectors = [], string $method = 'GET', int $status_code = 200, ?int $time = NULL, ?Profile $parent = NULL): Profile {
    $profile = new Profile($token);
    $profile->setUrl($url);
    $profile->setMethod($method);
    $profile->setStatusCode($status_code);
    $profile->setTime($time ?? \time());
    $profile->setIp('172.18.0.1');
    \array_walk($collectors, static fn(DataCollectorInterface $collector) => $profile->addCollector($collector));

    $storage = $this->serviceContainer()->get('webprofiler.file_storage');
    if ($parent !== NULL) {
      $parent->addChild($profile);
      self::assertTrue($storage->write($parent));
    }
    self::assertTrue($storage->write($profile));

    return $profile;
  }

  /**
   * Returns a database collector that recorded the given queries.
   *
   * @param list<array{string, array<mixed>, float}> $queries
   *   A list of [query, args, seconds] tuples, in execution order.
   *
   * @return \Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface
   *   The database collector.
   */
  protected function databaseCollector(array $queries): DataCollectorInterface {
    $collector = new DatabaseDataCollector($this->serviceContainer()->get('database'), $this->serviceContainer()->get('config.factory'));
    foreach ($queries as [$query, $args, $seconds]) {
      $collector->addStatement(new StatementExecutionEndEvent(
        1,
        'default',
        'default',
        $query,
        $args,
        ['class' => 'Drupal\node\NodeStorage', 'function' => 'load'],
        \microtime(TRUE) - $seconds,
      ));
    }

    return $collector;
  }

  /**
   * Runs a tool as the given account and returns its result.
   *
   * @param string $tool_id
   *   The ID of the tool to run.
   * @param array<string, mixed> $values
   *   The input values, keyed by name.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The account that runs the tool, or NULL for the profiler user.
   *
   * @return \Drupal\tool\ToolResultInterface
   *   The result of the tool.
   */
  protected function runTool(string $tool_id, array $values, ?AccountInterface $account = NULL): ToolResultInterface {
    return $this->invoke($tool_id, $values, $account)->getResult();
  }

  /**
   * Runs a tool and asserts that it succeeded.
   *
   * @param string $tool_id
   *   The ID of the tool to run.
   * @param array<string, mixed> $values
   *   The input values, keyed by name.
   *
   * @return array<string, mixed>
   *   The outputs as callers such as AI agents receive them, keyed by name.
   */
  protected function runToolSuccessfully(string $tool_id, array $values = []): array {
    $invocation = $this->invoke($tool_id, $values);
    $result = $invocation->getResult();
    self::assertTrue($result->isSuccess(), (string) $result->getMessage());

    return $invocation->getFormattedResult()->getContextValues();
  }

  /**
   * Runs a tool through the tool runner.
   *
   * @param string $tool_id
   *   The ID of the tool to run.
   * @param array<string, mixed> $values
   *   The input values, keyed by name.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The account that runs the tool, or NULL for the profiler user.
   *
   * @return \Drupal\tool\Tool\ToolInvocation
   *   The invocation.
   */
  private function invoke(string $tool_id, array $values, ?AccountInterface $account = NULL): ToolInvocation {
    return $this->serviceContainer()->get('tool.runner')
      ->run($tool_id, $values, account: $account ?? $this->profilerUser);
  }

  /**
   * Returns the test container, which setUp() has built.
   *
   * @return \Symfony\Component\DependencyInjection\ContainerInterface
   *   The test container.
   */
  protected function serviceContainer(): ContainerInterface {
    \assert($this->container !== NULL);

    return $this->container;
  }

}
