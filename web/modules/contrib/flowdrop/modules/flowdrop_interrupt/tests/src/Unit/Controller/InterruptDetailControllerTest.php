<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Unit\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_interrupt\Controller\InterruptDetailController;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Form\CancelInterruptForm;
use Drupal\flowdrop_interrupt\Form\ResolveInterruptForm;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests InterruptDetailController's respond/cancel pages and access gates.
 *
 * No specification-registry rule names this controller specifically — a grep
 * of `docs/development/specification-registry.md` for
 * "InterruptDetailController"/"resolve page"/"cancel page" turns up nothing.
 * The behaviour pinned here (the not-found/no-longer-pending/pending
 * branches, and that access() delegates to the entity's own `access()` with
 * a forced max-age-0 cache) is otherwise completely unowned by the registry.
 *
 * The ownership rules the access() delegation ultimately rests on (own vs.
 * any, admin bypass) are pinned at the entity layer by
 * `InterruptAccessControlTest` (Kernel) — this file only asserts the
 * controller wires the right operation string and account through, and
 * forces cache max-age 0 on both the found and not-found legs.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(InterruptDetailController::class)]
class InterruptDetailControllerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked interrupt manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<InterruptManagerInterface>
   */
  private $manager;

  /**
   * The mocked form builder.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<FormBuilderInterface>
   */
  private $formBuilder;

  /**
   * The controller under test.
   */
  private InterruptDetailController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->manager = $this->prophesize(InterruptManagerInterface::class);
    $this->formBuilder = $this->prophesize(FormBuilderInterface::class);

    // ControllerBase::formBuilder() lazily pulls the 'form_builder' service
    // from the global container (it is not constructor-injected), mirroring
    // the pattern already used by TriggerConfigApiControllerTest et al.
    $container = new ContainerBuilder();
    $container->set('form_builder', $this->formBuilder->reveal());
    \Drupal::setContainer($container);

    $this->controller = new InterruptDetailController($this->manager->reveal());
    $this->controller->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Builds an interrupt double reporting the given pending state.
   *
   * @param bool $pending
   *   Whether isPending() should report TRUE.
   *
   * @return \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface
   *   The revealed double.
   */
  private function interrupt(bool $pending): FlowDropInterruptInterface {
    $interrupt = $this->prophesize(FlowDropInterruptInterface::class);
    $interrupt->isPending()->willReturn($pending);
    return $interrupt->reveal();
  }

  // -------------------------------------------------------------------
  // page().
  // -------------------------------------------------------------------

  /**
   * An unknown interrupt id raises the documented 404 on the respond page.
   */
  public function testPageUnknownIdThrows404(): void {
    $this->manager->getInterrupt('missing')->willReturn(NULL);

    $this->expectException(NotFoundHttpException::class);
    $this->controller->page('missing');
  }

  /**
   * A no-longer-pending interrupt renders the documented notice, cache 0.
   */
  public function testPageNoLongerPendingRendersNotice(): void {
    $this->manager->getInterrupt('resolved-1')->willReturn($this->interrupt(FALSE));

    $build = $this->controller->page('resolved-1');

    $this->assertArrayHasKey('#markup', $build);
    $this->assertIsString($build['#markup']);
    $this->assertStringContainsString('no longer pending', $build['#markup']);
    $this->assertSame(['max-age' => 0], $build['#cache']);
  }

  /**
   * A pending interrupt returns the resolve form build array as-is.
   */
  public function testPagePendingReturnsResolveForm(): void {
    $this->manager->getInterrupt('pending-1')->willReturn($this->interrupt(TRUE));
    $formBuild = ['#type' => 'form', '#id' => 'resolve-form'];
    $this->formBuilder->getForm(ResolveInterruptForm::class, 'pending-1')->willReturn($formBuild);

    $build = $this->controller->page('pending-1');

    $this->assertSame($formBuild, $build);
  }

  // -------------------------------------------------------------------
  // access().
  // -------------------------------------------------------------------

  /**
   * A missing interrupt is forbidden with cache max-age forced to 0.
   */
  public function testAccessUnknownIdIsForbidden(): void {
    $this->manager->getInterrupt('missing')->willReturn(NULL);
    $account = $this->prophesize(AccountInterface::class)->reveal();

    $result = $this->controller->access('missing', $account);

    $this->assertFalse($result->isAllowed());
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertSame(0, $result->getCacheMaxAge());
  }

  /**
   * A found interrupt delegates to its own access('resolve', ...).
   */
  public function testAccessDelegatesToEntityResolveOperation(): void {
    $account = $this->prophesize(AccountInterface::class)->reveal();
    $interrupt = $this->prophesize(FlowDropInterruptInterface::class);
    $interrupt->access('resolve', $account, TRUE)->willReturn(AccessResult::allowed());
    $this->manager->getInterrupt('int-1')->willReturn($interrupt->reveal());

    $result = $this->controller->access('int-1', $account);

    $this->assertTrue($result->isAllowed());
    // The controller forces max-age 0 regardless of what the entity handler
    // returned, since interrupt state changes outside the request cycle.
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertSame(0, $result->getCacheMaxAge());
  }

  /**
   * A denied entity access result is surfaced, still with cache max-age 0.
   */
  public function testAccessSurfacesEntityDenial(): void {
    $account = $this->prophesize(AccountInterface::class)->reveal();
    $interrupt = $this->prophesize(FlowDropInterruptInterface::class);
    $interrupt->access('resolve', $account, TRUE)->willReturn(AccessResult::forbidden('nope'));
    $this->manager->getInterrupt('int-2')->willReturn($interrupt->reveal());

    $result = $this->controller->access('int-2', $account);

    $this->assertFalse($result->isAllowed());
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertSame(0, $result->getCacheMaxAge());
  }

  // -------------------------------------------------------------------
  // cancelPage().
  // -------------------------------------------------------------------

  /**
   * An unknown interrupt id raises the documented 404 on the cancel page.
   */
  public function testCancelPageUnknownIdThrows404(): void {
    $this->manager->getInterrupt('missing')->willReturn(NULL);

    $this->expectException(NotFoundHttpException::class);
    $this->controller->cancelPage('missing');
  }

  /**
   * A no-longer-pending interrupt renders the documented notice on cancel.
   */
  public function testCancelPageNoLongerPendingRendersNotice(): void {
    $this->manager->getInterrupt('resolved-1')->willReturn($this->interrupt(FALSE));

    $build = $this->controller->cancelPage('resolved-1');

    $this->assertArrayHasKey('#markup', $build);
    $this->assertIsString($build['#markup']);
    $this->assertStringContainsString('no longer pending', $build['#markup']);
    $this->assertSame(['max-age' => 0], $build['#cache']);
  }

  /**
   * A pending interrupt returns the cancel confirmation form build array.
   */
  public function testCancelPagePendingReturnsCancelForm(): void {
    $this->manager->getInterrupt('pending-1')->willReturn($this->interrupt(TRUE));
    $formBuild = ['#type' => 'form', '#id' => 'cancel-form'];
    $this->formBuilder->getForm(CancelInterruptForm::class, 'pending-1')->willReturn($formBuild);

    $build = $this->controller->cancelPage('pending-1');

    $this->assertSame($formBuild, $build);
  }

  // -------------------------------------------------------------------
  // cancelAccess().
  // -------------------------------------------------------------------

  /**
   * A missing interrupt is forbidden with cache max-age forced to 0.
   */
  public function testCancelAccessUnknownIdIsForbidden(): void {
    $this->manager->getInterrupt('missing')->willReturn(NULL);
    $account = $this->prophesize(AccountInterface::class)->reveal();

    $result = $this->controller->cancelAccess('missing', $account);

    $this->assertFalse($result->isAllowed());
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertSame(0, $result->getCacheMaxAge());
  }

  /**
   * A found interrupt delegates to its own access('cancel', ...).
   */
  public function testCancelAccessDelegatesToEntityCancelOperation(): void {
    $account = $this->prophesize(AccountInterface::class)->reveal();
    $interrupt = $this->prophesize(FlowDropInterruptInterface::class);
    $interrupt->access('cancel', $account, TRUE)->willReturn(AccessResult::allowed());
    $this->manager->getInterrupt('int-1')->willReturn($interrupt->reveal());

    $result = $this->controller->cancelAccess('int-1', $account);

    $this->assertTrue($result->isAllowed());
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertSame(0, $result->getCacheMaxAge());
  }

}
