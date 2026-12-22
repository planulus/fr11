<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Plugin;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\OperationType;
use Drupal\ai\OperationType\Chat\ChatInterface;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInterface;
use Drupal\ai\OperationType\OperationTypeInterface;
use Drupal\ai\OperationType\Summarization\SummarizationInterface;
use Drupal\ai\OperationType\TextToImage\TextToImageInterface;
use Drupal\ai\Plugin\ProviderProxy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function Symfony\Component\String\u;

/**
 * Tests which provider methods the proxy treats as operation type triggers.
 */
#[Group('ai')]
class ProviderProxyTriggerMethodsTest extends TestCase {

  /**
   * Gets the trigger methods of a class.
   */
  protected function getTriggerMethods(string $class): array {
    $proxy = (new \ReflectionClass(ProviderProxy::class))->newInstanceWithoutConstructor();
    $methods = $proxy->getOperationTypeTriggerMethods($class);
    sort($methods);
    return $methods;
  }

  /**
   * Core operation types are found, including summarize.
   */
  #[DataProvider('coreProviders')]
  public function testCoreOperationTypes(string $class, array $expected): void {
    $this->assertSame($expected, $this->getTriggerMethods($class));
  }

  /**
   * Provides provider classes and their expected trigger methods.
   */
  public static function coreProviders(): array {
    return [
      'chat' => [ChatFixtureProvider::class, ['chat']],
      'text to image' => [TextToImageFixtureProvider::class, ['textToImage']],
      'embeddings' => [EmbeddingsFixtureProvider::class, ['embeddings']],
      // The interface name does not match the method name.
      'summarize' => [SummarizeFixtureProvider::class, ['summarize']],
      'several' => [MultipleFixtureProvider::class, ['chat', 'summarize']],
    ];
  }

  /**
   * An attributed interface with a different name uses the attribute id.
   */
  public function testAttributeIdIsUsedWhenNameDoesNotMatch(): void {
    $this->assertSame(['shortName'], $this->getTriggerMethods(AttributeIdFixtureProvider::class));
  }

  /**
   * The declared method name is returned, not the camel-cased attribute id.
   */
  public function testAttributeIdReturnsDeclaredMethodName(): void {
    $this->assertSame(['something'], $this->getTriggerMethods(DeclaredCaseFixtureProvider::class));
  }

  /**
   * Every operation type interface of the module has one trigger method.
   *
   * This guards against a new interface whose name and attribute id both
   * differ from its method, which would be called without the proxy events.
   */
  #[DataProvider('attributedInterfaces')]
  public function testEveryAttributedInterfaceHasItsTriggerMethod(string $interface): void {
    $reflection = new \ReflectionClass($interface);
    $id = $reflection->getAttributes(OperationType::class)[0]->getArguments()['id'];
    $expected = u($id)->camel()->toString();
    $this->assertTrue($reflection->hasMethod($expected), sprintf('%s has no method named after its id "%s".', $interface, $id));

    $provider = $this->createStub($interface);
    $this->assertSame(
      [$reflection->getMethod($expected)->getName()],
      $this->getTriggerMethods($provider::class),
    );
  }

  /**
   * Provides every interface in src/OperationType with the attribute.
   */
  public static function attributedInterfaces(): array {
    $directory = dirname(__DIR__, 4) . '/src/OperationType';
    $interfaces = [];
    foreach (glob($directory . '/*/*Interface.php') as $file) {
      $interface = 'Drupal\\ai\\OperationType\\' . basename(dirname($file)) . '\\' . basename($file, '.php');
      if (!interface_exists($interface)) {
        continue;
      }
      $reflection = new \ReflectionClass($interface);
      if ($reflection->isSubclassOf(OperationTypeInterface::class) && $reflection->getAttributes(OperationType::class)) {
        $interfaces[$reflection->getShortName()] = [$interface];
      }
    }
    // An empty list would make the test pass without a check.
    if (count($interfaces) < 19) {
      throw new \RuntimeException(sprintf('Found %d operation type interfaces in %s, expected 19 or more.', count($interfaces), $directory));
    }
    return $interfaces;
  }

