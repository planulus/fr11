<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies the config schema shipped for the interceptor actions.
 *
 * All interceptor actions declare schema (config/schema). They are ECA-native
 * actions (Drupal\eca\Plugin\Action\ActionInterface), so ECA does not inject a
 * "replace_tokens" key — the declared keys are the full set.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class ActionConfigSchemaTest extends InterceptorKernelTestBase {

  /**
   * Each action's stored config keys are fully covered by its schema.
   */
  public function testActionConfigSchema(): void {
    $typed = \Drupal::service('config.typed');

    $cases = [
      'ai_eca_interceptor_failover_chat_output' => ['text', 'role'],
      'ai_eca_interceptor_rewrite_exception_message' => ['message'],
      'ai_eca_interceptor_failover_to_provider' => ['provider_id', 'model_id'],
      'ai_eca_interceptor_attach_guardrail_set' => ['guardrail_set_id'],
      'ai_eca_interceptor_block_request' => ['mode', 'message'],
      'ai_eca_interceptor_block_response' => ['mode', 'message'],
      'ai_eca_interceptor_chat_append_message' => ['role', 'text'],
      'ai_eca_interceptor_chat_replace_message_text' => ['index', 'text'],
      'ai_eca_interceptor_chat_set_streamed' => ['streamed'],
      'ai_eca_interceptor_chat_set_system_prompt' => ['prompt'],
      'ai_eca_interceptor_count_tokens' => ['text', 'model', 'token_name'],
      'ai_eca_interceptor_force_chat_output' => ['text', 'role'],
      'ai_eca_interceptor_replace_chat_output' => ['text', 'role'],
      'ai_eca_interceptor_reroute' => ['provider_id', 'model_id'],
      'ai_eca_interceptor_set_config' => ['key', 'value', 'cast'],
      'ai_eca_interceptor_set_metadata' => ['key', 'value'],
      'ai_eca_interceptor_set_response_text' => ['text'],
      'ai_eca_interceptor_set_tag' => ['tag'],
      'ai_eca_interceptor_unset_config' => ['key'],
    ];

    foreach ($cases as $action_id => $expected_keys) {
      $name = 'action.configuration.' . $action_id;
      $definition = $typed->getDefinition($name);

      // A missing schema falls back to the "undefined" type, which has no
      // mapping. A populated mapping proves the schema was discovered.
      $mapping = $definition['mapping'] ?? [];
      $this->assertNotEmpty($mapping, "$name did not resolve to a mapping schema (schema not discovered?).");
      foreach ($expected_keys as $key) {
        $this->assertArrayHasKey($key, $mapping, "$name schema is missing the '$key' key.");
      }

      // Every key the action actually stores must have a schema entry, so a
      // saved ECA model would not trip strict config schema validation.
      $stored = $this->actionManager->createInstance($action_id, [])->getConfiguration();
      foreach (array_keys($stored) as $key) {
        $this->assertArrayHasKey($key, $mapping, "$name stores '$key' but the schema does not define it.");
      }
    }
  }

}
