<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_category\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flowdrop_node_category\Entity\FlowDropNodeCategory;
use Drupal\flowdrop_node_category\FlowDropNodeCategoryInterface;

/**
 * FlowDrop Node Category form.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropNodeCategoryForm extends EntityForm {

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form render array.
   */
  public function form(array $form, FormStateInterface $form_state): array {

    /** @var array<string, mixed> $form */
    $form = parent::form($form, $form_state);
    if (!$this->entity instanceof FlowDropNodeCategoryInterface) {
      return $form;
    }

    // Check if icon picker is enabled in FlowDrop settings.
    // Uses the configFactory() method inherited from FormBase.
    $iconPickerEnabled = (bool) $this->configFactory()
      ->get("flowdrop.settings")
      ->get("ui.icon_picker_enabled");

    // Attach icon picker library if enabled.
    if ($iconPickerEnabled) {
      $attached = is_array($form["#attached"] ?? NULL) ? $form["#attached"] : [];
      $libraries = is_array($attached["library"] ?? NULL) ? $attached["library"] : [];
      $libraries[] = "flowdrop/icon-picker-behavior";
      $attached["library"] = $libraries;
      $form["#attached"] = $attached;
    }

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#maxlength' => 255,
      '#default_value' => $this->entity->label(),
      '#required' => TRUE,
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $this->entity->id(),
      '#machine_name' => [
        'exists' => [FlowDropNodeCategory::class, 'load'],
      ],
      '#disabled' => !$this->entity->isNew(),
    ];

    $form['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#default_value' => $this->entity->status(),
    ];

    // Build icon field with optional picker enhancement.
    $iconFieldAttributes = [];
    if ($iconPickerEnabled) {
      $iconFieldAttributes["class"] = ["flowdrop-icon-field"];
    }

    $form['icon'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Icon'),
      '#default_value' => $this->entity->getIcon(),
      '#description' => $iconPickerEnabled
        ? $this->t('Use the icon picker to browse Material Design Icons, or enter an icon identifier manually (e.g., mdi:cog, mdi:account).')
        : $this->t('The icon identifier (e.g., mdi:cog, mdi:text).'),
      '#attributes' => $iconFieldAttributes,
    ];

    $form['color'] = [
      '#type' => 'color',
      '#title' => $this->t('Color'),
      '#default_value' => $this->entity->getColor(),
      '#description' => $this->t('The color for this node type.'),
    ];

    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#default_value' => $this->entity->getDescription(),
      '#description' => $this->t('A brief description of what this category does.'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $message_args = ['%label' => $this->entity->label() ?? ''];
    $this->messenger()->addStatus(
      match($result) {
        \SAVED_NEW => $this->t('Created new example %label.', $message_args),
        default => $this->t('Updated example %label.', $message_args),
      }
    );
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $result;
  }

}
