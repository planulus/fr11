<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Service\ConfirmationGate;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Pins secret redaction in the persisted gate prompt, end to end.
 *
 * A `connectable && exposed` parameter whose stored config carries a
 * `${{ secrets.* }}` reference resolves to plaintext before the gate fires
 * — the operator approves the resolved call — but the interrupt row is
 * persisted, so the prompt must show `<secret>` instead of the resolved
 * value: the WHOLE value, whether the substitution was partial (a string
 * around the reference) or nested inside an array. The consent hash keeps
 * binding to the real values — only the digest is persisted — so consents
 * for different secret values stay distinguishable.
 *
 * Covers spec-registry: RT-GATE-12 (resolved secrets never persist in the
 * gate prompt; the consent hash still binds to the real values).
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class ConfirmationGateSecretRedactionTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['key'];

  /**
   * The plaintext secret behind the `stripe` key.
   */
  private const SECRET = 'sk_live_do_not_leak';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $storage = $this->container->get('entity_type.manager')->getStorage('key');
    // Two keys with different values stand in for one key before and after
    // rotation: Key::getKeyValue() statics per key id for the request, so a
    // same-request rotation of one key would be invisible here.
    foreach (['stripe' => self::SECRET, 'stripe_rotated' => 'sk_live_rotated'] as $id => $value) {
      $storage->create([
        'id' => $id,
        'label' => $id,
        'key_type' => 'authentication',
        'key_provider' => 'config',
        'key_provider_settings' => ['key_value' => $value],
      ])->save();
    }
    $this->config('flowdrop_runtime.settings')
      ->set('secrets.allowed_keys', ['stripe', 'stripe_rotated'])
      ->save();
  }

  /**
   * A gated http_request whose config spends the secret two ways.
   *
   * `body` carries a partial substitution (a string around the reference);
   * `headers` a nested one (inside the JSON-shaped object). Both ports are
   * exposed per instance so they clear the fillable ceiling and reach the
   * prompt; `http_request` implements HasSideEffectsInterface, so the
   * unset policy derives the gate on.
   */
  private function secretWorkflow(string $id, string $keyId = 'stripe'): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('call', 'http_request', [
        'url' => 'https://api.example.test/charge',
        'method' => 'POST',
        'headers' => ['Authorization' => "Bearer \${{ secrets.$keyId }}"],
        'body' => "token=\${{ secrets.$keyId }}",
        ReservedName::PORTS => [
          'inputs' => [
            ['id' => 'headers', 'exposed' => TRUE],
            ['id' => 'body', 'exposed' => TRUE],
          ],
        ],
      ], ['name' => 'Charge card']),
    ], []);
  }

  /**
   * Loads the newest gate interrupt in storage.
   */
  private function latestGateInterrupt(): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('id', 'DESC')->execute();
    $storage->resetCache($ids);
    foreach ($storage->loadMultiple($ids) as $interrupt) {
      if ($interrupt instanceof FlowDropInterruptInterface
        && isset($interrupt->getContext()[ConfirmationGate::CONTEXT_KEY])) {
        return $interrupt;
      }
    }
    $this->fail('No gate interrupt was raised.');
  }

  /**
   * The consent hash a gate interrupt persisted.
   */
  private function consentHash(FlowDropInterruptInterface $gate): string {
    $marker = $gate->getContext()[ConfirmationGate::CONTEXT_KEY] ?? NULL;
    $this->assertIsArray($marker);
    $hash = $marker['args_hash'] ?? NULL;
    $this->assertIsString($hash);
    return $hash;
  }

  /**
   * The persisted prompt shows <secret>; the plaintext never lands anywhere.
   */
  public function testResolvedSecretsAreRedactedFromThePersistedPrompt(): void {
    $result = $this->launchAndWait($this->secretWorkflow('gate12_redacts'));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    $gate = $this->latestGateInterrupt();
    $message = $gate->getMessage();

    // Partial (body) and nested (headers) substitutions alike: the whole
    // value is <secret> in the prompt.
    $this->assertStringContainsString('"body":"<secret>"', $message);
    $this->assertStringContainsString('"headers":"<secret>"', $message);
    // Non-secret exposed values still show — the operator sees the call.
    $this->assertStringContainsString('api.example.test/charge', $message);

    // The plaintext appears nowhere in the persisted row: neither resolved
    // nor as the raw reference-bearing config strings.
    $persisted = json_encode([
      'message' => $message,
      'context' => $gate->getContext(),
      'schema' => $gate->getSchema(),
    ]);
    $this->assertIsString($persisted);
    $this->assertStringNotContainsString(self::SECRET, $persisted);
  }

  /**
   * The consent hash still distinguishes different secret values.
   *
   * Redaction is prompt-only: the hash input keeps the real resolved
   * values, so the same call made with a rotated key is a different
   * consent question — approving one never authorizes the other.
   */
  public function testConsentHashDistinguishesSecretValues(): void {
    $this->launchAndWait($this->secretWorkflow('gate12_hash_a'));
    $hashA = $this->consentHash($this->latestGateInterrupt());

    $this->launchAndWait($this->secretWorkflow('gate12_hash_b', 'stripe_rotated'));
    $hashB = $this->consentHash($this->latestGateInterrupt());

    $this->assertNotSame($hashA, $hashB, 'A rotated secret must produce a different consent hash.');
  }

}
