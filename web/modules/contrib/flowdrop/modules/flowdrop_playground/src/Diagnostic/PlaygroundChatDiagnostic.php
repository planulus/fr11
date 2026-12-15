<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Diagnostic;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_playground\Settings\PlaygroundChatChecker;
use Drupal\flowdrop_playground\Settings\PlaygroundChatMover;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_session\Turn\TurnBinding;
use Drupal\flowdrop_workflow\Diagnostic\DiagnosticContext;
use Drupal\flowdrop_workflow\Diagnostic\Finding;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetThirdPartySetting;
use Drupal\flowdrop_workflow\Diagnostic\RemedyOption;
use Drupal\flowdrop_workflow\Diagnostic\Severity;
use Drupal\flowdrop_workflow\Diagnostic\WorkflowDiagnosticInterface;
use Drupal\flowdrop_workflow\Service\TurnPortDeriver;

/**
 * Reports the state of a workflow's chat setup, as the Playground sees it.
 *
 * Since 2.7.0 a workflow chats only when somebody set it up: its Playground
 * settings (`third_party_settings.flowdrop_playground.chat`) say which input
 * the message fills and which node ports print as replies. This diagnostic
 * lives here, not in flowdrop_workflow, because that module knows nothing of
 * the Playground:
 * - the workflow still declares the deprecated interface `turn` (warning;
 *   the remedy moves it into the settings, PlaygroundChatMover);
 * - the settings are half-set, a message bound and nothing printing
 *   (warning);
 * - the settings point at an input, node or port that is gone (warning; the
 *   remedy drops the stale part);
 * - the workflow has chat-shaped nodes but no settings (info: a valid state,
 *   it simply has no chat; where the chat nodes are enough to set it up the
 *   same move is offered).
 *
 * @internal
 */
final class PlaygroundChatDiagnostic implements WorkflowDiagnosticInterface {

  use StringTranslationTrait;

  /**
   * The workflow still declares `turn` on its interface (deprecated).
   */
  public const string CODE_TURN_DECLARED = 'PLAYGROUND_TURN_DECLARED';

  /**
   * A message is bound, and no reply prints.
   */
  public const string CODE_HALF_SET = 'PLAYGROUND_CHAT_HALF_SET';

  /**
   * The workflow has chat-shaped nodes and no Playground settings.
   */
  public const string CODE_NOT_SET_UP = 'PLAYGROUND_CHAT_NOT_SET_UP';

  /**
   * Remedy: move the binding into the Playground settings.
   */
  private const string REMEDY_MOVE = 'move_to_playground_settings';

  /**
   * Remedy: drop the reply that points nowhere.
   */
  private const string REMEDY_DROP_REPLY = 'drop_reply';

  /**
   * Remedy: unbind the input that is gone.
   */
  private const string REMEDY_UNBIND_INPUT = 'unbind_input';

  /**
   * Node types that make a workflow chat-shaped.
   */
  private const array CHAT_SHAPED_TYPES = [
    TurnPortDeriver::CHAT_INPUT,
    TurnPortDeriver::CHAT_OUTPUT,
    'text_input',
    'text_output',
  ];

  /**
   * Constructs the diagnostic.
   *
   * @param \Drupal\flowdrop_playground\Settings\PlaygroundChatSettings $settings
   *   Reads the stored settings.
   * @param \Drupal\flowdrop_playground\Settings\PlaygroundChatMover $mover
   *   Plans moving a binding into the settings.
   * @param \Drupal\flowdrop_playground\Settings\PlaygroundChatChecker $checker
   *   Finds references in the settings that are gone.
   */
  public function __construct(
    private readonly PlaygroundChatSettings $settings,
    private readonly PlaygroundChatMover $mover,
    private readonly PlaygroundChatChecker $checker,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'playground_chat';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Playground chat');
  }

