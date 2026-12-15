<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Service;

use Drupal\ai\Enum\AiModelCapability;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use PHPUnit\Framework\TestCase;

/**
 * Tests operation-type resolution in AiModelService.
 *
 * The AI provider plugin manager is a final class with no interface, so it
 * cannot be doubled. Instead a test subclass overrides the thin seams the
 * service uses, which keeps the real merge/filter/resolution logic under test.
 *
 * @coversDefaultClass \Drupal\flowdrop_ai_provider\Service\AiModelService
 * @group flowdrop_ai_provider
 */
class AiModelServiceTest extends TestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The pseudo operation type labels are TranslatableMarkup; casting them to
    // string needs a string_translation service in the container.
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(fn($string) => $string->getUntranslatedString());
    $container = new ContainerBuilder();
    $container->set('string_translation', $translation);
    \Drupal::setContainer($container);
  }

  /**
   * Builds a service with the given provider-side fixtures.
   *
   * @param array $real_types
   *   Real operation type definitions (as the provider manager would return).
   * @param array $defaults
   *   Map of operation type id => default model id.
   * @param array $available
   *   Map of "operationType" => list of model ids available for it.
   * @param array $models
   *   Map of model id => resolved model config.
   *
   * @return \Drupal\flowdrop_ai_provider\Service\AiModelService
   *   The configured test double.
   */
  protected function makeService(array $real_types = [], array $defaults = [], array $available = [], array $models = []): AiModelService {
    return new class($real_types, $defaults, $available, $models) extends AiModelService {

      public function __construct(
        protected array $realTypes,
        protected array $defaults,
        protected array $available,
        protected array $models,
      ) {
        // Intentionally skip the parent constructor: this double overrides
        // every method that would touch the injected services.
      }

      /**
       * {@inheritdoc}
       */
      protected function getProviderOperationTypes(): array {
        return $this->realTypes;
      }

      /**
       * {@inheritdoc}
       */
      public function getDefaultModelForOperationType(string $operation_type): ?string {
        return $this->defaults[$operation_type] ?? NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function getAvailableModels(string $operation_type = 'chat', array $capabilities = []): array {
        $ids = $this->available[$operation_type] ?? [];
        return array_combine($ids, array_map(fn($id) => ['id' => $id], $ids));
      }

      /**
       * {@inheritdoc}
       */
      public function getModel(string $model_id, string $operation_type = ''): ?array {
        return $this->models[$model_id] ?? NULL;
      }

    };
  }

  /**
   * Tests the chat-scoped option list drops non-chat types and adds tiers.
   *
   * @covers ::getOperationTypeOptions
   */
  public function testGetOperationTypeOptionsScopedToChat(): void {
    $service = $this->makeService([
      'chat' => ['id' => 'chat', 'label' => 'Chat', 'actual_type' => 'chat', 'filter' => []],
      'embeddings' => ['id' => 'embeddings', 'label' => 'Embeddings', 'actual_type' => 'embeddings', 'filter' => []],
    ]);

    $values = array_column($service->getOperationTypeOptions('chat'), 'value');

    // Real chat type kept; the capability tier (a pseudo type) is surfaced.
    $this->assertContains('chat', $values);
    $this->assertContains('chat_with_tools', $values);
    // A type the chat node cannot run must never be offered.
    $this->assertNotContains('embeddings', $values);
  }

  /**
   * Tests the unfiltered option list still includes non-chat types.
   *
   * @covers ::getOperationTypeOptions
   */
  public function testGetOperationTypeOptionsUnfiltered(): void {
    $service = $this->makeService([
      'embeddings' => ['id' => 'embeddings', 'label' => 'Embeddings', 'actual_type' => 'embeddings', 'filter' => []],
    ]);

    $values = array_column($service->getOperationTypeOptions(), 'value');

    $this->assertContains('embeddings', $values);
    $this->assertContains('chat_with_tools', $values);
  }

  /**
   * Tests a pseudo type resolves to its actual type plus capability filter.
   *
   * @covers ::resolveModel
   */
  public function testPseudoOperationTypeResolution(): void {
    $service = $this->makeService();

    $resolve = new \ReflectionMethod($service, 'resolveOperationType');

    $tools = $resolve->invoke($service, 'chat_with_tools');
    $this->assertSame('chat', $tools['actual_type']);
    $this->assertSame([AiModelCapability::ChatTools], $tools['capabilities']);

    // Unknown ids fall through as a real type with no capability filter.
    $unknown = $resolve->invoke($service, 'made_up');
    $this->assertSame('made_up', $unknown['actual_type']);
    $this->assertSame([], $unknown['capabilities']);
  }

  /**
   * Tests an explicit model id wins and is verified against the type.
   *
   * @covers ::resolveModel
   */
  public function testResolveModelWithExplicitModel(): void {
    $service = $this->makeService(
      ['chat' => ['id' => 'chat', 'label' => 'Chat', 'actual_type' => 'chat', 'filter' => []]],
      [],
      [],
      ['gpt-4' => ['id' => 'gpt-4', 'provider' => 'openai', 'operation_type' => 'chat']],
    );

    $config = $service->resolveModel('chat', 'gpt-4');

    $this->assertSame('gpt-4', $config['id']);
    $this->assertSame('openai', $config['provider']);
  }

  /**
   * Tests an empty model resolves the site default for the operation type.
   *
   * @covers ::resolveModel
   */
  public function testResolveModelFallsBackToDefault(): void {
    $service = $this->makeService(
      ['chat' => ['id' => 'chat', 'label' => 'Chat', 'actual_type' => 'chat', 'filter' => []]],
      ['chat' => 'claude-3'],
      [],
      ['claude-3' => ['id' => 'claude-3', 'provider' => 'anthropic', 'operation_type' => 'chat']],
    );

    $config = $service->resolveModel('chat', '');

    $this->assertSame('claude-3', $config['id']);
  }

  /**
   * Tests a pseudo type with no default resolves via the capability list.
   *
   * @covers ::resolveModel
   */
  public function testResolveModelPseudoFallsBackToCapableModel(): void {
    // No default for chat_with_tools or its actual type 'chat'; the first model
    // available for the actual type + capability filter is used.
    $service = $this->makeService(
      ['chat' => ['id' => 'chat', 'label' => 'Chat', 'actual_type' => 'chat', 'filter' => []]],
      [],
      ['chat' => ['gpt-4-tools']],
      ['gpt-4-tools' => ['id' => 'gpt-4-tools', 'provider' => 'openai', 'operation_type' => 'chat']],
    );

    $config = $service->resolveModel('chat_with_tools', '');

    $this->assertSame('gpt-4-tools', $config['id']);
  }

  /**
   * Tests resolveModel returns NULL when nothing can be resolved.
   *
   * @covers ::resolveModel
   */
  public function testResolveModelReturnsNullWhenUnresolvable(): void {
    $service = $this->makeService(
      ['chat' => ['id' => 'chat', 'label' => 'Chat', 'actual_type' => 'chat', 'filter' => []]],
    );

    $this->assertNull($service->resolveModel('chat', ''));
  }

}
