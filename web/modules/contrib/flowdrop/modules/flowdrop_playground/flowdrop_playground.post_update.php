<?php

/**
 * @file
 * Post-update hooks for the flowdrop_playground module.
 */

declare(strict_types=1);

use Drupal\flowdrop_playground\PlaygroundSessionMarker;
use Drupal\flowdrop_playground\Settings\PlaygroundChatMover;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;

/**
 * Settle auto_run to the shipped default on sites that never had the key.
 *
 * The key was introduced after the module's initial release, so config on
 * existing sites has no value for it — and the code fallback used to be TRUE,
 * which meant merely rendering a playground page started a workflow run.
 * config/install only applies at install time, so those sites need this to
 * converge. Sites that set the toggle explicitly keep their choice.
 */
function flowdrop_playground_post_update_default_auto_run_off(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_playground.settings');
  if ($config->get('auto_run') === NULL) {
    $config->set('auto_run', FALSE)->save();
  }
}

/**
 * Removes playground settings no runtime code ever read.
 *
 * `default_session_timeout`, `max_sessions_per_workflow` and
 * `message_retention_days` were shipped defaults with zero readers: nothing
 * timed a session out, capped concurrent sessions or pruned messages. The keys
 * are gone from the schema, so saved config has to shed them too or strict
 * config-schema validation fails on existing sites.
 */
function flowdrop_playground_post_update_remove_unread_settings(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_playground.settings');
  $changed = FALSE;

  $keys = [
    'default_session_timeout',
    'max_sessions_per_workflow',
    'message_retention_days',
  ];
  foreach ($keys as $key) {
    if ($config->get($key) !== NULL) {
      $config->clear($key);
      $changed = TRUE;
    }
  }

  if ($changed) {
    $config->save();
  }
}

/**
 * Seeds the reporting keys on existing sites with today's behaviour.
 *
 * `persist_job_logs` and `notice_level` arrived with #3592465. config/install
 * only applies at install time, so existing sites get the values that keep
 * what they had: a log row per job, every notice. A value already set stays.
 */
function flowdrop_playground_post_update_seed_reporting_keys(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_playground.settings');
  $changed = FALSE;
  if ($config->get('persist_job_logs') === NULL) {
    $config->set('persist_job_logs', TRUE);
    $changed = TRUE;
  }
  if ($config->get('notice_level') === NULL) {
    $config->set('notice_level', 'full');
    $changed = TRUE;
  }
  if ($changed) {
    $config->save();
  }
}

/**
 * Revokes the removed "execute playground workflow" permission from roles.
 *
 * The permission was declared and never checked; every Playground turn checks
 * `execute session workflow` (#3592465). Drupal refuses to save a role that
 * holds a permission no module declares, so roles granted it must shed it.
 */
function flowdrop_playground_post_update_revoke_execute_playground_workflow(): void {
  /** @var \Drupal\user\RoleInterface[] $roles */
  $roles = \Drupal::entityTypeManager()->getStorage('user_role')->loadMultiple();
  foreach ($roles as $role) {
    if (in_array('execute playground workflow', $role->getPermissions(), TRUE)) {
      $role->revokePermission('execute playground workflow')->save();
    }
  }
}

