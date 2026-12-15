<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the per-module settings a session carries (#3592465).
 *
 * The same names as core's ThirdPartySettingsInterface, stored in the map
 * field `third_party_settings`.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionThirdPartySettingsTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view own flowdrop_session']));
    $this->container->get('module_handler')->loadInclude('flowdrop_session', 'install');
  }

  /**
   * A session created without the field's value reads as having no settings.
   */
  public function testAbsentSettingsReadAsDefault(): void {
    $session = $this->plainSession();
    $this->assertSame([], $session->getThirdPartyProviders());
    $this->assertNull($session->getThirdPartySetting('mod_a', 'k'));
    $this->assertSame('fallback', $session->getThirdPartySetting('mod_a', 'k', 'fallback'));

    $session->save();
    $reloaded = $this->reload($session);
    $this->assertSame([], $reloaded->getThirdPartyProviders());
  }

  /**
   * Set, read, unset and list; the last key of a module removes the module.
   */
  public function testSetGetUnsetAndProviders(): void {
    $session = $this->plainSession();
    $this->assertSame($session, $session->setThirdPartySetting('mod_a', 'one', TRUE));
    $session->setThirdPartySetting('mod_a', 'two', ['x' => 1])
      ->setThirdPartySetting('mod_b', 'k', 'v');

    $this->assertTrue($session->getThirdPartySetting('mod_a', 'one'));
    $this->assertSame(['x' => 1], $session->getThirdPartySetting('mod_a', 'two'));
    $this->assertSame(['mod_a', 'mod_b'], $session->getThirdPartyProviders());

    $session->unsetThirdPartySetting('mod_a', 'one');
    $this->assertSame(['mod_a', 'mod_b'], $session->getThirdPartyProviders(), 'A module with a key left stays a provider.');
    $this->assertNull($session->getThirdPartySetting('mod_a', 'one'));

    $this->assertSame($session, $session->unsetThirdPartySetting('mod_a', 'two'));
    $this->assertSame(['mod_b'], $session->getThirdPartyProviders(), 'Unsetting the last key removes the module.');

    // Unsetting what is not there is a no-op.
    $session->unsetThirdPartySetting('nobody', 'k');
    $this->assertSame(['mod_b'], $session->getThirdPartyProviders());

    $session->unsetThirdPartySetting('mod_b', 'k');
    $this->assertSame([], $session->getThirdPartyProviders());
  }

  /**
   * Settings survive a save and a reload, and unsetting persists too.
   */
  public function testSettingsPersist(): void {
    $session = $this->plainSession();
    $session->setThirdPartySetting('mod_a', 'flag', TRUE)
      ->setThirdPartySetting('mod_a', 'nested', ['a' => ['b' => 2]]);
    $session->save();

    $reloaded = $this->reload($session);
    $this->assertTrue($reloaded->getThirdPartySetting('mod_a', 'flag'));
    $this->assertSame(['a' => ['b' => 2]], $reloaded->getThirdPartySetting('mod_a', 'nested'));

    $reloaded->unsetThirdPartySetting('mod_a', 'flag')->unsetThirdPartySetting('mod_a', 'nested');
    $reloaded->save();
    $this->assertSame([], $this->reload($session)->getThirdPartyProviders());
  }

  /**
   * RoomSpec stamps settings at creation, and stays immutable.
   */
  public function testRoomSpecStampsAtCreation(): void {
    $workflow = $this->createWorkflow('third_party_spec', [], []);
    $base = RoomSpec::forWorkflow($workflow);
    $spec = $base->thirdPartySetting('mod_a', 'one', TRUE)->thirdPartySetting('mod_a', 'two', 2);
    $this->assertSame([], $base->getThirdPartySettings(), 'The modifier returns a new spec.');

    $repository = $this->container->get(RoomRepositoryInterface::class);
    $room = $repository->create($spec);
    $this->assertTrue($room->getThirdPartySetting('mod_a', 'one'));

    $loaded = $repository->load((int) $room->id());
    $this->assertNotNull($loaded);
    $this->assertSame(2, $loaded->getThirdPartySetting('mod_a', 'two'));

    $unstamped = $repository->create($base);
    $this->assertSame([], $unstamped->getThirdPartyProviders());
  }

  /**
   * The update installs the field on a site without it, and repeats cleanly.
   */
  public function testUpdateInstallsTheFieldIdempotently(): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    $definition = $manager->getFieldStorageDefinition('third_party_settings', 'flowdrop_session');
    $this->assertNotNull($definition);
    $manager->uninstallFieldStorageDefinition($definition);
    $schema = \Drupal::database()->schema();
    $this->assertFalse($schema->fieldExists('flowdrop_session', 'third_party_settings'), 'Pre-state: no column.');

    $this->assertStringContainsString('Installed the third_party_settings field', flowdrop_session_update_10007());
    $this->assertTrue($schema->fieldExists('flowdrop_session', 'third_party_settings'));

    $this->assertStringContainsString('nothing to do', flowdrop_session_update_10007());
    $this->assertArrayNotHasKey('flowdrop_session', $manager->getChangeSummary());

    $session = $this->plainSession();
    $session->setThirdPartySetting('mod_a', 'k', 1)->save();
    $this->assertSame(1, $this->reload($session)->getThirdPartySetting('mod_a', 'k'));
  }

  /**
   * A session built without going through RoomRepository.
   */
  private function plainSession(): FlowDropSessionInterface {
    $session = FlowDropSession::create(['name' => 'plain']);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    return $session;
  }

  /**
   * Loads a session fresh from storage.
   */
  private function reload(FlowDropSessionInterface $session): FlowDropSessionInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session');
    $storage->resetCache();
    $loaded = $storage->load((int) $session->id());
    $this->assertInstanceOf(FlowDropSessionInterface::class, $loaded);
    return $loaded;
  }

}
