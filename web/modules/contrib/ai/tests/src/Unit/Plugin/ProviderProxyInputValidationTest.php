<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Plugin;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\OperationType;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiSetupFailureException;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\OperationTypeInterface;
use Drupal\ai\Plugin\ProviderProxy;
use Drupal\ai\Service\HostnameFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests optional input validation declarations through the generic proxy.
 */
#[Group('ai')]
class ProviderProxyInputValidationTest extends TestCase {

  /**
   * Rejections, bad declarations and wrong input types stop pre-generation.
   */
  #[DataProvider('invalidDeclarations')]
  public function testInvalidDeclaration(string $operation, string $exception): void {
    $abstract = new \ReflectionClass(ValidationFixtureProvider::class);
    $methods = array_map(static fn (\ReflectionMethod $method) => $method->getName(), $abstract->getMethods(\ReflectionMethod::IS_ABSTRACT));
    $provider = $this->getMockBuilder(ValidationFixtureProvider::class)
      ->disableOriginalConstructor()
      ->onlyMethods([...$methods, 'normalizeConfiguration', 'getPluginId'])
      ->getMock();
    $provider->method('normalizeConfiguration')->willReturn([]);
    $provider->method('getPluginId')->willReturn('fixture');
    $provider->method('validateRejectedValidationInput')->willThrowException(new AiBadRequestException('Rejected.'));
    $provider->expects($this->never())->method($operation);
    $dispatcher = new EventDispatcher();
    $events = [];
    foreach ([AiExceptionEvent::class, PreGenerateResponseEvent::EVENT_NAME, PostGenerateResponseEvent::EVENT_NAME] as $name) {
      $dispatcher->addListener($name, static function ($event) use (&$events): void {
        $events[] = $event;
      });
    }
    $uuid = $this->createStub(UuidInterface::class);
    $uuid->method('generate')->willReturn('thread');
    $proxy = new ProviderProxy($provider, $dispatcher, $this->createStub(LoggerChannelFactoryInterface::class), $uuid, $this->createStub(CacheBackendInterface::class), $this->createStub(HostnameFilter::class));
    try {
      $proxy->$operation('wrong type', 'model');
      $this->fail('Invalid operation validation must fail.');
    }
    catch (AiBadRequestException | AiSetupFailureException $e) {
      $this->assertInstanceOf($exception, $e);
      $this->assertCount(1, $events);
      $this->assertSame($e, $events[0]->getException());
    }
  }

  /**
   * Supplies operations whose validate{Operation}Input fails.
   */
  public static function invalidDeclarations(): array {
    return [
      ['malformedValidation', AiSetupFailureException::class],
      ['typedValidation', AiBadRequestException::class],
      ['rejectedValidation', AiBadRequestException::class],
    ];
  }

}

/**
 * Declares a validator with an invalid return type.
 */
#[OperationType(id: 'malformed_validation', label: new TranslatableMarkup('Malformed'))]
interface MalformedValidationInterface extends OperationTypeInterface {

  /**
   * Trigger that must not be reached.
   */
  public function malformedValidation(mixed $input, string $model_id): void;

  /**
   * Invalid declaration: validators must return void.
   */
  public function validateMalformedValidationInput(mixed $input, string $model_id): string;

}

/**
 * Declares a valid validator for a typed input.
 */
#[OperationType(id: 'typed_validation', label: new TranslatableMarkup('Typed'))]
interface TypedValidationInterface extends OperationTypeInterface {

  /**
   * Trigger that must not be reached.
   */
  public function typedValidation(mixed $input, string $model_id): void;

  /**
   * Validates the typed input without inference.
   */
  public function validateTypedValidationInput(ChatInput $input, string $model_id): void;

}

/**
 * Declares a validator that rejects the input.
 */
#[OperationType(id: 'rejected_validation', label: new TranslatableMarkup('Rejected'))]
interface RejectedValidationInterface extends OperationTypeInterface {

  /**
   * Trigger that must not be reached.
   */
  public function rejectedValidation(mixed $input, string $model_id): void;

  /**
   * Rejects every input.
   */
  public function validateRejectedValidationInput(mixed $input, string $model_id): void;

}

/**
 * Provides operation interfaces for the proxy's runtime reflection.
 */
abstract class ValidationFixtureProvider extends AiProviderClientBase implements MalformedValidationInterface, TypedValidationInterface, RejectedValidationInterface {}
