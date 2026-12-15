<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins how far two port-schema x-extensions reach into production code.
 *
 * Both rules under test are negative — they say where a flag is NOT read —
 * and a negative is only enforceable as an executable grep:
 *
 * - `x-exposed-by-default` is an authoring-time suggestion. Effective exposure
 *   resolves from config alone (instance `ports` → the node type's
 *   `exposed_by_default` → exposed), so no execution or API-generation code
 *   may consult the plugin's raw flag. Only the accessor that reads it, the
 *   node type form that seeds its checkboxes from it, the generator and the
 *   one-time freeze hooks that materialize it into config, and the plugin
 *   that declares it, may touch the key at all.
 * - `x-port-order` / `displayOrder` is cosmetic: a default render weight for
 *   the editor. The engine never reads it, so it may appear only in the port
 *   DTO that carries it to the API and in the metadata resolver that maps it.
 *
 * Comments are stripped before matching, so the several execution-path files
 * that *mention* `x-exposed-by-default` to say they deliberately ignore it do
 * not count as readers — only real code does.
 *
 * Covers spec-registry: EXPO-6 (plugin flag read at authoring time only).
 * Covers spec-registry: EXPO-17 (displayOrder/x-port-order is cosmetic only).
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class PortSchemaExtensionReachTest extends UnitTestCase {

  /**
   * Code references to the plugin exposure suggestion: reads and writes.
   */
  private const EXPOSURE_PATTERNS = [
    '/isExposedByDefault\s*\(/',
    '/[\'"]x-exposed-by-default[\'"]/',
  ];

  /**
   * Code references to the cosmetic port-order weight.
   */
  private const ORDER_PATTERNS = [
    '/[\'"]x-port-order[\'"]/',
    '/displayOrder/',
  ];

  /**
   * The only production files allowed to touch `x-exposed-by-default`.
   *
   * Paths are relative to the module root.
   */
  private const EXPOSURE_SITES = [
    // A shipped plugin declaring the suggestion (the diagnostic count and
    // appended outputs, which the shipped node type hides).
    'modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/ConversationBuffer.php',
    // A shipped plugin declaring the suggestion (the two seldom-wired
    // parameters, first_only and flags, and the diagnostic replaced count).
    'modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/TextReplace.php',
    // A shipped plugin declaring the suggestion (the usually-unwired
    // tool_messages, tool_artifacts and executed outputs).
    'modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/ToolInvoke.php',
    // Authoring: the two one-time freezes that materialize it into config.
    'modules/flowdrop_node_type/flowdrop_node_type.install',
    // Authoring: seeds the parameter and output "exposed by default"
    // checkboxes when config carries no saved value yet.
    'modules/flowdrop_node_type/src/Form/Trait/NodeTypeFormSectionsTrait.php',
    // API generation: WRITES the flag onto the derived port schema from
    // config, then reads that config-derived value back when building ports.
    // It never consults the processor's own schema for it.
    'modules/flowdrop_node_type/src/Service/NodeMetadataResolver.php',
    // Authoring: freezes the suggestion into config when the editor mints a
    // node type from a canvas node.
    'modules/flowdrop_node_type/src/Service/NodeTypeGenerator.php',
    // A shipped plugin declaring the suggestion (the state_update engine
    // channel, which the shipped node type hides). The first declaring plugin
    // that lives inside an ENGINE_MODULES module — see the exemption in
    // testNoEngineModuleReadsTheExposureSuggestion() for why that is still
    // config-only exposure.
    'modules/flowdrop_stategraph/src/Plugin/FlowDropNodeProcessor/StateStorageNode.php',
    // A shipped plugin declaring the suggestion (event-specific
    // trigger outputs).
    'modules/flowdrop_trigger/src/Plugin/FlowDropNodeProcessor/Trigger.php',
    // The accessor: the one place the flag is turned into a boolean.
    'src/Utility/PortExposure.php',
  ];

  /**
   * The only production files allowed to touch the cosmetic port order.
   */
  private const ORDER_SITES = [
    // Stamps a high weight on reserved injected ports and maps the schema
    // extension onto the DTO.
    'modules/flowdrop_node_type/src/Service/NodeMetadataResolver.php',
    // The DTO that carries the weight to the editor.
    'src/DTO/NodeMetadata/NodePort.php',
  ];

  /**
   * Every module whose src/ tree is engine (execution) code.
   *
   * A hit anywhere in here would mean exposure had stopped being config-only.
   */
  private const ENGINE_MODULES = [
    'flowdrop_runtime',
    'flowdrop_stategraph',
    'flowdrop_workflow',
    'flowdrop_workflow_executor',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_orchestration',
  ];

  /**
   * The plugin exposure suggestion is confined to the authoring sites.
   */
  public function testExposureSuggestionIsReadAtAuthoringTimeOnly(): void {
    $this->assertSame(
      self::EXPOSURE_SITES,
      $this->filesMatching(self::EXPOSURE_PATTERNS),
      'EXPO-6 is out of date: the set of production files touching `x-exposed-by-default` changed. Exposure must stay config-only at execution and API generation — update the specification-registry row (and this test) in the same commit.',
    );
  }

  /**
   * No engine module reads the plugin's exposure suggestion.
   *
   * The same guarantee as above, stated as the invariant it protects: the
   * execution path resolves exposure from config, never from plugin PHP.
   *
   * An engine module may still SHIP a node processor, and a processor
   * declaring `x-exposed-by-default` in its own schema is authoring input, not
   * execution code consulting the flag — EXPO-6 names the declaring plugin as
   * an allowed site. The module-level path match cannot see that difference, so
   * a declaration is exempted only when it is both under a node-processor
   * plugin directory and already in the reviewed EXPOSURE_SITES list above.
   * Services, controllers and subscribers in the same module are never exempt,
   * and neither is a plugin nobody has reviewed.
   */
  public function testNoEngineModuleReadsTheExposureSuggestion(): void {
    $hits = array_values(array_filter(
      $this->filesMatching(self::EXPOSURE_PATTERNS),
      static function (string $path): bool {
        $inEngineModule = preg_match(
          '#^modules/(' . implode('|', self::ENGINE_MODULES) . ')/#',
          $path,
        ) === 1;
        if (!$inEngineModule) {
          return FALSE;
        }
        $isReviewedPluginDeclaration =
          str_contains($path, '/src/Plugin/FlowDropNodeProcessor/')
          && in_array($path, self::EXPOSURE_SITES, TRUE);

        return !$isReviewedPluginDeclaration;
      },
    ));

    $this->assertSame([], $hits, 'EXPO-6 is out of date: engine code now reads the plugin exposure suggestion.');
  }

  /**
   * The cosmetic port order never leaves the metadata/DTO layer.
   */
  public function testPortOrderIsConfinedToTheMetadataLayer(): void {
    $this->assertSame(
      self::ORDER_SITES,
      $this->filesMatching(self::ORDER_PATTERNS),
      'EXPO-17 is out of date: `x-port-order`/`displayOrder` is read outside the port-metadata layer, so it is no longer cosmetic. Update the specification-registry row (and this test) in the same commit.',
    );
  }

  /**
   * Production files whose code (not comments) matches any pattern.
   *
   * @param array<int, string> $patterns
   *   Regular expressions to test against the comment-stripped source.
   *
   * @return array<int, string>
   *   Matching paths relative to the module root, sorted.
   */
  private function filesMatching(array $patterns): array {
    $root = $this->moduleRoot();
    $matches = [];
    foreach ($this->productionFiles($root) as $file) {
      $code = $this->stripComments((string) file_get_contents($file));
      foreach ($patterns as $pattern) {
        if (preg_match($pattern, $code) === 1) {
          $matches[] = substr($file, strlen($root) + 1);
          break;
        }
      }
    }
    sort($matches);
    return $matches;
  }

  /**
   * Drops comments so a "we deliberately ignore this" note is not a hit.
   *
   * @param string $source
   *   The PHP source.
   *
   * @return string
   *   The source with every comment and doc comment removed.
   */
  private function stripComments(string $source): string {
    $code = '';
    foreach (token_get_all($source) as $token) {
      if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], TRUE)) {
        continue;
      }
      $code .= is_array($token) ? $token[1] : $token;
    }
    return $code;
  }

  /**
   * The module root directory.
   */
  private function moduleRoot(): string {
    return dirname(__DIR__, 4);
  }

  /**
   * Yields every production PHP file: the src/ trees plus the install hooks.
   *
   * Tests live under tests/ and modules/<name>/tests/, so they are excluded
   * by construction.
   *
   * @param string $root
   *   The module root directory.
   *
   * @return \Generator<int, string>
   *   Absolute file paths.
   */
  private function productionFiles(string $root): \Generator {
    $directories = array_merge(
      [$root . '/src'],
      glob($root . '/modules/*/src', GLOB_ONLYDIR) ?: [],
    );
    sort($directories);

    $found = FALSE;
    foreach ($directories as $directory) {
      if (!is_dir($directory)) {
        continue;
      }
      $files = [];
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
      );
      foreach ($iterator as $file) {
        if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
          $files[] = $file->getPathname();
        }
      }
      sort($files);
      foreach ($files as $path) {
        $found = TRUE;
        yield $path;
      }
    }

    // Procedural production code: module and install files.
    $procedural = array_merge(
      glob($root . '/*.{module,install}', GLOB_BRACE) ?: [],
      glob($root . '/modules/*/*.{module,install}', GLOB_BRACE) ?: [],
    );
    sort($procedural);
    foreach ($procedural as $path) {
      $found = TRUE;
      yield $path;
    }

    if (!$found) {
      $this->fail('No production files found — the scan roots are wrong.');
    }
  }

}
