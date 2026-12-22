<?php

declare(strict_types=1);

namespace Drupal\ai_assistant_api\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Requirements for the AI Assistant API module.
 */
class AiAssistantApiRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly Settings $settings,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $requirements = [];

    $advanced_enabled = $this->settings->get('ai_assistant_advanced_mode_enabled', FALSE);
    $using_default = $this->settings->get('ai_assistant_custom_prompts', FALSE);
    if ($advanced_enabled && $using_default) {
      $requirements['ai_assistant_api_custom'] = [
        'title' => $this->t('AI Assistant API Custom'),
        'value' => $this->t('Advanced mode is enabled but the module is still using the default prompts (see <a href="https://project.pages.drupalcode.org/ai/modules/ai_assistant_api/#advanced-configuration" target="_blank">documentation</a> for more information). You can fix this by doing one of the following:'),
        'description' => [
          '#theme' => 'item_list',
          '#items' => [
            $this->t('Disabling advanced mode by changing the <code>ai_assistant_advanced_mode_enabled</code> setting to <code>FALSE</code>'),
            $this->t('Enabling the custom prompts by changing the <code>ai_assistant_custom_prompts</code> setting to <code>TRUE</code>'),
          ],
        ],
        'severity' => RequirementSeverity::Warning,
      ];
    }

    return $requirements;
  }

}
