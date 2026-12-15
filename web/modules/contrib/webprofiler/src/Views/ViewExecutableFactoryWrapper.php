<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Views;

use Drupal\views\ViewEntityInterface;
use Drupal\views\ViewExecutable;
use Drupal\views\ViewExecutableFactory;

/**
 * Extends the ViewExecutableFactory to add the ability to trace the views.
 */
class ViewExecutableFactoryWrapper extends ViewExecutableFactory {

  /**
   * The list of views that have been executed.
   *
   * @var \Drupal\webprofiler\Views\TraceableViewExecutable[]
   */
  private array $views = [];

  /**
   * {@inheritdoc}
   */
  public function get(ViewEntityInterface $view): ViewExecutable {
    $view_executable = new TraceableViewExecutable($view, $this->user, $this->viewsData, $this->routeProvider, $this->displayPluginManager);
    $request = $this->requestStack->getCurrentRequest();
    \assert($request !== NULL);
    $view_executable->setRequest($request);
    $this->views[] = $view_executable;

    return $view_executable;
  }

  /**
   * Return the list of views that have been executed.
   *
   * @return \Drupal\webprofiler\Views\TraceableViewExecutable[]
   *   The list of views that have been executed.
   */
  public function getViews(): array {
    return $this->views;
  }

}
