<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_chat\Unit\Install;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the update that stamps the shipped default for `run_tools`.
 *
 * @group flowdrop_chat
 */
#[Group('flowdrop_chat')]
class RunToolsPostUpdateTest extends UnitTestCase {

  /**
   * Runs the post-update against a config that holds the given value.
   *
   * @param mixed $stored
   *   What the site stored for run_tools (NULL: no key).
   *
   * @return bool
   *   Whether the update saved the config.
   */
  private function runUpdate(mixed $stored): bool {
    require_once dirname(__DIR__, 4) . '/flowdrop_chat.post_update.php';
    $config = $this->prophesize(Config::class);
    $config->get('run_tools')->willReturn($stored);
    $saved = FALSE;
    $config->set('run_tools', TRUE)->will(function () use ($config, &$saved) {
      $saved = TRUE;
      return $config->reveal();
    });
    $config->save()->willReturn($config->reveal());
    $factory = $this->prophesize(ConfigFactoryInterface::class);
    $factory->getEditable('flowdrop_chat.settings')->willReturn($config->reveal());
    $container = new ContainerBuilder();
    $container->set('config.factory', $factory->reveal());
    \Drupal::setContainer($container);

    flowdrop_chat_post_update_default_run_tools();
    return $saved;
  }

  /**
   * A site without the key gets the shipped default, on.
   */
  public function testStampsTheDefault(): void {
    $this->assertTrue($this->runUpdate(NULL));
  }

  /**
   * A site that already chose, either way, keeps its choice.
   */
  public function testKeepsChoice(): void {
    $this->assertFalse($this->runUpdate(FALSE));
    $this->assertFalse($this->runUpdate(TRUE));
  }

}
