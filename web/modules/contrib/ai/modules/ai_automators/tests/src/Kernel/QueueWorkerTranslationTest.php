<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\ai_automators\AiAutomatorRuleRunner;
use Drupal\ai_automators\Entity\AiAutomator;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that queued automators run on the translation that was saved.
 *
 * @see https://www.drupal.org/project/ai/issues/3575268
 *
 * @group ai_automators
 */
#[Group('ai_automators')]
#[RunTestsInSeparateProcesses]
class QueueWorkerTranslationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'node',
    'text',
    'token',
    'filter',
    'options',
    'language',
    'ai',
    'ai_automators',
  ];

  /**
   * The langcodes the fake rule runner was called with.
   *
   * @var string[]
   */
  protected array $processedLangcodes = [];

  /**
   * The English node, with a French translation.
   */
  protected NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'field', 'node', 'filter', 'language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_summary',
      'entity_type' => 'node',
      'type' => 'string_long',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_summary',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Summary',
      'translatable' => TRUE,
    ])->save();
    AiAutomator::create([
      'id' => 'node.article.field_summary.default',
      'label' => 'Summary',
      'rule' => 'llm_simple_string_long',
      'input_mode' => 'base',
      'weight' => 100,
      'worker_type' => 'queue',
      'entity_type' => 'node',
      'bundle' => 'article',
      'field_name' => 'field_summary',
      'edit_mode' => FALSE,
      'base_field' => 'title',
      'prompt' => '{{ context }}',
      'token' => '',
      'plugin_config' => [
        'automator_enabled' => 1,
        'automator_rule' => 'llm_simple_string_long',
        'automator_mode' => 'base',
        'automator_base_field' => 'title',
        'automator_prompt' => '{{ context }}',
        'automator_edit_mode' => 0,
        'automator_weight' => '100',
        'automator_worker_type' => 'queue',
      ],
    ])->save();
    // The queue worker sets the status field, which the field UI adds.
    $this->container->get('ai_automator.status_field')->modifyStatusField('node', 'article');

    // A rule runner that records the translation it gets and fills the field.
    $runner = $this->createStub(AiAutomatorRuleRunner::class);
    $runner->method('generateResponse')->willReturnCallback(function (ContentEntityInterface $entity) {
      $langcode = $entity->language()->getId();
      $this->processedLangcodes[] = $langcode;
      $entity->set('field_summary', 'Summary in ' . $langcode);
      return $entity;
    });
    $this->container->set('ai_automator.rule_runner', $runner);

    $this->node = Node::create(['type' => 'article', 'title' => 'English', 'langcode' => 'en']);
    $this->node->save();
    $this->node->addTranslation('fr', ['title' => 'Français'])->save();
    // Start every test with an empty queue and nothing processed.
    \Drupal::queue('ai_automator_field_modifier')->deleteQueue();
    $this->processedLangcodes = [];
  }

  /**
   * A queued French translation is processed in French.
   */
  public function testQueuedTranslationIsProcessed(): void {
    $this->queueTranslation('fr');
    $this->runQueue();

    $this->assertSame(['fr'], $this->processedLangcodes);
    $node = Node::load($this->node->id());
    $this->assertSame('Summary in fr', $node->getTranslation('fr')->get('field_summary')->value);
    $this->assertNull($node->get('field_summary')->value, 'The original is left alone.');
  }

  /**
   * The original and its translation are queued as separate items.
   */
  public function testTranslationIsNotSkippedAsDuplicate(): void {
    $this->queueTranslation('en');
    $this->queueTranslation('fr');
    // Saving the same translation again is still a duplicate.
    $this->queueTranslation('fr');

    $this->assertSame(2, \Drupal::queue('ai_automator_field_modifier')->numberOfItems());
    $this->runQueue();
    $this->assertSame(['en', 'fr'], $this->processedLangcodes);
  }

  /**
   * Items queued before the langcode was stored use the original language.
   */
  public function testItemWithoutLangcodeUsesOriginal(): void {
    $data = $this->queueItemData('fr');
    unset($data['langcode']);
    \Drupal::queue('ai_automator_field_modifier')->createItem($data);
    $this->runQueue();

    $this->assertSame(['en'], $this->processedLangcodes);
  }

  /**
   * A translation removed while queued is skipped instead of failing.
   */
  public function testRemovedTranslationIsSkipped(): void {
    $this->queueTranslation('fr');
    $node = Node::load($this->node->id());
    $node->removeTranslation('fr');
    // Saving the node queues the original again, which is fine.
    $node->save();
    $this->runQueue();

    $this->assertNotContains('fr', $this->processedLangcodes);
  }

  /**
   * An entity deleted while queued is skipped instead of failing.
   */
  public function testDeletedEntityIsSkipped(): void {
    $this->queueTranslation('fr');
    Node::load($this->node->id())->delete();
    $this->runQueue();

    $this->assertSame([], $this->processedLangcodes);
  }

  /**
   * Queues the automator for a translation, as saving it does.
   *
   * @param string $langcode
   *   The langcode of the translation.
   */
  protected function queueTranslation(string $langcode): void {
    $translation = Node::load($this->node->id())->getTranslation($langcode);
    $this->container->get('plugin.manager.ai_processor')
      ->createInstance('queue')
      ->modify($translation, $translation->getFieldDefinition('field_summary'), $this->automatorConfig());
  }

  /**
   * Builds queue item data like QueueWorkerProcessor::modify() does.
   *
   * @param string $langcode
   *   The langcode of the translation.
   *
   * @return array
   *   The queue item data.
   */
  protected function queueItemData(string $langcode): array {
    $this->queueTranslation($langcode);
    $queue = \Drupal::queue('ai_automator_field_modifier');
    $item = $queue->claimItem();
    $queue->deleteItem($item);
    return $item->data;
  }

  /**
   * Runs all items in the automator queue.
   */
  protected function runQueue(): void {
    $queue = \Drupal::queue('ai_automator_field_modifier');
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('ai_automator_field_modifier');
    while ($item = $queue->claimItem()) {
      $worker->processItem($item->data);
      $queue->deleteItem($item);
    }
  }

  /**
   * Returns the automator configuration for the summary field.
   *
   * @return array
   *   The automator configuration.
   */
  protected function automatorConfig(): array {
    return [
      'field_name' => 'field_summary',
      'rule' => 'llm_simple_string_long',
      'mode' => 'base',
      'base_field' => 'title',
      'worker_type' => 'queue',
    ];
  }

}
