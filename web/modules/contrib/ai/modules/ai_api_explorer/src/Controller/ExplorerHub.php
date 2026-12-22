<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\AiApiExplorerPluginManager;
use Drupal\ai_api_explorer\ExplorerAvailability;
use Drupal\ai_api_explorer\ExplorerUi;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The list of AI API Explorers, grouped by what they work with.
 */
final class ExplorerHub extends ControllerBase {

  /**
   * Groups of operation types, in the order they are shown.
   */
  public const GROUPS = [
    'text' => [
      'chat',
      'translate_text',
      'moderation',
      'text_classification',
      'decision',
      'summarize',
      'extractive_question_answering',
    ],
    'search' => ['embeddings', 'rerank'],
    'image' => ['text_to_image', 'image_to_image', 'image_classification', 'object_detection'],
    'av' => [
      'text_to_speech',
      'speech_to_text',
      'speech_to_speech',
      'audio_to_audio',
      'image_and_audio_to_video',
      'image_to_video',
    ],
    'other' => [],
  ];

  /**
   * The icon of each group.
   */
  private const ICONS = [
    'text' => 'file',
    'search' => 'search',
    'image' => 'image',
    'av' => 'audio',
    'other' => 'tool',
  ];

  public function __construct(
    protected AiApiExplorerPluginManager $explorerManager,
    protected ExplorerAvailability $availability,
    protected LoggerInterface $logger,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('plugin.manager.ai_api_explorer'),
      $container->get('ai_api_explorer.availability'),
      $container->get('logger.channel.ai_api_explorer'),
    );
  }

  /**
   * Builds the list of explorers.
   *
   * @return array
   *   The render array.
   */
  public function build(): array {
    $groups = [];
    foreach (array_keys(self::GROUPS) as $group) {
      $groups[$group] = [
        'id' => $group,
        'label' => $this->groupLabel($group),
        'items' => [],
      ];
    }
    $ready_count = 0;
    $broken_count = 0;
    foreach ($this->explorerManager->getDefinitions() as $id => $definition) {
      try {
        $explorer = $this->explorerManager->createInstance($id);
        if (!$explorer->hasAccess($this->currentUser())) {
          continue;
        }
        $item = $this->buildItem($id, $explorer);
      }
      catch (\Throwable $exception) {
        // Listed, so a broken explorer is noticed instead of missing. This
        // also covers an explorer whose labels or access check throw.
        $this->logger->error('The @explorer explorer could not be loaded: @message', [
          '@explorer' => $id,
          '@message' => $exception->getMessage(),
        ]);
        if ($this->currentUser()->hasPermission('access ai prompt')) {
          $item = $this->buildBrokenItem($id, $definition, $exception);
          $groups[$item['group']]['items'][] = $item;
          $broken_count++;
        }
        continue;
      }
      $ready_count += $item['ready'] ? 1 : 0;
      $groups[$item['group']]['items'][] = $item;
    }
    foreach ($groups as $key => &$group) {
      // Ready explorers first, then by title.
      usort($group['items'], fn (array $a, array $b) => [$b['ready'], $a['title']] <=> [$a['ready'], $b['title']]);
      if (!$group['items']) {
        unset($groups[$key]);
      }
    }
    unset($group);
    $total = array_sum(array_map(fn (array $group) => count($group['items']), $groups));

    $failures = [];
    foreach ($this->availability->getFailures() as $failure) {
      $failures[] = ExplorerUi::notice(
        $this->t('@provider failed to load.', ['@provider' => $failure['label']]),
        $this->t('It threw an error while this page checked which providers are usable: @message The other providers still work.', ['@message' => $failure['message']]),
      );
    }

    $providers = Url::fromRoute('ai.admin_providers');
    return [
      '#theme' => 'ai_api_explorer_hub',
      '#intro' => $this->t('Try each AI operation against the providers on this site. Every explorer shows the PHP to make the same call from your own code.'),
      '#actions' => $providers->access() ? [
        ExplorerUi::linkButton($this->t('Manage providers'), $providers->toString(), 'settings'),
      ] : [],
      '#failures' => $failures,
      '#groups' => array_values($groups),
      '#ready_count' => $ready_count,
      '#missing_count' => $total - $ready_count - $broken_count,
      '#total' => $total,
      '#attached' => ['library' => ['ai_api_explorer/hub']],
      '#cache' => [
        'contexts' => ['user.permissions'],
        'tags' => ['config:ai.settings'],
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Builds the card of one explorer.
   *
   * @param string $id
   *   The explorer plugin ID.
   * @param object $explorer
   *   The explorer plugin.
   *
   * @return array
   *   The card variables.
   */
  protected function buildItem(string $id, object $explorer): array {
    $operation_types = $explorer instanceof AiApiExplorerPluginBase ? $explorer->getOperationTypes() : [];
    $group = 'other';
    foreach (self::GROUPS as $key => $types) {
      if (array_intersect($operation_types, $types)) {
        $group = $key;
        break;
      }
    }

    $providers = [];
    $ready = TRUE;
    $warning = NULL;
    foreach ($operation_types as $operation_type) {
      $usable = $this->availability->getProviders($operation_type);
      $providers += $usable;
      $ready = $ready && $usable;
    }
    foreach ($this->availability->getFailures() as $failure) {
      if (array_intersect($operation_types, $failure['operation_types'])) {
        $warning = $this->t('@provider failed to load', ['@provider' => $failure['label']]);
      }
    }
    if (!$operation_types) {
      try {
        $ready = $explorer->isActive();
      }
      catch (\Throwable $exception) {
        $ready = FALSE;
        $warning = $this->t('Failed to check: @message', ['@message' => $exception->getMessage()]);
      }
    }
    $summary = $explorer instanceof AiApiExplorerPluginBase ? $explorer->getHubSummary() : NULL;

    $title = (string) $explorer->getLabel();
    $short = preg_replace('/ Explorer$/', '', $title);
    $description = (string) $explorer->getDescription();
    $providers_label = $summary ?? implode(', ', $providers);
    return [
      'id' => $id,
      'group' => $group,
      'title' => $short,
      'description' => $description,
      'url' => Url::fromRoute('ai_api_explorer.form.' . $id)->toString(),
      'ready' => (bool) $ready,
      'broken' => FALSE,
      'providers' => $providers_label,
      'warning' => $warning,
      'icon' => ExplorerUi::icon($id === 'chat_generator' ? 'chat' : self::ICONS[$group], 20),
      'search' => mb_strtolower($short . ' ' . $description . ' ' . $providers_label),
    ];
  }

  /**
   * Builds the card of an explorer that could not be loaded.
   *
   * @param string $id
   *   The explorer plugin ID.
   * @param array $definition
   *   The plugin definition.
   * @param \Throwable $exception
   *   What went wrong.
   *
   * @return array
   *   The card variables.
   */
  protected function buildBrokenItem(string $id, array $definition, \Throwable $exception): array {
    $title = preg_replace('/ Explorer$/', '', (string) ($definition['title'] ?? $id));
    $description = (string) ($definition['description'] ?? '');
    return [
      'id' => $id,
      'group' => 'other',
      'title' => $title,
      'description' => $description,
      'url' => NULL,
      'ready' => FALSE,
      'broken' => TRUE,
      'providers' => '',
      'warning' => $this->t('Could not load: @message', ['@message' => $exception->getMessage()]),
      'icon' => ExplorerUi::icon('warning', 20),
      'search' => mb_strtolower($title . ' ' . $description),
    ];
  }

  /**
   * Returns the label of a group.
   */
  protected function groupLabel(string $group): TranslatableMarkup {
    return match ($group) {
      'text' => $this->t('Text'),
      'search' => $this->t('Search and ranking'),
      'image' => $this->t('Image'),
      'av' => $this->t('Audio and video'),
      default => $this->t('Tools and more'),
    };
  }

}
