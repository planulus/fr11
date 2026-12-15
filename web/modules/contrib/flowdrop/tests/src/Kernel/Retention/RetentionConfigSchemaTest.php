<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Retention;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the validation constraints on the retention settings.
 *
 * The schema accepts `delete` today so a later release can honour it without
 * a config migration; it must still refuse a value no release will ever mean
 * anything by — `slim` included, which 2.6.0-alpha2 accepted and which is now
 * gone precisely because it validated while doing nothing.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
final class RetentionConfigSchemaTest extends RetentionKernelTestBase {

  /**
   * Tests that the shipped defaults validate.
   */
  public function testShippedDefaultsValidate(): void {
    $violations = $this->validate($this->settings());
    $this->assertCount(0, $violations, (string) $violations);
  }

  /**
   * Tests that every mode a later release could honour is accepted.
   */
  public function testFutureModesAreAccepted(): void {
    foreach (['off', 'delete'] as $mode) {
      $data = $this->settingsWith('retention.flowdrop_job.mode', $mode);
      $this->assertCount(0, $this->validate($data), "Mode $mode was rejected.");
    }
  }

  /**
   * Tests that the withdrawn `slim` mode is refused on both policy types.
   *
   * It validated in 2.6.0-alpha2 and did nothing, which is the whole reason it
   * was withdrawn: config that passes while having no effect tells an operator
   * their data is governed when it is being kept forever.
   */
  public function testSlimModeIsRejected(): void {
    foreach (['retention.flowdrop_job.mode', 'retention.state_checkpoint.mode'] as $key) {
      $violations = $this->validate($this->settingsWith($key, 'slim'));

      $this->assertCount(1, $violations, "Mode slim was accepted at $key.");
      $this->assertSame($key, $violations->get(0)->getPropertyPath());
    }
  }

  /**
   * Tests that an unknown mode is a violation.
   */
  public function testUnknownModeIsRejected(): void {
    $data = $this->settingsWith('retention.flowdrop_job.mode', 'nonsense');

    $violations = $this->validate($data);

    $this->assertCount(1, $violations);
    $this->assertSame('retention.flowdrop_job.mode', $violations->get(0)->getPropertyPath());
  }

  /**
   * Tests that a negative age is a violation.
   */
  public function testNegativeAgeIsRejected(): void {
    $data = $this->settingsWith('retention.flowdrop_pipeline.failure_max_age', -1);

    $violations = $this->validate($data);

    $this->assertCount(1, $violations);
    $this->assertSame('retention.flowdrop_pipeline.failure_max_age', $violations->get(0)->getPropertyPath());
  }

  /**
   * The stored settings as a plain array.
   *
   * @return array<string, mixed>
   *   The raw config data.
   */
  private function settings(): array {
    $data = $this->config('flowdrop.settings')->getRawData();
    $this->assertIsArray($data['retention'] ?? NULL);
    $this->assertIsArray($data['retention']['flowdrop_job'] ?? NULL);
    $this->assertIsArray($data['retention']['flowdrop_pipeline'] ?? NULL);

    /** @var array<string, mixed> $data */
    return $data;
  }

  /**
   * The settings with one value replaced, by dotted path.
   *
   * @param string $path
   *   The dotted config path to overwrite.
   * @param mixed $value
   *   The replacement value.
   *
   * @return array<string, mixed>
   *   The modified config data.
   */
  private function settingsWith(string $path, mixed $value): array {
    $data = $this->settings();
    NestedArray::setValue($data, explode('.', $path), $value);

    /** @var array<string, mixed> $data */
    return $data;
  }

  /**
   * Validates a settings array against the typed config definition.
   *
   * @param array<string, mixed> $data
   *   The config data.
   *
   * @return \Symfony\Component\Validator\ConstraintViolationListInterface<int, \Symfony\Component\Validator\ConstraintViolationInterface>
   *   The violations.
   */
  private function validate(array $data): ConstraintViolationListInterface {
    $typed = $this->container->get('config.typed');
    $this->assertInstanceOf(TypedConfigManagerInterface::class, $typed);

    return $typed->createFromNameAndData('flowdrop.settings', $data)->validate();
  }

}
