<?php

namespace Drupal\Tests\eca_content\Unit;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Tests\UnitTestCase;
use Drupal\eca_content\Plugin\EntityReferenceSelection\EventBasedSelection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Tests the configuration form of the ECA entity reference selection handler.
 */
#[Group('eca')]
#[Group('eca_content')]
class EventBasedSelectionTest extends UnitTestCase {

  /**
   * Tests the form inside an entity form whose entity is not a field.
   *
   * This is the case of e.g. the queue form of the Entity Queue module.
   */
  public function testEntityFormWithoutFieldDefinition(): void {
    $entity_form = $this->createStub(EntityFormInterface::class);
    $entity_form->method('getEntity')
      ->willReturn($this->createStub(ConfigEntityInterface::class));

    $form = $this->buildConfigurationForm($entity_form);

    $this->assertArrayNotHasKey('field_name', $form);
    $this->assertArrayNotHasKey('help', $form);
    $this->assertWarning($form);
  }

  /**
   * Tests the form inside the entity form of a field config entity.
   */
  public function testFieldConfigEntityForm(): void {
    $field = $this->createStub(FieldConfigInterface::class);
    $field->method('getName')->willReturn('field_eca_reference');
    $entity_form = $this->createStub(EntityFormInterface::class);
    $entity_form->method('getEntity')->willReturn($field);

    $form = $this->buildConfigurationForm($entity_form);

    $this->assertSame('hidden', $form['field_name']['#type']);
    $this->assertSame('field_eca_reference', $form['field_name']['#value']);
    $this->assertSame('You can react upon this within ECA using the event <em>"Entity reference field selection"</em> and define which entities may be referenced from there.', (string) $form['help']['#markup']);
    $this->assertArrayNotHasKey('warning', $form);
  }

  /**
   * Tests the form inside a form that is not an entity form.
   *
   * This is the case of e.g. the handler form of Views.
   */
  public function testNonEntityForm(): void {
    $form = $this->buildConfigurationForm($this->createStub(FormInterface::class));

    $this->assertArrayNotHasKey('field_name', $form);
    $this->assertArrayNotHasKey('help', $form);
    $this->assertWarning($form);
  }

  /**
   * Builds the configuration form of the selection handler.
   *
   * @param \Drupal\Core\Form\FormInterface $form_object
   *   The form object that embeds the selection handler settings.
   *
   * @return array
   *   The built configuration form.
   */
  protected function buildConfigurationForm(FormInterface $form_object): array {
    $selection = new EventBasedSelection(
      [],
      'eca',
      [],
      $this->createStub(EventDispatcherInterface::class),
      $this->createStub(EntityRepositoryInterface::class),
    );
    $selection->setStringTranslation($this->getStringTranslationStub());
    $form_state = (new FormState())->setFormObject($form_object);
    return $selection->buildConfigurationForm([], $form_state);
  }

  /**
   * Asserts that the form warns that no entity will be referenceable.
   *
   * @param array $form
   *   The built configuration form.
   */
  protected function assertWarning(array $form): void {
    $this->assertArrayHasKey('warning', $form);
    $this->assertContains('messages--warning', $form['warning']['#attributes']['class']);
    $this->assertSame('This reference method only works for entity reference fields. In this context, no ECA model can react to the <em>"Entity reference field selection"</em> event, so no entities will be referenceable.', (string) $form['warning']['message']['#markup']);
  }

}
