<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ConfigEdit\ConfigEdit;
use Drupal\flowdrop\DTO\ConfigEdit\ExternalEditLink;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ConfigEditProviderInterface;

/**
 * Test processor that provides configEdit metadata.
 *
 * Exists to pin that NodeMetadataResolver populates metadata `configEdit`
 * only for plugins implementing ConfigEditProviderInterface, carrying exactly
 * what the plugin's getConfigEdit() returns.
 */
#[FlowDropNodeProcessor(
  id: "config_edit_probe",
  label: new TranslatableMarkup("Config Edit Probe"),
  description: "Provides configEdit metadata (test only)",
  version: "1.0.0"
)]
class ConfigEditProbe extends AbstractFlowDropNodeProcessor implements ConfigEditProviderInterface {
  /**
   * The external edit URL the probe declares.
   */
  public const EDIT_URL = '/admin/config/config-edit-probe';

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigEdit(): ConfigEdit {
    return new ConfigEdit(
      externalEditLink: new ExternalEditLink(
        url: self::EDIT_URL,
        label: "Configure Probe",
      ),
    );
  }

}
