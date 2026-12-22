<?php

namespace Drupal\ai_api_explorer\Hook;

use Drupal\Core\Asset\AttachedAssetsInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Link;
use Drupal\Core\Render\Element;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ai_api_explorer\ExplorerRunManager;
use Drupal\ai_api_explorer\ExplorerUi;
use Drupal\user\UserInterface;

/**
 * Contains hooks for ai_api_explorer module.
 */
class AiApiExplorer {

  use StringTranslationTrait;

  public function __construct(
    protected ExplorerRunManager $runManager,
  ) {
  }

  /**
   * Implements hook_js_settings_build().
   *
   * Renders the icons the scripts use, on pages that load explorer_ui, so the
   * scripts do not keep their own copies of the SVG markup.
   */
  #[Hook('js_settings_build')]
  public function jsSettingsBuild(array &$settings, AttachedAssetsInterface $assets): void {
    if (!isset($settings['aiApiExplorer']['icons'])) {
      return;
    }
    foreach (ExplorerUi::SCRIPT_ICONS as $name) {
      $settings['aiApiExplorer']['icons'][$name] = (string) ExplorerUi::icon($name);
    }
  }

  /**
   * Implements hook_cron().
   *
   * Deletes runs past the configured age and count limits.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->runManager->purge();
  }

  /**
   * Implements hook_user_predelete().
   *
   * Runs are private to their owner, so they go with the account.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $this->runManager->deleteForUser((int) $account->id());
  }

  /**
   * Implements hook_user_cancel().
   *
   * A blocked account keeps its runs, for when it is unblocked. Content
   * that is reassigned goes to the anonymous user, but runs are private
   * tests with their files, so they are deleted instead. Deleting the
   * account deletes them in hook_user_predelete().
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    if ($method === 'user_cancel_reassign') {
      $this->runManager->deleteForUser((int) $account->id());
    }
  }

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'ai_api_explorer_form' => [
        'render element' => 'form',
        'initial preprocess' => 'template_preprocess_ai_api_explorer_form',
      ],
      'ai_api_explorer_panel' => [
        'render element' => 'element',
        'initial preprocess' => 'template_preprocess_ai_api_explorer_panel',
      ],
      'ai_api_explorer_setup' => [
        'render element' => 'form',
        'initial preprocess' => 'template_preprocess_ai_api_explorer_setup',
      ],
      'ai_api_explorer_chat' => [
        'render element' => 'form',
        'initial preprocess' => 'template_preprocess_ai_api_explorer_chat',
      ],
      'ai_api_explorer_hub' => [
        'variables' => [
          'intro' => '',
          'actions' => [],
          'failures' => [],
          'groups' => [],
          'ready_count' => 0,
          'missing_count' => 0,
          'total' => 0,
        ],
      ],
      'ai_api_explorer_run' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_run',
        'variables' => [
          'id' => NULL,
          'badge' => NULL,
          'title' => NULL,
          'meta' => [],
          'time' => NULL,
          'status' => 'ok',
          'modifier' => NULL,
          'status_label' => NULL,
          'actions' => [],
          'content' => [],
          'error' => NULL,
          'code' => NULL,
          'extra' => [],
        ],
      ],
      'ai_api_explorer_code' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_code',
        'variables' => [
          'code' => '',
          'language' => 'PHP',
          'id' => NULL,
          'hint' => NULL,
        ],
      ],
      'ai_api_explorer_empty' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_empty',
        'variables' => [
          'title' => '',
          'text' => '',
          'icon' => 'history',
          'actions' => [],
        ],
      ],
      'ai_api_explorer_notice' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_notice',
        'variables' => [
          'title' => '',
          'text' => '',
          'type' => 'warning',
          'actions' => [],
        ],
      ],
      'ai_api_explorer_bars' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_bars',
        'variables' => [
          'items' => [],
          'foot' => '',
        ],
      ],
      'ai_api_explorer_kv' => [
        'variables' => [
          'items' => [],
        ],
      ],
      'ai_api_explorer_audio' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_audio',
        'variables' => [
          'url' => '',
          'mime' => '',
          'filename' => '',
          'label' => '',
          'playable' => TRUE,
        ],
      ],
      'ai_api_explorer_video' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_video',
        'variables' => [
          'url' => '',
          'mime' => '',
          'filename' => '',
          'label' => '',
          'width' => 0,
          'height' => 0,
          'download' => NULL,
        ],
      ],
      'ai_api_explorer_image' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_image',
        'variables' => [
          'url' => '',
          'alt' => '',
          'width' => NULL,
          'height' => NULL,
          'filename' => '',
          'title' => '',
          'title_label' => '',
          'title_actions' => [],
          'details' => [],
          'actions' => [],
          'transparent' => FALSE,
        ],
      ],
      'ai_api_explorer_audio_compare' => [
        'variables' => [
          'rows' => [],
        ],
      ],
      'ai_api_explorer_compare' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_compare',
        'variables' => [
          'before_url' => '',
          'after_url' => '',
          'before_label' => '',
          'after_label' => '',
          'alt' => '',
          'width' => NULL,
          'height' => NULL,
          'transparent' => FALSE,
        ],
      ],
      'ai_api_explorer_boxes' => [
        'initial preprocess' => 'template_preprocess_ai_api_explorer_boxes',
        'variables' => [
          'url' => '',
          'alt' => '',
          'width' => 0,
          'height' => 0,
          'boxes' => [],
          'min_score' => 0,
        ],
      ],
    ];
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_ai_tools_library_select_form_alter')]
  public function aiToolsLibrarySelectFormAlter(&$form, FormStateInterface $form_state, $form_id) {
    if (!empty($form['tools'])) {
      foreach (Element::getVisibleChildren($form['tools']) as $id) {
        $tool = $form['tools'][$id];
        if (empty($tool['#return_value'])) {
          continue;
        }
        $plugin_id = $tool['#return_value'];
        $description = '[' . Link::createFromRoute($this->t('Test this tool'), 'ai_api_explorer.form.tools_explorer', [], [
          'query' => [
            'tool' => $plugin_id,
          ],
          'attributes' => [
            'target' => '_blank',
          ],
        ])->toString() . ']<br>';
        $form['tools'][$id]['#suffix'] = '<p class="option">' . $description . '</p></div>';
      }
    }
  }

}