  /**
   * Interfaces without the attribute keep the name rule only.
   */
  public function testInterfaceWithoutAttributeKeepsNameRule(): void {
    $this->assertSame([], $this->getTriggerMethods(NoAttributeMismatchFixtureProvider::class));
    $this->assertSame(['plain'], $this->getTriggerMethods(NoAttributeMatchFixtureProvider::class));
  }

  /**
   * The attribute id is ignored if the interface has no such method.
   */
  public function testAttributeIdWithoutMatchingMethod(): void {
    $this->assertSame([], $this->getTriggerMethods(AttributeIdNoMethodFixtureProvider::class));
  }

  /**
   * The name rule wins over the attribute id.
   */
  public function testNameRuleIsCheckedFirst(): void {
    $this->assertSame(['named'], $this->getTriggerMethods(NameRuleFirstFixtureProvider::class));
  }

}

/**
 * Fixture provider implementing chat.
 */
abstract class ChatFixtureProvider implements ChatInterface {}

/**
 * Fixture provider implementing text to image.
 */
abstract class TextToImageFixtureProvider implements TextToImageInterface {}

/**
 * Fixture provider implementing embeddings.
 */
abstract class EmbeddingsFixtureProvider implements EmbeddingsInterface {}

/**
 * Fixture provider implementing summarize.
 */
abstract class SummarizeFixtureProvider implements SummarizationInterface {}

/**
 * Fixture provider implementing chat and summarize.
 */
abstract class MultipleFixtureProvider implements ChatInterface, SummarizationInterface {}

/**
 * Fixture interface whose name does not match its method, with the attribute.
 */
#[OperationType(id: 'short_name', label: new TranslatableMarkup('Short name'))]
interface LongerNameFixtureInterface extends OperationTypeInterface {

  /**
   * The method named after the attribute id.
   */
  public function shortName(): void;

}

/**
 * Fixture provider implementing the interface found through the attribute id.
 */
abstract class AttributeIdFixtureProvider implements LongerNameFixtureInterface {}

/**
 * Fixture interface whose method differs in case from its camel-cased id.
 */
#[OperationType(id: 'some_thing', label: new TranslatableMarkup('Some thing'))]
interface DeclaredCaseFixtureInterface extends OperationTypeInterface {

  /**
   * The method for the attribute id, declared with another case.
   */
  public function something(): void;

}

/**
 * Fixture provider implementing the interface with the other case.
 */
abstract class DeclaredCaseFixtureProvider implements DeclaredCaseFixtureInterface {}

/**
 * Fixture interface whose name does not match its method, no attribute.
 */
interface PlainThingInterface extends OperationTypeInterface {

  /**
   * A method that does not match the interface name.
   */
  public function other(): void;

}

/**
 * Fixture provider implementing an interface without the attribute.
 */
abstract class NoAttributeMismatchFixtureProvider implements PlainThingInterface {}

/**
 * Fixture interface whose name matches its method, no attribute.
 */
interface PlainInterface extends OperationTypeInterface {

  /**
   * A method that matches the interface name.
   */
  public function plain(): void;

}

/**
 * Fixture provider implementing a matching interface without the attribute.
 */
abstract class NoAttributeMatchFixtureProvider implements PlainInterface {}

/**
 * Fixture interface with an attribute id that has no matching method.
 */
#[OperationType(id: 'unrelated', label: new TranslatableMarkup('Unrelated'))]
interface NoSuchMethodFixtureInterface extends OperationTypeInterface {

  /**
   * A method that does not match the attribute id.
   */
  public function somethingElse(): void;

}

/**
 * Fixture provider implementing an interface without a method for its id.
 */
abstract class AttributeIdNoMethodFixtureProvider implements NoSuchMethodFixtureInterface {}

/**
 * Fixture interface with a method for the name rule and one for the id.
 */
#[OperationType(id: 'other_id', label: new TranslatableMarkup('Named'))]
interface NamedInterface extends OperationTypeInterface {

  /**
   * The method found by the name rule.
   */
  public function named(): void;

  /**
   * The method that the attribute id would find.
   */
  public function otherId(): void;

}

/**
 * Fixture provider implementing an interface matching both rules.
 */
abstract class NameRuleFirstFixtureProvider implements NamedInterface {}
