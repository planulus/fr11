<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\flowdrop\Utility\RunPresenter;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the status badge mapping the page headers use.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(RunPresenter::class)]
final class RunPresenterTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // t() needs a translation service; the stub returns the string as is.
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Each status maps to a badge variant and a readable label.
   */
  #[DataProvider('statuses')]
  public function testStatusBadge(string $status, string $label, string $variant, bool $dot): void {
    $this->assertSame(
      ['label' => $label, 'variant' => $variant, 'dot' => $dot],
      RunPresenter::statusBadge($status),
    );
  }

  /**
   * Provides statuses with their badge.
   *
   * @return array<string, array{string, string, string, bool}>
   *   The cases.
   */
  public static function statuses(): array {
    return [
      'completed' => ['completed', 'Completed', 'success', FALSE],
      'failed' => ['failed', 'Failed', 'error', FALSE],
      'running' => ['running', 'Running', 'info', TRUE],
      'paused' => ['paused', 'Paused', 'warning', FALSE],
      'awaiting input' => ['awaiting_input', 'Awaiting input', 'warning', FALSE],
      'approval required' => ['approval_required', 'Approval required', 'warning', FALSE],
      'idle' => ['idle', 'Idle', 'warning', FALSE],
      'skipped' => ['skipped', 'Skipped', 'neutral', FALSE],
      'cancelled' => ['cancelled', 'Cancelled', 'neutral', FALSE],
      'resolved' => ['resolved', 'Resolved', 'success', FALSE],
      'acknowledged' => ['acknowledged', 'Acknowledged', 'success', FALSE],
      'expired' => ['expired', 'Expired', 'error', FALSE],
      'unknown' => ['half_done', 'Half done', 'neutral', FALSE],
    ];
  }

  /**
   * Every stored status has an explicit color, so a new case fails here.
   *
   * The admin lists and the run pages color a status through one map; a case
   * missing from it would silently print as a gray chip.
   */
  public function testEveryStatusHasColor(): void {
    $statuses = [];
    foreach ([JobStatus::class, PipelineStatus::class, SessionStatus::class, InterruptStatus::class] as $enum) {
      foreach ($enum::cases() as $case) {
        $statuses[] = $case->value;
      }
    }
    foreach ((new \ReflectionClass(WorkflowSnapshot::class))->getConstants() as $name => $value) {
      if (str_starts_with($name, 'STATUS_') && is_string($value)) {
        $statuses[] = $value;
      }
    }

    foreach (array_unique($statuses) as $status) {
      $this->assertArrayHasKey($status, RunPresenter::STATUS_VARIANTS, "Status '$status' has no color.");
    }
  }

  /**
   * Placeholders in a translated string are escaped once, not twice.
   */
  public function testPlainDecodesEscapedPlaceholders(): void {
    $markup = new TranslatableMarkup('called @tools', ['@tools' => 'Search & replace <b>']);
    $this->assertSame('called Search & replace <b>', RunPresenter::plain($markup));
  }

  /**
   * One map labels every status, so the badge, chips and timeline agree.
   */
  public function testStatusLabelIsOneMap(): void {
    $this->assertSame('Interrupted', RunPresenter::statusLabel('interrupted'));
    $this->assertSame('Half done', RunPresenter::statusLabel('half_done'));
    $this->assertSame(RunPresenter::statusLabel('failed'), RunPresenter::statusBadge('failed')['label']);
  }

  /**
   * The words around a duration are translatable.
   */
  public function testRunningAndNotAvailable(): void {
    $this->assertSame('1.2 s (running)', RunPresenter::running('1.2 s'));
    $this->assertSame('N/A', RunPresenter::notAvailable());
    $this->assertSame('first in, first out', RunPresenter::priorityLabel('fifo'));
  }

}
