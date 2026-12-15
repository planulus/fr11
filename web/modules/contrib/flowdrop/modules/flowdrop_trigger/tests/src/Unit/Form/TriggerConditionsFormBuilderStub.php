<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Form;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\flowdrop_trigger\Form\Trait\TriggerConditionsFormTrait;
use Drupal\flowdrop_trigger\Service\EventTypePluginManager;

/**
 * Exposes TriggerConditionsFormTrait with the option helpers stubbed.
 *
 * Stands in for the form classes: the trait needs $eventTypeManager and the
 * helpers of TriggerFormOptionsTrait, none of which the tests care about.
 */
final class TriggerConditionsFormBuilderStub {

  use StringTranslationTrait;
  use TriggerConditionsFormTrait {
    buildConditionsForm as public;
  }

  /**
   * Constructs the stub.
   *
   * @param \Drupal\flowdrop_trigger\Service\EventTypePluginManager $eventTypeManager
   *   The plugin manager the form reads definitions from.
   * @param string|null $category
   *   The category every event type reports.
   */
  public function __construct(
    protected EventTypePluginManager $eventTypeManager,
    private readonly ?string $category,
  ) {}

  /**
   * Every event type has the category the test chose.
   */
  protected function getEventTypeCategory(?string $eventType): ?string {
    return $this->category;
  }

  /**
   * Stands in for TriggerFormOptionsTrait; unused by the tested branches.
   *
   * @return array<string, string>
   *   No options.
   */
  protected function getEntityTypeOptions(): array {
    return [];
  }

  /**
   * Stands in for TriggerFormOptionsTrait; unused by the tested branches.
   *
   * @return array<string, string>
   *   No options.
   */
  protected function getRoleOptions(): array {
    return [];
  }

  /**
   * Stands in for TriggerFormOptionsTrait.
   *
   * @return array<string, string>
   *   One option is enough.
   */
  protected function getTimezoneOptions(): array {
    return ['UTC' => 'UTC'];
  }

}
