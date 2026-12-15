<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_ui_components\Form\Trait\ExposedFilterFormTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filter form for the node type admin list.
 *
 * @internal
 */
class NodeTypeFilterForm extends FormBase {

  use ExposedFilterFormTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flowdrop_node_type_filter_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $request = $this->getRequest();

    $categories = $this->entityTypeManager
      ->getStorage('flowdrop_node_category')
      ->loadMultiple();
    $categoryOptions = ['' => $this->t('- Any category -')];
    foreach ($categories as $category) {
      $categoryOptions[$category->id()] = $category->label();
    }
    asort($categoryOptions);

    return $this->buildExposedFilterForm($form, [
      'search' => [
        '#type' => 'textfield',
        '#title' => $this->t('Name'),
        '#size' => 24,
        '#default_value' => $request->query->get('search', ''),
        '#attributes' => ['placeholder' => $this->t('Label, ID or description…')],
      ],
      'category' => [
        '#type' => 'select',
        '#title' => $this->t('Category'),
        '#options' => $categoryOptions,
        '#default_value' => $request->query->get('category', ''),
      ],
      'status' => [
        '#type' => 'select',
        '#title' => $this->t('Status'),
        '#options' => [
          '' => $this->t('- Any status -'),
          'enabled' => $this->t('Enabled'),
          'disabled' => $this->t('Disabled'),
        ],
        '#default_value' => $request->query->get('status', ''),
      ],
    ], Url::fromRoute('entity.flowdrop_node_type.collection'));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

}
