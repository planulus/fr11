<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Constants;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers how origin is inferred for rows written before it existed.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(Origin::class)]
final class OriginTest extends UnitTestCase {

  /**
   * The inference rules, first match wins.
   *
   * @param string $role
   *   The row's role.
   * @param array<string, mixed> $metadata
   *   The row's metadata.
   * @param \Drupal\flowdrop_session\Constants\Origin $expected
   *   The inferred origin.
   */
  #[DataProvider('cases')]
  public function testInfer(string $role, array $metadata, Origin $expected): void {
    $this->assertSame($expected, Origin::infer($role, $metadata));
  }

  /**
   * The inference cases.
   *
   * @return array<string, array{string, array<string, mixed>, \Drupal\flowdrop_session\Constants\Origin}>
   *   Role, metadata, expected origin.
   */
  public static function cases(): array {
    return [
      'person typed it' => [MessageRole::USER, ['userName' => 'Ada'], Origin::User],
      'reply' => [MessageRole::ASSISTANT, ['source' => 'workflow_execution'], Origin::Workflow],
      'resume reply' => [MessageRole::ASSISTANT, ['source' => 'workflow_resume'], Origin::Workflow],
      'interrupt question' => [MessageRole::SYSTEM, ['type' => 'interrupt_request'], Origin::Interrupt],
      'started notice' => [MessageRole::SYSTEM, ['level' => 'info', 'display' => 'notice'], Origin::Engine],
      'job log' => [MessageRole::LOG, ['level' => 'info'], Origin::Engine],
      'executor trigger, user role' => [MessageRole::USER, ['triggered_by' => 'workflow_executor'], Origin::Engine],
      'executor trigger, system role' => [MessageRole::SYSTEM, ['triggered_by' => 'workflow_executor'], Origin::Engine],
      'unknown role' => ['tool', [], Origin::Engine],
    ];
  }

}
