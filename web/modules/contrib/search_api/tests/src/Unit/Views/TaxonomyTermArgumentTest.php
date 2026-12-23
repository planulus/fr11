<?php

namespace Drupal\Tests\search_api\Unit\Views;

use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api\Plugin\views\argument\SearchApiTerm;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\TermStorageInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests whether the SearchApiTerm argument plugin works correctly.
 *
 * @group search_api
 */
#[Group('search_api')]
#[CoversMethod(SearchApiTerm::class, 'title')]
class TaxonomyTermArgumentTest extends UnitTestCase {

  use TaxonomyTestTrait;

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();

    $this->setupContainer();
  }

  /**
   * Tests that null is returned if no argument has been set for any reason.
   */
  public function testReturnsNullIfArgumentNotSet(): void {
    $plugin = $this->getSubjectUnderTest();

    $this->assertNull($plugin->title());
  }

  /**
   * Tests that the set argument is returned when no value is provided.
   */
  public function testReturnsArgumentIfSet(): void {
    $plugin = $this->getSubjectUnderTest('argument');

    $plugin->value = [];
    $this->assertEquals('argument', $plugin->title());
  }

  /**
   * Tests that the set argument is returned when non existing ids are provided.
   */
  public function testReturnsArgumentIfInvalidTermIdIsPassed(): void {
    $plugin = $this->getSubjectUnderTest('argument');

    $prophecy = $this->prophesize(Term::class);
    $prophecy->label()->willReturn('First');
    $prophecy->id()->willReturn(1);
    $term = $prophecy->reveal();

    $non_existing_term_id = $term->id() + 1;
    $this->termStorage->method('load')
      ->willReturnMap([[$non_existing_term_id, NULL]]);

    $plugin->value = [$non_existing_term_id];
    $this->assertEquals('argument', $plugin->title());
  }

  /**
   * Tests that the term label is returned if an existing id is provided.
   */
  public function testReturnsTermNameIfValidTermIdIsPassed(): void {
    $plugin = $this->getSubjectUnderTest('argument');

    $prophecy = $this->prophesize(Term::class);
    $prophecy->label()->willReturn('First');
    $prophecy->id()->willReturn(1);
    $term = $prophecy->reveal();
    $this->termStorage->method('load')
      ->willReturnMap([[$term->id(), $term]]);
    $this->entityRepository->method('getTranslationFromContext')
      ->willReturnMap([
        [$term, $term],
        [$term, NULL, [], $term],
      ]);

    $plugin->value = [$term->id()];
    $this->assertEquals($term->label(), $plugin->title());
  }

  /**
   * Tests that a comma separated list of term labels is returned.
   */
  public function testReturnsCommaSeparatedNamesIfValidTermIdsArePassed(): void {
    $plugin = $this->getSubjectUnderTest('argument');

    // Use mocks, not stubs, for repository and term storage in this test.
    $entity_repository = $this->createMock(EntityRepositoryInterface::class);
    $term_storage = $this->createMock(TermStorageInterface::class);
    $entity_type_manager = $this->createStub(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')
      ->willReturnMap([
        ['taxonomy_term', $term_storage],
      ]);
    $this->container->set('entity.repository', $entity_repository);
    $this->container->set('entity_type.manager', $entity_type_manager);

    $prophecy = $this->prophesize(Term::class);
    $prophecy->label()->willReturn('First');
    $prophecy->id()->willReturn(1);
    $term1 = $prophecy->reveal();
    $prophecy = $this->prophesize(Term::class);
    $prophecy->label()->willReturn('Second');
    $prophecy->id()->willReturn(2);
    $term2 = $prophecy->reveal();
    $term_storage->expects($this->exactly(2))
      ->method('load')
      ->willReturnMap([
        [$term1->id(), $term1],
        [$term2->id(), $term2],
      ]);
    $entity_repository->expects($this->exactly(2))
      ->method('getTranslationFromContext')
      ->willReturnMap([
        [$term1, NULL, [], $term1],
        [$term2, NULL, [], $term2],
      ]);

    $plugin->value = [$term1->id(), $term2->id()];

    $this->assertEquals("{$term1->label()}, {$term2->label()}", $plugin->title());
  }

  /**
   * Creates the plugin to test.
   *
   * @param string|null $argument
   *   The argument to set on the plugin.
   *
   * @return \Drupal\search_api\Plugin\views\argument\SearchApiTerm
   *   The subject under test.
   */
  protected function getSubjectUnderTest($argument = NULL) {
    $plugin = new SearchApiTerm([], 'search_api_term', []);
    if ($argument !== NULL) {
      $plugin->argument_validated = TRUE;
      $plugin->setArgument($argument);
    }
    return $plugin;
  }

}
