<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the pipeline-only install arm of the session backfill.
 *
 * On a site without `flowdrop_session` the hook has neither a source (session
 * metadata) nor a destination (the `session_id` column, which that module
 * contributes) — so it must return before touching storage. Getting this
 * wrong is not a wrong value but a fatal `drush updb`: the first call would
 * be `getStorage('flowdrop_session')` on an entity type that does not exist,
 * and it would abort the update run partway through.
 *
 * The hook deliberately stays in `flowdrop_pipeline` rather than moving to
 * the module it is about, because moving it renames the function and Drupal
 * re-runs renamed post_updates on sites that already completed the original.
 * That trade is only safe if this arm holds, which is what this class is for.
 *
 * @group flowdrop
 * @group flowdrop_pipeline
 */
#[Group('flowdrop')]
#[Group('flowdrop_pipeline')]
class PipelineUpgradePathWithoutSessionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Deliberately omits flowdrop_session — that absence is the fixture.
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installConfig(['flowdrop_pipeline']);
    $this->container->get('module_handler')
      ->loadInclude('flowdrop_pipeline', 'post_update.php');
  }

  /**
   * The hook returns without a sandbox, without storage, without a message.
   *
   * An untouched sandbox is the contract with the update runner: a hook that
   * never sets `#finished` is treated as a single-pass, completed hook, which
   * is the right answer for a site with nothing to migrate.
   */
  public function testPipelineOnlyInstallDoesNothing(): void {
    $this->assertFalse(
      $this->container->get('module_handler')->moduleExists('flowdrop_session'),
      'The fixture requires flowdrop_session to be absent.',
    );

    $sandbox = NULL;
    flowdrop_pipeline_post_update_backfill_session_and_pending_interrupt($sandbox);

    $this->assertNull($sandbox, 'The hook must not open a sandbox it cannot fill.');
    $this->assertSame(
      [],
      $this->container->get('messenger')->all(),
      'A no-op must not report a migration to the operator.',
    );
  }

}