  /**
   * {@inheritdoc}
   */
  public function diagnose(DiagnosticContext $context): array {
    $workflow = $context->workflow();
    $findings = [];

    $declaresTurn = FALSE;
    foreach ([...$workflow->getInputPorts(), ...$workflow->getOutputPorts()] as $entry) {
      if (isset($entry['turn'])) {
        $declaresTurn = TRUE;
        break;
      }
    }
    if ($declaresTurn) {
      $findings[] = new Finding(
        $this->id(),
        self::CODE_TURN_DECLARED,
        Severity::Warning,
        'workflow',
        'The workflow interface still declares a chat `turn`, which is deprecated and removed in flowdrop:3.0.0. The chat is set up in the workflow\'s Playground settings.',
        [],
        [
          new RemedyOption(
            self::REMEDY_MOVE,
            $this->t('Move it into the Playground settings'),
            $this->t('Store the chat binding as Playground settings and remove `turn` from the interface.'),
          ),
        ],
      );
    }

    $stored = $this->settings->get($workflow);
    if ($stored !== NULL) {
      $binding = $this->settings->binding($workflow);
      if ($binding instanceof TurnBinding && $binding->isHalfSet()) {
        $findings[] = new Finding(
          $this->id(),
          self::CODE_HALF_SET,
          Severity::Warning,
          'workflow',
          'The Playground settings send the chat message to the workflow, but no reply is chosen, so nothing prints in the chat. Choose which node ports print as replies in the Playground tab.',
        );
      }
      foreach ($this->checker->problems($workflow) as $problem) {
        $isInput = $problem['code'] === PlaygroundChatChecker::CODE_INPUT_MISSING;
        $findings[] = new Finding(
          $this->id(),
          $problem['code'],
          Severity::Warning,
          $problem['locator'],
          $problem['message'],
          $problem['context'],
          [
            new RemedyOption(
              $isInput ? self::REMEDY_UNBIND_INPUT : self::REMEDY_DROP_REPLY,
              $isInput ? $this->t('Unbind the input') : $this->t('Drop the reply'),
              $isInput
                ? $this->t('Remove the bindings that point at inputs that are gone from the Playground settings.')
                : $this->t('Remove the replies that point at nodes or ports that are gone from the Playground settings.'),
            ),
          ],
        );
      }
    }
    elseif (!$declaresTurn && $this->chatShapedNodes($context) !== []) {
      $nodes = $this->chatShapedNodes($context);
      $remedies = [];
      if ($this->planFor($context) !== NULL) {
        $remedies[] = new RemedyOption(
          self::REMEDY_MOVE,
          $this->t('Set up the chat from the chat nodes'),
          $this->t('Bind the chat input and chat output nodes in the Playground settings, as the 2.x chat found them by type.'),
        );
      }
      $findings[] = new Finding(
        $this->id(),
        self::CODE_NOT_SET_UP,
        Severity::Info,
        'workflow',
        sprintf('The workflow has chat-shaped nodes (%s) but no Playground settings, so it has no chat until it is set up. That is fine for a workflow that is not used in chat; to chat with it, set it up in the Playground tab.', implode(', ', $nodes)),
        [],
        $remedies,
      );
    }

    return $findings;
  }

  /**
   * {@inheritdoc}
   */
  public function buildMutations(Finding $finding, string $remedyId, array $params, DiagnosticContext $context): array {
    $workflow = $context->workflow();
    if ($remedyId === self::REMEDY_MOVE) {
      $plan = $this->planFor($context);
      if ($plan !== NULL) {
        return $plan;
      }
      // Settings already stored: the interface `turn` is left over and the
      // settings win, so removing it changes nothing a person can see.
      return $this->settings->get($workflow) === NULL ? [] : PlaygroundChatMover::clearTurns($workflow);
    }

    if (!in_array($remedyId, [self::REMEDY_DROP_REPLY, self::REMEDY_UNBIND_INPUT], TRUE)) {
      return [];
    }
    // Whichever stale reference was chosen, the edit stores the settings with
    // ALL of them dropped. Edits for several findings are built from the same
    // stored state and written in turn, so one that only dropped its own
    // reference would undo the others'; this way they all say the same.
    $chat = $this->settings->get($workflow);
    $problems = $this->checker->problems($workflow);
    if ($chat === NULL || $problems === []) {
      return [];
    }
    foreach ($problems as $problem) {
      if ($problem['code'] === PlaygroundChatChecker::CODE_INPUT_MISSING) {
        $key = $problem['context']['key'] ?? '';
        if (in_array($key, ['message', 'history', 'session_id', 'message_id'], TRUE)) {
          $chat[$key] = NULL;
        }
        continue;
      }
      $chat['replies'] = array_values(array_filter(
        $chat['replies'],
        static fn (array $reply): bool => $reply['node_id'] !== ($problem['context']['node_id'] ?? NULL)
          || $reply['port'] !== ($problem['context']['port'] ?? NULL),
      ));
    }
    return [new SetThirdPartySetting(PlaygroundChatSettings::MODULE, PlaygroundChatSettings::KEY, $chat)];
  }

  /**
   * The edits that move the workflow's binding, or NULL when none apply.
   *
   * @return list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface>|null
   *   The mover's plan; NULL when there is nothing to move or the binding
   *   does not fit the workflow.
   */
  private function planFor(DiagnosticContext $context): ?array {
    try {
      $plan = $this->mover->plan($context->workflow());
    }
    catch (\InvalidArgumentException) {
      return NULL;
    }
    return $plan['mutations'] ?? NULL;
  }

  /**
   * The chat-shaped node types the workflow has, once each.
   *
   * @return list<string>
   *   Node type ids, in vocabulary order.
   */
  private function chatShapedNodes(DiagnosticContext $context): array {
    $present = [];
    foreach (array_keys($context->nodesById()) as $nodeId) {
      $present[$context->nodeTypeId($nodeId)] = TRUE;
    }
    return array_values(array_filter(self::CHAT_SHAPED_TYPES, static fn (string $type): bool => isset($present[$type])));
  }

}
