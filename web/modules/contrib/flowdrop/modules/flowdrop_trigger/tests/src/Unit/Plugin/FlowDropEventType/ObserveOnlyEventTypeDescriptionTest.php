<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Plugin\FlowDropEventType;

use Drupal\flowdrop_trigger\Attribute\FlowDropEventType;
use Drupal\flowdrop_trigger\Plugin\FlowDropEventType\EntityPresave;
use Drupal\flowdrop_trigger\Plugin\FlowDropEventType\FormValidate;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Presave and validate event types say they only observe (#3592476).
 *
 * Nothing applies a run's result back to the entity or the form state, so the
 * descriptions must not promise a change.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
class ObserveOnlyEventTypeDescriptionTest extends UnitTestCase {

  /**
   * Reads the description from the plugin attribute.
   *
   * @param class-string $class
   *   The event type class.
   */
  private function description(string $class): string {
    $attributes = (new \ReflectionClass($class))->getAttributes(FlowDropEventType::class);
    $this->assertCount(1, $attributes);
    $definition = $attributes[0]->newInstance();
    return $definition->description->getUntranslatedString();
  }

  /**
   * Only presave and validate are flagged, so only they show the form note.
   */
  public function testOnlyPresaveAndValidateAreFlagged(): void {
    foreach (glob(dirname(__DIR__, 5) . '/src/Plugin/FlowDropEventType/*.php') ?: [] as $file) {
      /** @var class-string $class */
      $class = 'Drupal\\flowdrop_trigger\\Plugin\\FlowDropEventType\\' . basename($file, '.php');
      $attributes = (new \ReflectionClass($class))->getAttributes(FlowDropEventType::class);
      $this->assertCount(1, $attributes, $class);
      $expected = in_array($class, [EntityPresave::class, FormValidate::class], TRUE);
      $this->assertSame($expected, $attributes[0]->newInstance()->observeOnly, $class);
    }
  }

  /**
   * The descriptions state the observe-only contract.
   */
  public function testDescriptionsAreObserveOnly(): void {
    $presave = $this->description(EntityPresave::class);
    $this->assertStringContainsString('cannot change the entity', $presave);
    $this->assertStringNotContainsString('can modify', $presave);

    $validate = $this->description(FormValidate::class);
    $this->assertStringContainsString('cannot reject the submission', $validate);
  }

}
