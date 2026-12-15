<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Hook;

use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\flowdrop_ai_provider\Hook\AiProviderHooks;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\AiOperationAvailability;
use PHPUnit\Framework\TestCase;

/**
 * Tests the AiProviderHooks hook class.
 *
 * @coversDefaultClass \Drupal\flowdrop_ai_provider\Hook\AiProviderHooks
 * @group flowdrop_ai_provider
 */
class AiProviderHooksTest extends TestCase {

  /**
   * The hook class under test.
   */
  protected AiProviderHooks $hooks;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // AiOperationAvailability is final; drive it via a mocked model service.
    $availability = new AiOperationAvailability(
      $this->createMock(AiModelService::class),
    );
    $extensionPathResolver = $this->createMock(ExtensionPathResolver::class);
    $this->hooks = new AiProviderHooks($availability, $extensionPathResolver);
  }

  /**
   * Tests the field widgets ride along on the FlowDrop base library.
   *
   * The editor renders through BareHtmlPageRenderer, which never invokes the
   * page attachment hooks, so the widgets have to be a dependency of a library
   * the editor already loads.
   *
   * @covers ::libraryInfoAlter
   */
  public function testLibraryInfoAlterAddsWidgetDependency(): void {
    $libraries = [
      'flowdrop' => [
        'dependencies' => ['core/drupal'],
      ],
    ];

    $this->hooks->libraryInfoAlter($libraries, 'flowdrop_ui_components');

    $this->assertSame([
      'core/drupal',
      'flowdrop_ai_provider/ai-prompt-field',
    ], $libraries['flowdrop']['dependencies']);
  }

  /**
   * Tests other extensions' libraries are left alone.
   *
   * @covers ::libraryInfoAlter
   */
  public function testLibraryInfoAlterIgnoresOtherExtensions(): void {
    $libraries = ['flowdrop' => ['dependencies' => ['core/drupal']]];
    $original = $libraries;

    $this->hooks->libraryInfoAlter($libraries, 'some_other_module');

    $this->assertSame($original, $libraries);
  }

  /**
   * Tests a missing target library does not create one.
   *
   * @covers ::libraryInfoAlter
   */
  public function testLibraryInfoAlterIgnoresMissingTargetLibrary(): void {
    $libraries = ['unrelated' => ['dependencies' => []]];
    $original = $libraries;

    $this->hooks->libraryInfoAlter($libraries, 'flowdrop_ui_components');

    $this->assertSame($original, $libraries);
  }

}
