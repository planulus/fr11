<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Service;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\AiProviderInterface;
use Drupal\ai\Service\AiProviderValidator\AiProviderValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the AiProviderValidator constraint options handling.
 */
#[CoversClass(AiProviderValidator::class)]
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class AiProviderValidatorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'system',
  ];

  /**
   * Tests validating values against list and keyed constraint options.
   *
   * @param array $options
   *   The constraint options as defined by the provider.
   * @param string $value
   *   The submitted value.
   * @param bool $is_valid
   *   Whether the value is expected to be valid.
   */
  #[DataProvider('optionsProvider')]
  public function testConstraintOptions(array $options, string $value, bool $is_valid): void {
    $provider = $this->createStub(AiProviderInterface::class);
    $provider->method('getAvailableConfiguration')->willReturn([
      'voice' => [
        'type' => 'string',
        'required' => FALSE,
        'constraints' => [
          'options' => $options,
        ],
      ],
    ]);

    $validator = new AiProviderValidator($this->container->get('validation.basic_recursive_validator_factory'));
    $validator->addConstraints([]);
    $violations = $validator->validate($provider, 'model', 'text_to_speech', ['voice' => $value]);

    $this->assertCount($is_valid ? 0 : 1, $violations);
  }

  /**
   * Provides options, submitted values and expected validity.
   *
   * @return array
   *   Options, submitted values and expected validity.
   */
  public static function optionsProvider(): array {
    $keyed = ['edmund_32' => 'Edmund', 'nova_07' => 'Nova'];
    return [
      'list value' => [['alloy', 'ash'], 'ash', TRUE],
      'list invalid value' => [['alloy', 'ash'], 'echo', FALSE],
      'keyed stored value' => [$keyed, 'edmund_32', TRUE],
      'keyed label is not a stored value' => [$keyed, 'Edmund', FALSE],
      'keyed numeric stored value' => [[101 => 'Edmund'], '101', TRUE],
    ];
  }

}
