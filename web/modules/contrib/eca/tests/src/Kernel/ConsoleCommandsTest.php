<?php

namespace Drupal\Tests\eca\Kernel;

use Drupal\Core\DependencyInjection\Compiler\ConsoleCompilerPass;
use Drupal\KernelTests\KernelTestBase;
use Drupal\eca\Command\SubscriberRebuildCommand;
use Drupal\eca_base\BaseEvents;
use Drupal\eca_base\Command\TriggerCustomEventCommand;
use Drupal\eca_base\Event\CustomEvent;
use Drupal\eca_development\Command\DocModelsCommand;
use Drupal\eca_development\Command\DocPluginsCommand;
use Drupal\eca_development\DocsGenerator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests the ECA commands of Drupal core's console application.
 *
 * Drupal core discovers these commands and registers them as autowired
 * services while it compiles the container. A constructor argument that cannot
 * be resolved therefore breaks every container rebuild of a site, not just the
 * command.
 */
#[Group('eca')]
#[Group('eca_core')]
#[RunTestsInSeparateProcesses]
class ConsoleCommandsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * The documentation generator needs the "eca" model owner plugin, which is
   * provided by eca_ui.
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'eca',
    'eca_base',
    'eca_development',
    'eca_ui',
    'modeler_api',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists(ConsoleCompilerPass::class)) {
      $this->markTestSkipped('This Drupal core version does not discover console commands provided by modules.');
    }
    parent::setUp();
  }

  /**
   * Tests that core discovers the commands and can instantiate them.
   */
  public function testCommandsAreDiscovered(): void {
    $loader = $this->container->get('console.command_loader');
    $commands = [
      'eca:subscriber:rebuild' => SubscriberRebuildCommand::class,
      'eca:trigger:custom_event' => TriggerCustomEventCommand::class,
      'eca:doc:plugins' => DocPluginsCommand::class,
      'eca:doc:models' => DocModelsCommand::class,
    ];
    foreach ($commands as $name => $class) {
      $this->assertTrue($loader->has($name), sprintf('Command %s is discovered.', $name));
      $this->assertInstanceOf($class, $this->container->get($class));
    }

    // The documentation commands resolve their generator only when they run,
    // so make sure that it resolves too.
    $this->assertInstanceOf(DocsGenerator::class, $this->container->get('class_resolver')->getInstanceFromDefinition(DocsGenerator::class));
  }

  /**
   * Tests that the subscriber rebuild command rebuilds the subscribed events.
   */
  public function testSubscriberRebuild(): void {
    $state = $this->container->get('state');
    $state->set('eca.subscribed', ['stale' => TRUE]);

    $tester = new CommandTester($this->container->get('console.command_loader')->get('eca:subscriber:rebuild'));
    $this->assertSame(Command::SUCCESS, $tester->execute([]));
    $this->assertSame([], $state->get('eca.subscribed'));
  }

  /**
   * Tests that the trigger command dispatches the custom event with its ID.
   */
  public function testTriggerCustomEvent(): void {
    $triggered = [];
    $this->container->get('event_dispatcher')->addListener(BaseEvents::CUSTOM, static function (CustomEvent $event) use (&$triggered): void {
      $triggered[] = $event->getEventId();
    });

    $tester = new CommandTester($this->container->get('console.command_loader')->get('eca:trigger:custom_event'));
    $this->assertSame(Command::SUCCESS, $tester->execute(['id' => 'my_event']));
    $this->assertSame(['my_event'], $triggered);
  }

}
