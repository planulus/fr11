<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Unit\PluginBaseClasses;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;
use Drupal\ai_automators\Plugin\AiAutomatorType\VectorSearchEntityReference;
use Drupal\ai_automators\Plugin\AiAutomatorType\VectorSearchText;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the vector search automators tag their embeddings as search queries.
 *
 * Providers such as Gemini embed a search query differently from the
 * documents it is matched against, and tell the two apart by the tags.
 *
 * @group ai_automators
 */
#[Group('ai_automators')]
class SearchQueryTagTest extends UnitTestCase {

  /**
   * Provides the vector search automators and their configuration.
   *
   * @return array
   *   Test cases: the automator class and its configuration.
   */
  public static function automatorProvider(): array {
    return [
      'entity reference' => [VectorSearchEntityReference::class, []],
      'text' => [VectorSearchText::class, ['output_field' => 'content']],
    ];
  }

  /**
   * Tests the search text is embedded with the search_query tag.
   *
   * @param class-string $class
   *   The automator class.
   * @param array $config
   *   The automator configuration needed by the class.
   */
  #[DataProvider('automatorProvider')]
  public function testSearchTextIsTaggedAsQuery(string $class, array $config): void {
    $provider = new class() {

      /**
       * The tags of the last embeddings request.
       *
       * @var string[]
       */
      public array $tags = [];

      /**
       * Records the tags and returns a vector.
       */
      public function embeddings(EmbeddingsInput $input, string $model_id, array $tags = []): EmbeddingsOutput {
        $this->tags = $tags;
        return new EmbeddingsOutput([0.6, 0.8], [], []);
      }

    };

    $automator = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    // The automator logs and swallows any exception, so fail on a log instead.
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->never())->method('error');
    $this->setProperty($automator, 'logger', $logger);
    $this->setProperty($automator, 'entityTypeManager', $this->entityTypeManager());
    $this->setProperty($automator, 'aiProviderManager', new class($provider) {

      public function __construct(private object $provider) {}

      /**
       * Returns the embeddings provider.
       */
      public function createInstance(string $provider_id): object {
        return $this->provider;
      }

    });
    $this->setProperty($automator, 'vdbProviderManager', new class() {

      /**
       * Returns a vector database that finds nothing.
       */
      public function createInstance(string $database): object {
        return new class() {

          /**
           * Returns no matches.
           */
          public function vectorSearch(mixed ...$params): array {
            return [];
          }

        };
      }

    });

    $process = new \ReflectionMethod($automator, 'process');
    $process->invoke($automator, 'red shoes', $this->createStub(ContentEntityInterface::class), 'field_related', ['search_index' => 'content'] + $config);

    $this->assertSame(['ai_automator', 'search_query'], $provider->tags);
  }

  /**
   * Builds an entity type manager that loads an enabled search index.
   */
  private function entityTypeManager(): EntityTypeManagerInterface {
    $server = $this->createStub(ServerInterface::class);
    $server->method('getBackendConfig')->willReturn([
      'database' => 'test_vdb',
      'database_settings' => ['database_name' => 'db', 'collection' => 'collection'],
      'embeddings_engine' => 'test_provider__test_model',
    ]);
    $index = $this->createStub(IndexInterface::class);
    $index->method('status')->willReturn(TRUE);
    $index->method('getServerInstance')->willReturn($server);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn($index);
    $entity_type_manager = $this->createStub(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($storage);
    return $entity_type_manager;
  }

  /**
   * Sets a protected property on the automator.
   */
  private function setProperty(object $automator, string $name, object $value): void {
    (new \ReflectionProperty($automator, $name))->setValue($automator, $value);
  }

}
