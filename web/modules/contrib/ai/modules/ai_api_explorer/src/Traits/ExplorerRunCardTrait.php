<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Traits;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerRunManager;
use Drupal\ai_api_explorer\ExplorerUi;

/**
 * The results region of an explorer and the card of each run.
 *
 * @internal
 *   Part of \Drupal\ai_api_explorer\AiApiExplorerPluginBase, split out
 *   for readability. Explorers extend that class instead of using this
 *   trait.
 */
trait ExplorerRunCardTrait {

  /**
   * Fills the results region with a header and run cards.
   *
   * @param array $results
   *   The results region from buildLayout().
   * @param array $cards
   *   Render arrays of run cards, newest first.
   * @param array $head_actions
   *   Render arrays of actions in the results header, such as Clear.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $empty_text
   *   What the empty state says before the first run.
   *
   * @return array
   *   The results region.
   */
  protected function fillResults(array $results, array $cards, array $head_actions = [], string|TranslatableMarkup|null $empty_text = NULL): array {
    $count = count($cards);
    // The phone Results tab shows the count too.
    $results['#attributes']['data-aie-run-count'] = $count;
    $results['head'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['aie-results__head']],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $this->t('Results'),
        '#attributes' => ['class' => ['aie-results__title']],
      ],
      'count' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $this->formatPlural($count, '1 run', '@count runs'),
        '#attributes' => ['class' => ['aie-chip']],
        '#access' => $count > 0,
      ],
      'spacer' => [
        '#markup' => '<span class="aie-grow"></span>',
      ],
      'actions' => $head_actions,
    ];
    $results['runs'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['aie-runs'],
        'data-aie-runs' => '',
      ],
    ] + $cards;
    if (!$count) {
      $results['runs']['empty'] = [
        '#type' => 'container',
        '#attributes' => ['data-aie-runs-empty' => ''],
        'state' => ExplorerUi::emptyState($this->t('No runs yet'), $empty_text ?? $this->t('Set up the request and run it. Results show up here.')),
      ];
    }
    return $results;
  }

  /**
   * Fills the results region with the current user's runs.
   *
   * @param array $results
   *   The results region from buildLayout().
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $empty_text
   *   What the empty state says before the first run.
   *
   * @return array
   *   The results region.
   */
  protected function buildRunResults(array $results, FormStateInterface $form_state, string|TranslatableMarkup|null $empty_text = NULL): array {
    $runs = $this->runManager()->getRuns($this->getPluginId(), $form_state);
    $cards = [];
    foreach ($runs as $run) {
      $cards['run_' . $run->uuid()] = $this->buildRunCard($run);
    }
    $actions = [];
    if ($runs) {
      $actions['clear'] = [
        '#type' => 'submit',
        '#value' => $this->t('Clear'),
        '#name' => 'aie_clear',
        '#limit_validation_errors' => [],
        '#submit' => ['::submitForm'],
        '#ajax' => [
          'callback' => $this->getAjaxResponseId(),
          'wrapper' => $results['#attributes']['id'],
        ],
        '#attributes' => ['class' => ['button--small']],
      ];
    }
    $results = $this->fillResults($results, $cards, $actions, $empty_text);
    $results['note'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => Markup::create(ExplorerUi::icon('history', 14) . Html::escape((string) ($this->runManager()->isEnabled()
        ? $this->t('History is on: runs are saved until you clear them or they pass the limits in the history settings.')
        : $this->t('History is off: runs are cleared when you leave this page.')))),
      '#attributes' => ['class' => ['aie-note']],
      '#weight' => 100,
    ];
    if ($form_state->hasAnyErrors()) {
      $results['messages'] = [
        '#type' => 'status_messages',
        '#weight' => -100,
      ];
    }
    return $results;
  }

  /**
   * Builds the card of one run.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   The render array.
   */
  protected function buildRunCard(ExplorerRunInterface $run): array {
    $failed = $run->getStatus() === ExplorerRunStatus::Error;
    $code = $failed ? NULL : $this->buildRunCode($run);
    $card = ExplorerUi::run([
      'id' => 'aie-run-' . $run->uuid(),
      'badge' => $this->runBadge($run),
      'title' => $this->runTitle($run),
      'meta' => $this->runMeta($run),
      'time' => $this->formatRunTime($run),
      'status' => $failed ? 'error' : 'ok',
      'status_label' => $failed ? $this->t('Failed') : NULL,
      'actions' => $this->runActions($run),
      'content' => $failed ? [] : $this->buildRunOutput($run),
      'error' => $failed ? [
        'title' => $this->t('The request failed.'),
        'message' => $run->getError(),
        'actions' => [
          '#type' => 'html_tag',
          '#tag' => 'button',
          '#value' => Markup::create(ExplorerUi::icon('retry', 14) . Html::escape((string) $this->t('Retry'))),
          '#attributes' => [
            'type' => 'button',
            'class' => ['aie-btn', 'aie-btn--sm'],
            'data-aie-rerun' => '',
          ],
        ],
      ] : NULL,
      'code' => $code !== NULL ? ExplorerUi::code($code) : NULL,
    ]);
    // The card is themed, so its actions variable is only ever markup. A
    // submit button has to be a child of the element instead, or the form
    // API never registers it and pressing it does nothing. The pre render
    // puts it back among the other buttons for the template.
    $buttons = $this->runFormActions($run);
    if ($buttons) {
      $card += $buttons;
      $card['#aie_form_actions'] = array_keys($buttons);
      $card['#pre_render'][] = [static::class, 'moveRunFormActions'];
    }
    return $card;
  }

  /**
   * Returns the buttons of a run card that submit the form.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   Form elements keyed by name.
   */
  protected function runFormActions(ExplorerRunInterface $run): array {
    return $this->supportsArchiveExport() ? $this->exportArchiveAction($run) : [];
  }

  /**
   * Moves the submit buttons of a card into the actions the template shows.
   *
   * @param array $element
   *   The card.
   *
   * @return array
   *   The card, with the buttons among its actions.
   */
  public static function moveRunFormActions(array $element): array {
    foreach ($element['#aie_form_actions'] ?? [] as $key) {
      if (isset($element[$key])) {
        $element['#actions'] = [$key => $element[$key]] + ($element['#actions'] ?? []);
        unset($element[$key]);
      }
    }
    return $element;
  }

  /**
   * Builds the output of a successful run. Explorers override this.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   The render array.
   */
  protected function buildRunOutput(ExplorerRunInterface $run): array {
    return [];
  }

  /**
   * Returns the PHP that reproduces a run, or NULL for none.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return string|null
   *   The code.
   */
  protected function buildRunCode(ExplorerRunInterface $run): ?string {
    return NULL;
  }

  /**
   * Returns the title of a run card, such as the prompt.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup|array|null
   *   Text, which is escaped, or a render array.
   */
  protected function runTitle(ExplorerRunInterface $run): string|TranslatableMarkup|array|null {
    return $run->label() ?: NULL;
  }

  /**
   * Returns the badge of a run card, such as the task.
   */
  protected function runBadge(ExplorerRunInterface $run): string|TranslatableMarkup|null {
    return NULL;
  }

  /**
   * Returns short facts about a run: model, duration and token usage.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   Strings shown as chips.
   */
  protected function runMeta(ExplorerRunInterface $run): array {
    $meta = [];
    if ($model = $this->modelLabel($run->getProvider(), $run->getModel())) {
      $meta[] = $model;
    }
    if ($run->getDuration() !== NULL) {
      $meta[] = ExplorerUi::duration($run->getDuration());
    }
    $usage = $run->getUsage();
    if (isset($usage['input'], $usage['output'])) {
      $meta[] = (string) $this->t('@in in · @out out', ['@in' => $usage['input'], '@out' => $usage['output']]);
    }
    return $meta;
  }

  /**
   * Returns the label of a provider and model, such as "OpenAI · gpt-5.4".
   *
   * @param string $provider_id
   *   The provider ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return string
   *   The label, or an empty string.
   */
  protected function modelLabel(string $provider_id, string $model_id): string {
    if ($provider_id === '') {
      return $model_id;
    }
    $definition = $this->providerManager->getDefinition($provider_id, FALSE);
    $provider = $definition ? (string) ($definition['label'] ?? $provider_id) : $provider_id;
    return $model_id === '' ? $provider : $provider . ' · ' . $model_id;
  }

  /**
   * Returns the buttons of a run card.
   *
   * Stored runs can be edited and run again, and deleted.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return array
   *   Render arrays.
   */
  protected function runActions(ExplorerRunInterface $run): array {
    // Export JSON comes first and is offered for an unsaved run too: with
    // run history off, which is the default, a run is never saved, and the
    // export works all the same. Edit and Delete do need a saved run.
    $actions = $this->supportsJsonExport() ? $this->exportRunAction($run) : [];
    if ($run->isNew()) {
      return $actions;
    }
    $actions['edit'] = [
      '#type' => 'link',
      '#title' => ExplorerUi::icon('edit', 15),
      '#url' => Url::fromRoute('<current>', [], ['query' => ['run' => $run->uuid()]]),
      '#attributes' => [
        'class' => ['aie-icon-btn'],
        'aria-label' => (string) $this->t('Edit and run again'),
        'title' => (string) $this->t('Edit and run again'),
      ],
    ];
    // A link element, so the CSRF token placeholder is replaced also when
    // the card is rendered in an AJAX response.
    $actions['delete'] = [
      '#type' => 'link',
      '#title' => ExplorerUi::icon('trash', 15),
      '#url' => Url::fromRoute('ai_api_explorer.run_delete', ['ai_api_explorer_run' => $run->id()]),
      '#attributes' => [
        'class' => ['aie-icon-btn', 'use-ajax'],
        'aria-label' => (string) $this->t('Delete this run'),
        'title' => (string) $this->t('Delete this run'),
      ],
      '#attached' => ['library' => ['core/drupal.ajax']],
    ];
    return $actions;
  }

  /**
   * Returns when a run happened, for people.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   *
   * @return string
   *   For example "Today 15:31" or "Sep 24, 09:12".
   */
  protected function formatRunTime(ExplorerRunInterface $run): string {
    $created = $run->getCreatedTime();
    if (!$created) {
      return '';
    }
    $formatter = $this->dateFormatter;
    if (!$formatter || !$this->time) {
      return '';
    }
    if ($formatter->format($created, 'custom', 'Y-m-d') === $formatter->format($this->time->getRequestTime(), 'custom', 'Y-m-d')) {
      return (string) $this->t('Today @time', ['@time' => $formatter->format($created, 'custom', 'H:i')]);
    }
    return $formatter->format($created, 'custom', 'M j, H:i');
  }

  /**
   * Returns the run manager.
   */
  abstract protected function runManager(): ExplorerRunManager;

}
