<?php

namespace Drupal\Tests\entity\Functional\Menu;

use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that entity local actions are generated correctly.
 *
 * @group entity
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
#[Group('entity')]
#[RunTestsInSeparateProcesses]
class EntityLocalActionTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'entity', 'entity_module_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->drupalPlaceBlock('local_actions_block');

    $account = $this->drupalCreateUser(['administer entity_test_enhanced']);
    $this->drupalLogin($account);
  }

  /**
   * Tests the local action on the collection is provided correctly.
   */
  public function testCollectionLocalAction() {
    $this->drupalGet('/entity_test_enhanced');
    // Use the routing system to build the destination path as it may include a
    // subdirectory that the Drupal site is installed in.
    $collectionPath = Url::fromRoute('entity.entity_test_enhanced.collection')->toString();
    $this->assertSession()->linkByHrefExists("/entity_test_enhanced/add?destination=$collectionPath");
    $this->assertSession()->linkExists('Add enhanced entity');
  }

}
