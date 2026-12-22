<?php

declare(strict_types=1);

namespace Drupal\ai\Hook;

use Drupal\ai\AiProviderPluginManager;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Requirements for the AI module.
 */
class AiRequirements {

  use StringTranslationTrait;

  public function __construct(
    #[Autowire(service: 'ai.provider')]
    protected readonly AiProviderPluginManager $aiProvider,
    protected readonly ModuleExtensionList $moduleExtensionList,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $usable = FALSE;
    foreach (array_keys($this->aiProvider->getDefinitions()) as $provider_id) {
      if ($this->aiProvider->createInstance($provider_id)->isUsable()) {
        $usable = TRUE;
        break;
      }
    }

    $requirements['ai_module'] = [
      'title' => $this->t('AI'),
      'value' => $usable ? $this->t('Providers installed') : $this->t('You need to install and setup one AI Provider before you can use the AI module.'),
      'severity' => $usable ? RequirementSeverity::OK : RequirementSeverity::Warning,
    ];

    return $requirements + $this->builtAssetsRequirements();
  }

  /**
   * Checks that the front-end UI assets shipped by the AI module are built.
   *
   * The MDXEditor and JSON Schema Editor assets are only committed to tagged
   * releases. When using a development branch they must be built locally with
   * `npm run build`. Without them the MDXEditor textarea enhancement and the
   * `ai_json_schema` form element fall back to plain textareas.
   *
   * @return array
   *   Requirement entries keyed by id.
   */
  protected function builtAssetsRequirements(): array {
    $module_path = $this->moduleExtensionList->getPath('ai');
    $assets = [
      'ui/mdxeditor/dist/assets/main.js',
      'ui/json-schema-editor/dist/ai-json-schema.js',
    ];

    $missing = [];
    foreach ($assets as $asset) {
      if (!file_exists($module_path . '/' . $asset)) {
        $missing[] = $asset;
      }
    }

    if (empty($missing)) {
      return [
        'ai_built_assets' => [
          'title' => $this->t('AI built assets'),
          'value' => $this->t('Built JavaScript assets for the AI module are present.'),
          'severity' => RequirementSeverity::OK,
        ],
      ];
    }

    return [
      'ai_built_assets' => [
        'title' => $this->t('AI built assets'),
        'value' => $this->t('Built JavaScript assets for the AI module are missing.'),
        'description' => $this->t('The following built assets are missing: <code>@assets</code>. Run <code>npm ci</code> and <code>npm run build</code> in the <code>ai</code> module folder to generate them.', [
          '@assets' => implode(', ', $missing),
        ]),
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
