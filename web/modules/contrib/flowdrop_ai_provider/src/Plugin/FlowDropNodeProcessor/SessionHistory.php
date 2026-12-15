<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Session History nodes.
 *
 * Reads the conversation history (user/assistant messages) of a FlowDrop
 * session, end-anchored so the newest exchanges are always included, and
 * outputs it in the shape the Chat node's history input consumes. Log and
 * system rows never count against the budget, and the triggering message
 * (when message_id is wired) is excluded — it travels separately as the
 * current chat message.
 */
#[FlowDropNodeProcessor(
  id: 'session_history',
  label: new TranslatableMarkup('Session History'),
  description: 'Loads the recent conversation history of a FlowDrop session for multi-turn chat',
  version: '1.0.0',
)]
final class SessionHistory extends AbstractFlowDropNodeProcessor {

  /**
   * Default number of user/assistant pairs when nothing overrides it.
   */
  protected const DEFAULT_PAIRS = 4;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $sessionId = (int) $params->get('session_id', 0);
    if ($sessionId <= 0) {
      throw new \InvalidArgumentException('A session_id is required to load conversation history.');
    }

    $session = $this->entityTypeManager
      ->getStorage('flowdrop_session')
      ->load($sessionId);
    if (!$session instanceof FlowDropSessionInterface) {
      throw new \RuntimeException("FlowDrop session {$sessionId} not found.");
    }

    $limit = 2 * max(1, (int) $params->get('history_context_length', self::DEFAULT_PAIRS));

    $storage = $this->entityTypeManager->getStorage('flowdrop_session_message');
    $query = $storage->getQuery()
      ->condition('session_id', $sessionId)
      ->condition('role', ['user', 'assistant'], 'IN')
      ->sort('sequence_number', 'DESC')
      ->range(0, $limit)
      ->accessCheck(FALSE);

    // Anchor before the triggering message so it is never duplicated:
    // it reaches the model separately as the current chat message.
    $messageId = (int) $params->get('message_id', 0);
    if ($messageId > 0) {
      $trigger = $storage->load($messageId);
      if ($trigger instanceof FlowDropSessionMessageInterface) {
        $query->condition('sequence_number', $trigger->getSequenceNumber(), '<');
      }
    }

    $history = [];
    foreach (array_reverse($storage->loadMultiple($query->execute())) as $message) {
      if (!$message instanceof FlowDropSessionMessageInterface) {
        continue;
      }
      $content = $message->getContent();
      if ($content === '') {
        continue;
      }
      $history[] = [
        'role' => $message->getRole(),
        'content' => $content,
        'timestamp' => $message->getTimestamp(),
      ];
    }

    return [
      'history' => $history,
      'count' => count($history),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (isset($params['history_context_length'])) {
      $length = $params['history_context_length'];
      if (!is_numeric($length) || (int) $length < 1) {
        return ValidationResult::error('history_context_length', 'The history context length must be a positive number of message pairs.');
      }
    }
    return parent::validateParams($params);
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'session_id' => [
          'type' => 'integer',
          'title' => 'Session ID',
          'description' => 'The FlowDrop session to read history from (wire from Chat Input sessionId).',
          'required' => TRUE,
        ],
        'message_id' => [
          'type' => 'integer',
          'title' => 'Message ID',
          'description' => 'The triggering message (wire from Chat Input messageId); it and anything after it are excluded from history.',
          'required' => FALSE,
        ],
        'history_context_length' => [
          'type' => 'integer',
          'title' => 'History context length',
          'description' => 'The number of user and assistant message pairs to return, counting backwards from the newest.',
          'default' => self::DEFAULT_PAIRS,
          'minimum' => 1,
          'maximum' => 100,
          'required' => FALSE,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'history' => [
          'type' => 'array',
          'description' => 'Conversation messages, oldest first, in the shape the Chat node history input consumes.',
          'items' => [
            'type' => 'object',
            'properties' => [
              'role' => ['type' => 'string'],
              'content' => ['type' => 'string'],
              'timestamp' => ['type' => 'integer'],
            ],
          ],
        ],
        'count' => [
          'type' => 'integer',
          'description' => 'Number of history messages returned.',
        ],
      ],
    ];
  }

}
