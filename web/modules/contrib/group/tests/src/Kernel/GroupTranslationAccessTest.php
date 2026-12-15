<?php

namespace Drupal\Tests\group\Kernel;

use Drupal\group\PermissionScopeInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\user\RoleInterface;

/**
 * Tests view access for groups with translations of differing status.
 *
 * @group group
 */
class GroupTranslationAccessTest extends GroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('nl')->save();
  }

  /**
   * Tests access to an unpublished group with a published translation.
   */
  public function testUnpublishedGroupWithPublishedTranslation() {
    $group_type = $this->createGroupType(['creator_membership' => FALSE]);
    $this->createGroupRole([
      'group_type' => $group_type->id(),
      'scope' => PermissionScopeInterface::OUTSIDER_ID,
      'global_role' => RoleInterface::AUTHENTICATED_ID,
      'permissions' => ['view group'],
    ]);

    $group = $this->createGroup([
      'type' => $group_type->id(),
      'langcode' => 'en',
      'status' => FALSE,
    ]);
    $group->addTranslation('nl', [
      'label' => $this->randomString(),
      'status' => TRUE,
    ])->save();

    $storage = $this->entityTypeManager()->getStorage('group');
    $loaded = $storage->loadUnchanged($group->id());
    $this->assertNotNull($loaded);
    $this->assertFalse($loaded->isPublished());
    $this->assertTrue($loaded->hasTranslation('nl'));

    // Entity access checks.
    $this->assertFalse($loaded->access('view'), 'The unpublished default language may not be viewed.');
    $translation = $loaded->getTranslation('nl');
    $this->assertTrue($translation->isPublished());
    $this->assertTrue($translation->access('view'), 'The published Dutch translation may be viewed.');

    // Entity query access checks.
    $ids = $storage->getQuery()->accessCheck()->execute();
    $this->assertSame([], $ids, 'An access checked query returns no group IDs.');

    $ids = $storage->getQuery()
      ->accessCheck()
      ->condition('langcode', 'nl')
      ->execute();
    $this->assertSame([$group->id() => $group->id()], $ids, 'An access checked query for Dutch translations returns the group ID.');
  }

}
