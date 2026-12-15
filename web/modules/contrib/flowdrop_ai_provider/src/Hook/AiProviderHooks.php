<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Hook;

use Drupal\Core\Entity\EntityFormInterface;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\Component\Serialization\Yaml;
use Drupal\Component\Utility\Html;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Element;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\flowdrop_ai_provider\Service\AiOperationAvailability;

/**
 * Hook implementations for the FlowDrop AI Provider module.
 *
 * @internal
 */
final class AiProviderHooks {

  use StringTranslationTrait;

  public function __construct(
    protected readonly AiOperationAvailability $availability,
    protected readonly ExtensionPathResolver $extensionPathResolver,
  ) {}

  /**
   * The extension whose library pulls in our custom field widgets.
   */
  private const FIELD_WIDGET_TARGET_EXTENSION = 'flowdrop_ui_components';

  /**
   * The library within self::FIELD_WIDGET_TARGET_EXTENSION to extend.
   *
   * Every FlowDrop surface (editor, playground, standalone schema forms)
   * depends on this base library, so one dependency reaches all of them.
   */
  private const FIELD_WIDGET_TARGET_LIBRARY = 'flowdrop';

  /**
   * Implements hook_library_info_alter().
   *
   * Attaches the AI prompt / guardrail set field widgets so they can register
   * with the FlowDrop field registry. This has to ride along on a FlowDrop
   * library rather than use hook_page_attachments(): the workflow editor and
   * playground render through BareHtmlPageRenderer, which never invokes the
   * page attachment hooks, so a page-level attachment reaches every admin page
   * except the two that actually need the widgets.
   *
   * @param array<string, array<string, mixed>> $libraries
   *   Libraries defined by $extension, by reference.
   * @param string $extension
   *   The module/theme providing the libraries.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension !== self::FIELD_WIDGET_TARGET_EXTENSION
      || !isset($libraries[self::FIELD_WIDGET_TARGET_LIBRARY])
    ) {
      return;
    }

    $libraries[self::FIELD_WIDGET_TARGET_LIBRARY]['dependencies'][] = 'flowdrop_ai_provider/ai-prompt-field';
  }

  /**
   * Implements hook_form_flowdrop_node_type_edit_form_alter().
   */
  #[Hook('form_flowdrop_node_type_edit_form_alter')]
  public function formEditAlter(array &$form, FormStateInterface $form_state): void {
    $this->attachProviderWarning($form, $form_state);
  }

  /**
   * Implements hook_form_flowdrop_node_type_add_form_alter().
   */
  #[Hook('form_flowdrop_node_type_add_form_alter')]
  public function formAddAlter(array &$form, FormStateInterface $form_state): void {
    $this->attachProviderWarning($form, $form_state);
  }

  /**
   * Attaches a provider availability warning to the node type form.
   *
   * Shows a warning with links to compatible providers when no AI provider
   * is configured for the node type's operation type.
   *
   * @param array $form
   *   The form render array. Keys are int|string because Element::children()
   *   takes it by reference, so no narrower generic type holds here.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  private function attachProviderWarning(array &$form, FormStateInterface $form_state): void {
    $executorPlugin = $form['executor_plugin']['#value'] ?? NULL;
    if ($executorPlugin === NULL) {
      $formObject = $form_state->getFormObject();
      if (!$formObject instanceof EntityFormInterface) {
        return;
      }
      $entity = $formObject->getEntity();
      if (!$entity instanceof FlowDropNodeTypeInterface) {
        return;
      }
      $executorPlugin = $entity->getExecutorPlugin();
    }

    if (empty($executorPlugin)) {
      return;
    }

    $operationType = $this->availability->getOperationType($executorPlugin);
    if ($operationType === NULL
      || $this->availability->isExecutorAvailable($executorPlugin)
    ) {
      return;
    }

    $providerLinks = $this->buildCompatibleProviderLinks($operationType);
    $linksMarkup = !empty($providerLinks)
      ? '<p>' . $this->t('Compatible providers: @links', [
        '@links' => Markup::create(implode(', ', $providerLinks)),
      ]) . '</p>'
      : '';

    $readableType = str_replace('_', ' ', $operationType);

    $messageText = $this->t(
        'No AI provider is configured for the <strong>@type</strong> operation. Install and configure a compatible provider to enable this node type in the workflow sidebar.',
        ['@type' => $readableType],
    );

    $markup = implode('', [
      '<div class="messages-list">',
      '<div class="messages__wrapper">',
      '<div role="contentinfo" class="messages-list__item messages messages--warning">',
      '<div class="messages__header">',
      '<h2 class="messages__title">' . $this->t('Warning message') . '</h2>',
      '</div>',
      '<div class="messages__content">' . $messageText . $linksMarkup . '</div>',
      '</div>',
      '</div>',
      '</div>',
    ]);
    $form['provider_warning'] = [
      '#type' => 'markup',
      '#markup' => $markup,
      '#weight' => -200,
    ];

    // The warning is the whole page: configuring a node type that cannot run is
    // pure confusion, so every other section goes. Denying access by exclusion
    // rather than by an allow-list of known section keys keeps this correct as
    // FlowDrop's node type form grows or renames sections.
    foreach (Element::children($form) as $child) {
      // Leave the form API's own bookkeeping elements (form_id, form_token,
      // form_build_id) alone; they carry no UI.
      if ($child === 'provider_warning' || str_starts_with((string) $child, 'form_')) {
        continue;
      }
      $form[$child]['#access'] = FALSE;
    }
  }

  /**
   * Builds links to compatible AI provider modules from the registry.
   *
   * @param string $operationType
   *   The AI operation type (e.g., 'chat', 'text_to_speech').
   *
   * @return string[]
   *   Array of HTML anchor tag strings.
   */
  private function buildCompatibleProviderLinks(string $operationType): array {
    $registryPath = $this->extensionPathResolver->getPath('module', 'ai')
      . '/resources/ai.provider_registry.yml';

    if (!file_exists($registryPath)) {
      return [];
    }

    $registry = Yaml::decode(file_get_contents($registryPath));
    $providers = $registry['providers'] ?? [];
    $links = [];

    foreach ($providers as $providerInfo) {
      $capabilities = $providerInfo['capabilities'] ?? [];
      if (!in_array($operationType, $capabilities, TRUE)) {
        continue;
      }

      $label = $providerInfo['label'] ?? '';
      $url = $providerInfo['project_url'] ?? '';
      if (!empty($url) && !empty($label)) {
        $links[] = '<a href="' . Html::escape($url) . '" target="_blank">'
          . Html::escape($label) . '</a>';
      }
    }

    return $links;
  }

}
