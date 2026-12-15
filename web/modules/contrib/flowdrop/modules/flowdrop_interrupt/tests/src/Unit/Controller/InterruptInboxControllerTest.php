<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Unit\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\flowdrop_interrupt\Controller\InterruptInboxController;
use Drupal\flowdrop_interrupt\Form\InterruptFilterForm;
use Drupal\flowdrop_interrupt\Form\InterruptInboxForm;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests InterruptInboxController's page() assembly.
 *
 * No specification-registry rule names this controller specifically — a grep
 * of `docs/development/specification-registry.md` for the controller name
 * turns up nothing. The controller is a thin two-form stack (per its own
 * docblock, "the heavy lifting... lives in those forms"), so this file only
 * pins that stack: both forms are built and keyed as documented, and the
 * page is never cached (interrupts arrive continuously).
 *
 * The ownership/ "unassigned gate" visibility rules the underlying forms
 * apply are pinned separately by the Kernel test
 * `InterruptInboxUnassignedGateVisibilityTest` — irrelevant here since this
 * controller never inspects a row, only stacks the two form render arrays.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(InterruptInboxController::class)]
class InterruptInboxControllerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked form builder.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<FormBuilderInterface>
   */
  private $formBuilder;

  /**
   * The controller under test.
   */
  private InterruptInboxController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->formBuilder = $this->prophesize(FormBuilderInterface::class);

    // ControllerBase::formBuilder() lazily pulls the 'form_builder' service
    // from the global container (it is not constructor-injected).
    $container = new ContainerBuilder();
    $container->set('form_builder', $this->formBuilder->reveal());
    \Drupal::setContainer($container);

    $this->controller = new InterruptInboxController();
  }

  /**
   * The page stacks the filter form above the inbox form, uncached.
   */
  public function testPageStacksFilterAndInboxForms(): void {
    $filterBuild = ['#type' => 'form', '#id' => 'filter-form'];
    $inboxBuild = ['#type' => 'form', '#id' => 'inbox-form'];
    $this->formBuilder->getForm(InterruptFilterForm::class)->willReturn($filterBuild);
    $this->formBuilder->getForm(InterruptInboxForm::class)->willReturn($inboxBuild);

    $build = $this->controller->page();

    $this->assertSame(['filter', 'inbox', '#cache'], array_keys($build));
    $this->assertSame($filterBuild, $build['filter']);
    $this->assertSame($inboxBuild, $build['inbox']);
    $this->assertSame(['max-age' => 0], $build['#cache']);
  }

}