/**
 * Marks the sessions that already hold Playground messages (#3592465).
 *
 * New Playground sessions are stamped at creation; this catches the ones that
 * existed before. A session is marked when any of its message rows has the
 * origin `playground` (PlaygroundSessionMarker).
 *
 * Rows whose origin is still NULL are not inspected: post-updates of different
 * modules run in no guaranteed order, so
 * `flowdrop_session_post_update_backfill_message_origin()` may not have run
 * yet. Sessions that have such rows and no Playground row are counted in the
 * returned message instead; `drush flowdrop:playground:mark-sessions` marks
 * them once the origin backfill has run. An unmarked session opens on the
 * plain session page, which is always safe.
 *
 * Batched by session id. A session already marked is skipped, so re-running
 * converges.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_playground_post_update_mark_playground_sessions(?array &$sandbox = NULL): string {
  $batchSize = 200;
  $marker = \Drupal::service(PlaygroundSessionMarker::class);
  assert($marker instanceof PlaygroundSessionMarker);

  if (!isset($sandbox['last_id'])) {
    $sandbox['last_id'] = 0;
    $sandbox['marked'] = 0;
  }
  $lastIdRaw = $sandbox['last_id'];
  $markedRaw = $sandbox['marked'] ?? 0;
  $batch = $marker->markBatch(is_numeric($lastIdRaw) ? (int) $lastIdRaw : 0, $batchSize);
  $marked = (is_numeric($markedRaw) ? (int) $markedRaw : 0) + $batch['marked'];
  $sandbox['last_id'] = $batch['last_id'];
  $sandbox['marked'] = $marked;

  if ($batch['seen'] === $batchSize) {
    // The total is not known without a second pass over the table; report
    // indeterminate progress, never finished.
    $sandbox['#finished'] = 0.99;
    return (string) t('Marked @count Playground session(s) so far.', ['@count' => $marked]);
  }
  $sandbox['#finished'] = 1;

  $message = (string) t('Marked @count Playground session(s).', ['@count' => $marked]);
  $unchecked = $marker->uncheckedCount();
  if ($unchecked > 0) {
    $message .= ' ' . (string) t('@count session(s) not checked: their message origins are not backfilled yet; run "drush flowdrop:playground:mark-sessions" after this update to mark them.', ['@count' => $unchecked]);
  }
  return $message;
}

/**
 * Move every workflow's chat binding into its Playground settings.
 *
 * In 2.7.0 a chat turn binds through the workflow's Playground settings
 * (`third_party_settings.flowdrop_playground.chat`) and guesses nothing: a
 * workflow nobody set a chat up for has no chat. So no workflow that chats
 * today loses it, each stored workflow is moved once (PlaygroundChatMover):
 * - one that declares `turn` on its interface (2.7.0-alpha1) gets the
 *   binding those declare, and `turn` is stripped from its interface;
 * - otherwise one with `chat_input` / `chat_output` nodes gets the binding
 *   the 2.x chat found by type: the chat input's ports become interface
 *   inputs where they are not yet, the chat outputs' `message` ports
 *   replies. Where that differs from the old guess (the message went to a
 *   node picked by its id, a non-chat node printed to the chat), the
 *   workflow is still moved and a warning names the difference.
 *
 * A workflow made of text nodes only gets nothing and has no chat until
 * somebody sets it up; the workflow doctor lists it. A workflow that already
 * has Playground settings is left alone, so a re-run changes nothing.
 *
 * Saved normally: the schema snapshotter rebuilds the contract, which only
 * changes where an input was added (`turn` is not part of the built schema).
 * Batched 25 per pass.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_playground_post_update_move_interface_turn_ports(?array &$sandbox = NULL): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_workflow');
  $mover = \Drupal::service(PlaygroundChatMover::class);
  assert($mover instanceof PlaygroundChatMover);
  $logger = \Drupal::logger('flowdrop_playground');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = array_values($storage->getQuery()->accessCheck(FALSE)->execute());
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['moved'] = 0;
    $sandbox['noted'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;
  $moved = is_int($sandbox['moved'] ?? NULL) ? $sandbox['moved'] : 0;
  $noted = is_int($sandbox['noted'] ?? NULL) ? $sandbox['noted'] : 0;

  $batch = array_splice($ids, 0, 25);
  $sandbox['ids'] = $ids;
  foreach ($batch as $id) {
    $progress++;
    $workflow = is_int($id) || is_string($id) ? $storage->load($id) : NULL;
    if (!$workflow instanceof FlowDropWorkflowInterface) {
      continue;
    }
    try {
      $result = $mover->move($workflow);
    }
    catch (\InvalidArgumentException $e) {
      // The binding does not fit the workflow (a node it names is gone): one
      // such workflow must not stop the upgrade of the rest.
      $logger->warning('Workflow @id keeps its interface `turn`: its chat binding cannot be moved. @problems', [
        '@id' => (string) $workflow->id(),
        '@problems' => $e->getMessage(),
      ]);
      continue;
    }
    if ($result === NULL) {
      continue;
    }
    $workflow->save();
    $moved++;
    $logger->notice('Moved the chat binding of workflow @id into its Playground settings (from @source): @summary.', [
      '@id' => (string) $workflow->id(),
      '@source' => $result['source'] === 'interface_turn' ? 'the interface `turn`' : 'its chat nodes',
      '@summary' => $result['summary'],
    ]);
    if ($result['notes'] !== []) {
      $noted++;
      $logger->warning('Workflow @id now chats differently than before the upgrade: @notes Check its Playground settings.', [
        '@id' => (string) $workflow->id(),
        '@notes' => implode(' ', $result['notes']),
      ]);
    }
  }

  $sandbox['progress'] = $progress;
  $sandbox['moved'] = $moved;
  $sandbox['noted'] = $noted;
  $sandbox['#finished'] = ($ids === [] || $total === 0) ? 1 : $progress / $total;

  return (string) t('Moved the chat binding of @moved workflow(s) into their Playground settings; @noted of them chat differently from before (see the flowdrop_playground log).', [
    '@moved' => $moved,
    '@noted' => $noted,
  ]);
}
