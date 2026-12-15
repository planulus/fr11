<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Traits;

use Symfony\Component\HttpFoundation\Response;

/**
 * Typed assertion helpers for decoded-JSON and nested-array test payloads.
 *
 * Assertions-only: safe to use from any PHPUnit test case (Unit, Kernel,
 * Functional) — it carries no kernel bootstrapping. Kernel tests that also
 * need the ddev-drupal-contrib app_root fix should use
 * \Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait, which includes
 * this trait.
 *
 * Each helper replaces an unguarded offset chain into a mixed value with an
 * assertion that fails the test at the exact missing/mistyped segment —
 * narrowing the type for PHPStan and strengthening the test at once.
 */
trait FlowDropArrayAssertionsTrait {

  /**
   * Decodes a JSON response body and asserts it is an array.
   *
   * Replaces json_decode((string) $response->getContent(), TRUE) call sites
   * in kernel tests with a single call that fails the test (rather than
   * silently yielding NULL) when the body is not a JSON array/object.
   *
   * @param \Symfony\Component\HttpFoundation\Response|string $response
   *   The response whose body to decode, or a raw JSON string.
   *
   * @return array<string, mixed>
   *   The decoded JSON payload.
   */
  protected function getJsonArray(Response|string $response): array {
    $json = $response instanceof Response ? (string) $response->getContent() : $response;
    $decoded = json_decode($json, TRUE);
    $this->assertIsArray($decoded, 'Body decodes to a JSON array: ' . $json);
    $payload = [];
    foreach ($decoded as $key => $value) {
      $payload[(string) $key] = $value;
    }
    return $payload;
  }

  /**
   * Asserts a nested key path exists in an array and returns its value.
   *
   * Replaces unguarded offset chains like $payload['data']['config']['x']
   * with one call that reports the exact missing segment on failure. Keys
   * themselves must not contain dots.
   *
   * @param array<array-key, mixed> $array
   *   The array to descend into. Accepts any key type — render arrays and
   *   decoded JSON reach here unnarrowed.
   * @param string $path
   *   A dot-separated key path, e.g. 'data.config.model'.
   *
   * @return mixed
   *   The value at the path.
   */
  protected function assertArrayPath(array $array, string $path): mixed {
    $current = $array;
    $walked = [];
    foreach (explode('.', $path) as $key) {
      $parent = $walked === [] ? '(root)' : implode('.', $walked);
      $walked[] = $key;
      $this->assertIsArray($current, sprintf("Value at '%s' is an array.", $parent));
      $this->assertArrayHasKey($key, $current, sprintf("Key path '%s' exists.", implode('.', $walked)));
      $current = $current[$key];
    }
    return $current;
  }

  /**
   * Asserts a nested key path resolves to an array and returns it.
   *
   * Same as assertArrayPath(), for call sites that keep indexing into the
   * result — the return is already narrowed for further access.
   *
   * @param array<array-key, mixed> $array
   *   The array to descend into. Accepts any key type — render arrays and
   *   decoded JSON reach here unnarrowed — and the return is string-keyed.
   * @param string $path
   *   A dot-separated key path, e.g. 'data.config'.
   *
   * @return array<string, mixed>
   *   The array value at the path.
   */
  protected function assertArrayPathArray(array $array, string $path): array {
    $value = $this->assertArrayPath($array, $path);
    $this->assertIsArray($value, sprintf("Value at '%s' is an array.", $path));
    $result = [];
    foreach ($value as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

  /**
   * Asserts a nested key path resolves to a list of arrays and returns it.
   *
   * For payload members that are JSON arrays of objects — port lists, node
   * lists, catalog rows — where the call site keeps indexing into each item.
   * Fails at the exact segment that is missing or mistyped.
   *
   * @param array<string, mixed> $array
   *   The array to descend into.
   * @param string $path
   *   A dot-separated key path, e.g. 'data.metadata.outputs'.
   *
   * @return list<array<string, mixed>>
   *   The list of arrays at the path.
   */
  protected function assertArrayPathList(array $array, string $path): array {
    $value = $this->assertArrayPath($array, $path);
    $this->assertIsArray($value, sprintf("Value at '%s' is an array.", $path));
    $this->assertIsList($value, sprintf("Value at '%s' is a list.", $path));
    $result = [];
    foreach ($value as $i => $item) {
      $this->assertIsArray($item, sprintf("Item %d at '%s' is an array.", $i, $path));
      $row = [];
      foreach ($item as $key => $cell) {
        $row[(string) $key] = $cell;
      }
      $result[] = $row;
    }
    return $result;
  }

}
