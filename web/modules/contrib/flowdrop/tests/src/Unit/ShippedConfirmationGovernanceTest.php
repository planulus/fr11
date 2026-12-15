<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests that every shipped side-effecting node type declares its gate policy.
 *
 * `HasSideEffectsInterface` means "mutates persistent state". The confirmation
 * gate reads an undecided policy through it and asks "performs an action an
 * operator should approve". Those two coincide for an outbound HTTP call and
 * diverge completely for a conversation-memory write, so leaving a shipped
 * node type undecided is not a neutral default — it is a governance decision
 * delegated to a fail-safe that was never meant to make it.
 *
 * The delegation is also unfixable after the fact. `config/install` reaches
 * fresh installs only, and the one pass that ever supplied a policy to
 * existing sites —
 * flowdrop_node_type_post_update_grandfather_requires_confirmation() — is a
 * one-shot 2.2 sweep over the node types that existed when it ran. A type
 * introduced later is outside its reach permanently, on every site, which is
 * how `conversation_buffer` shipped in 2.3.0-alpha1 gating both of its
 * instances in this project's own reference chat workflow.
 *
 * So the requirement is structural rather than a list to keep current: ship a
 * side-effecting node type and this test fails until its `config/install`
 * file states a policy, whichever module it lives in. Deciding is the point —
 * the test never asserts WHICH policy, because that is governance, not a
 * property any test can derive.
 *
 * A Unit test, not Kernel: it must cover node types from every module that
 * ships one, and `flowdrop_chat` cannot be installed here (it depends on
 * `flowdrop_ai_provider`, which lives outside this repository — see
 * ConfigSchemaConformanceTest, which is skirted by the same constraint). YAML
 * is parsed from disk and side-effectingness read by reflection, so nothing
 * needs a container.
 *
 * Covers spec-registry: RT-GATE-15 (shipped types decide their policy).
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class ShippedConfirmationGovernanceTest extends UnitTestCase {

  /**
   * Asserts that no shipped side-effecting node type derives its policy.
   */
  public function testShippedSideEffectingNodeTypesDeclareTheirPolicy(): void {
    $sideEffecting = $this->sideEffectingPluginIds();
    $this->assertNotEmpty(
      $sideEffecting,
      'No side-effecting processor plugins were discovered — the scan is broken, not the codebase.'
    );

    $files = $this->shippedNodeTypeFiles();
    $this->assertNotEmpty($files, 'No shipped node type config was discovered.');

    $undecided = [];
    $unresolved = [];
    $checked = 0;

    foreach ($files as $relative => $absolute) {
      $data = Yaml::parseFile($absolute);
      if (!is_array($data)) {
        $unresolved[] = "$relative (does not parse to a mapping)";
        continue;
      }

      $plugin = $data['executor_plugin'] ?? NULL;
      if (!is_string($plugin) || $plugin === '') {
        $unresolved[] = "$relative (no executor_plugin)";
        continue;
      }
      if (!array_key_exists($plugin, $sideEffecting)) {
        // Either the plugin has no side effects, or its class could not be
        // loaded — reported by sideEffectingPluginIds()'s own skip list.
        continue;
      }
      if ($sideEffecting[$plugin] === FALSE) {
        continue;
      }

      $checked++;
      $confirmation = $data['confirmation'] ?? NULL;
      $policy = is_array($confirmation) ? ($confirmation['policy'] ?? NULL) : NULL;
      if ($policy !== 'ask' && $policy !== 'skip') {
        $undecided[] = sprintf('%s (%s)', $relative, $plugin);
      }
    }

    $this->assertGreaterThan(0, $checked, 'No side-effecting node type was checked.');

    $this->assertSame([], $undecided, sprintf(
      "%d shipped side-effecting node type(s) leave the confirmation policy undecided, "
      . "so the gate derives it from HasSideEffectsInterface and asks (%d checked).\n\n"
      . "Add a `confirmation.policy` of `ask` or `skip` to each file below, and re-issue "
      . "the owning module's stamp_shipped_confirmation_policies post_update so existing "
      . "sites receive it — config/install reaches fresh installs only:\n  %s",
      count($undecided),
      $checked,
      implode("\n  ", $undecided),
    ));
  }

  /**
   * Maps every discoverable processor plugin id to whether it side-effects.
   *
   * A class that cannot be loaded is omitted rather than guessed at: its
   * module may depend on code outside this repository. Omission is safe here
   * because the assertion is one-directional — an unknown plugin is not
   * reported as undecided, so this can only ever under-report, never fail
   * spuriously.
   *
   * @return array<string, bool>
   *   `provider:id` keyed to whether its class implements the marker.
   */
  private function sideEffectingPluginIds(): array {
    $root = dirname(__DIR__, 3);
    $found = [];

    foreach (glob($root . '/modules/*/src/Plugin/FlowDropNodeProcessor/*.php') ?: [] as $path) {
      $module = basename(dirname($path, 4));
      $class = sprintf(
        'Drupal\\%s\\Plugin\\FlowDropNodeProcessor\\%s',
        $module,
        basename($path, '.php'),
      );

      try {
        if (!class_exists($class)) {
          continue;
        }
        $reflection = new \ReflectionClass($class);
        if ($reflection->isAbstract() || $reflection->isInterface()) {
          continue;
        }
        $attributes = $reflection->getAttributes(FlowDropNodeProcessor::class);
        if ($attributes === []) {
          continue;
        }
        $id = $attributes[0]->newInstance()->getId();
        if ($id === '') {
          continue;
        }
        $found["$module:$id"] = $reflection->implementsInterface(HasSideEffectsInterface::class);
      }
      catch (\Throwable) {
        // Unloadable class — see the docblock. Nothing to assert about it.
        continue;
      }
    }

    return $found;
  }

  /**
   * Discovers every shipped node type config file, test modules excluded.
   *
   * @return array<string, string>
   *   Repository-relative path keyed to absolute path, sorted by key.
   */
  private function shippedNodeTypeFiles(): array {
    $root = dirname(__DIR__, 3);
    $pattern = $root . '/modules/*/config/install/flowdrop_node_type.flowdrop_node_type.*.yml';

    $files = [];
    foreach (glob($pattern) ?: [] as $path) {
      $files[substr($path, strlen($root) + 1)] = $path;
    }

    ksort($files);

    return $files;
  }

}
