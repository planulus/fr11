<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Tests the shared JSON request-body gate every FlowDrop API controller uses.
 *
 * `decodeJsonRequest()` is the single ingress bound for every write endpoint
 * (workflow create/update, bundle import, trigger config, session turns, …),
 * so its five rejection branches are pinned once here rather than per
 * controller. Each branch raises BadRequestHttpException, which Symfony
 * renders as HTTP 400.
 *
 * Covers spec-registry: STORE-1 (body limits at the API ingress)
 * Covers spec-registry: API-1 (every JSON-body controller decodes through the
 * shared gate, and no controller swallows the resulting 400)
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class DecodeJsonRequestTest extends UnitTestCase {

  /**
   * An empty body is refused before anything is decoded.
   */
  public function testEmptyBodyIsRejected(): void {
    $this->assertRejected('', 'Request body is empty');
  }

  /**
   * A body larger than 8 MiB is refused on its raw byte length.
   *
   * The bound is checked against the raw content length before json_decode,
   * so the payload need not be valid JSON to be refused for size.
   */
  public function testOversizedBodyIsRejected(): void {
    $oversized = str_repeat('a', (8 * 1024 * 1024) + 1);
    $this->assertRejected($oversized, 'Request body exceeds the maximum allowed size');
  }

  /**
   * A body of exactly the maximum size passes the size gate.
   *
   * Proves the comparison is `>` and not `>=`: the padded string below is
   * exactly 8 MiB of valid JSON, so it fails on nothing.
   */
  public function testMaximumSizedBodyIsAccepted(): void {
    // {"a":"<pad>"} — the wrapper is 8 bytes, so pad to 8 MiB total.
    $pad = str_repeat('x', (8 * 1024 * 1024) - 8);
    $body = '{"a":"' . $pad . '"}';
    $this->assertSame(8 * 1024 * 1024, strlen($body));

    $this->assertSame(['a' => $pad], $this->decode($body));
  }

  /**
   * Syntactically broken JSON is refused.
   */
  public function testInvalidJsonIsRejected(): void {
    $this->assertRejected('{"name": ', 'Request body contains invalid JSON');
  }

  /**
   * Nesting past the depth bound is refused as invalid JSON.
   *
   * The explicit depth argument makes json_decode fail closed with
   * JSON_ERROR_DEPTH well below PHP's default of 512. Note the boundary: the
   * argument is a maximum *depth*, so with a bound of 64 the deepest accepted
   * document nests 63 levels — 64 nested levels already fails.
   */
  public function testExcessiveNestingIsRejected(): void {
    $deep = str_repeat('[', 70) . str_repeat(']', 70);
    $this->assertRejected($deep, 'Request body contains invalid JSON');

    $atBound = str_repeat('[', 64) . str_repeat(']', 64);
    $this->assertRejected($atBound, 'Request body contains invalid JSON');
  }

  /**
   * Nesting just under the depth bound still decodes.
   */
  public function testNestingUnderTheLimitIsAccepted(): void {
    $body = str_repeat('[', 63) . str_repeat(']', 63);

    $this->assertIsArray($this->decode($body));
  }

  /**
   * A valid JSON scalar is not an acceptable request body.
   *
   * @param string $body
   *   A JSON document whose root is not an object or array.
   */
  #[DataProvider('scalarBodyProvider')]
  public function testNonObjectBodyIsRejected(string $body): void {
    $this->assertRejected($body, 'Request body must be a JSON object');
  }

  /**
   * Provides JSON documents with a non-object, non-array root.
   *
   * @return array<string, array{string}>
   *   Test cases keyed by description.
   */
  public static function scalarBodyProvider(): array {
    return [
      'string' => ['"just a string"'],
      'integer' => ['42'],
      'boolean' => ['true'],
      'null literal' => ['null'],
    ];
  }

  /**
   * Both a JSON object and a JSON list are accepted (both decode to arrays).
   */
  public function testObjectAndListBodiesAreAccepted(): void {
    $this->assertSame(['name' => 'WF'], $this->decode('{"name":"WF"}'));
    $this->assertSame([1, 2], $this->decode('[1,2]'));
  }

  /**
   * The ten JSON-body controllers, relative to the module root, sorted.
   */
  private const ADOPTERS = [
    'modules/flowdrop_chat/src/Controller/ChatApiController.php',
    'modules/flowdrop_interrupt/src/Controller/InterruptApiController.php',
    'modules/flowdrop_interrupt/src/Controller/PipelineSignalController.php',
    'modules/flowdrop_playground/src/Controller/PlaygroundApiController.php',
    'modules/flowdrop_runtime/src/Controller/Api/SnapshotApiController.php',
    'modules/flowdrop_session/src/Controller/SessionTurnApiController.php',
    'modules/flowdrop_trigger/src/Controller/TriggerConfigApiController.php',
    'modules/flowdrop_workflow/src/Controller/Api/WorkflowDoctorApiController.php',
    'modules/flowdrop_workflow/src/Controller/Api/WorkflowsController.php',
    'modules/flowdrop_workflow_executor/src/Controller/WorkflowLaunchApiController.php',
  ];

  /**
   * Exactly ten controllers decode a JSON body, all through the shared gate.
   *
   * The bound is a call-site invariant no runtime assertion can express, so
   * it is asserted as an executable grep: a tenth JSON door (or one that
   * stops using the trait) turns this red, so the API-1 row is re-examined in
   * the same commit rather than drifting.
   */
  public function testEveryJsonBodyControllerUsesTheSharedDecoder(): void {
    $root = $this->moduleRoot();
    $adopters = [];
    foreach ($this->controllerFiles($root) as $file) {
      $relative = substr($file, strlen($root) + 1);
      if ($relative === 'src/Controller/Api/ApiResponseTrait.php') {
        // The trait declares the method; it is not an adopter of it.
        continue;
      }
      if (str_contains((string) file_get_contents($file), 'decodeJsonRequest(')) {
        $adopters[] = $relative;
      }
    }
    sort($adopters);

    $this->assertSame(self::ADOPTERS, $adopters, 'API-1 is out of date: the set of controllers decoding a JSON body through the shared gate has changed. Update the specification-registry row (and this test) in the same commit.');
  }

  /**
   * No controller hand-decodes a request body.
   *
   * The playground session door used to be the one exception: it decoded its
   * optional body with a tolerant `json_decode()`, so a malformed body created
   * the session as if nothing had been sent. It now routes through the shared
   * gate behind an absent-body guard, leaving the set empty.
   *
   * The probe is deliberately coarse: a controller that both reads the raw
   * request content and calls json_decode() is decoding a body by hand.
   */
  public function testNoControllerHandDecodesRequestBody(): void {
    $root = $this->moduleRoot();
    $bare = [];
    foreach ($this->controllerFiles($root) as $file) {
      $relative = substr($file, strlen($root) + 1);
      if ($relative === 'src/Controller/Api/ApiResponseTrait.php') {
        continue;
      }
      $code = (string) file_get_contents($file);
      if (str_contains($code, 'getContent()') && preg_match('/json_decode\s*\(/', $code) === 1) {
        $bare[] = $relative;
      }
    }
    sort($bare);

    $this->assertSame(
      [],
      $bare,
      'A bare request-body decode reappeared. Route it through decodeJsonRequest() so the size, depth and shape bounds apply — see the API-1 registry row.',
    );
  }

  /**
   * A blanket \Exception arm never swallows the decoder's 400.
   *
   * `BadRequestHttpException` is an `\Exception`, so a controller that calls
   * the decoder *inside* a try whose only handler is `catch (\Exception)`
   * reports a malformed body as a 500. That silently broke two doors
   * (playground and chat `sendMessage`) while both looked compliant, because
   * adopting the shared decoder is not by itself enough.
   *
   * Three adopters are exempt because their decode sits ahead of any try, so
   * no handler can intercept it. If a refactor moves one of those calls into a
   * try block, drop it from the exemption list and add an
   * `HttpExceptionInterface` arm instead.
   *
   * This scan is the only guard for the chat door: `flowdrop_chat` depends on
   * `flowdrop_ai_provider`, a separate repository, so its container cannot be
   * compiled in a kernel test here and the module has no kernel coverage at
   * all. The playground doors are pinned behaviourally as well.
   */
  public function testNoControllerSwallowsTheDecoderBadRequest(): void {
    // Decode happens before any try block, so a blanket arm cannot catch it.
    $decodesOutsideTry = [
      'modules/flowdrop_interrupt/src/Controller/InterruptApiController.php',
      'modules/flowdrop_runtime/src/Controller/Api/SnapshotApiController.php',
      'modules/flowdrop_trigger/src/Controller/TriggerConfigApiController.php',
    ];

    $root = $this->moduleRoot();
    $unguarded = [];
    foreach ($this->controllerFiles($root) as $file) {
      $relative = substr($file, strlen($root) + 1);
      $code = (string) file_get_contents($file);
      if (!str_contains($code, 'decodeJsonRequest(') || $relative === 'src/Controller/Api/ApiResponseTrait.php') {
        continue;
      }
      if (in_array($relative, $decodesOutsideTry, TRUE)) {
        continue;
      }
      if (!str_contains($code, 'catch (\Exception')) {
        continue;
      }
      if (!str_contains($code, 'catch (HttpExceptionInterface')) {
        $unguarded[] = $relative;
      }
    }
    sort($unguarded);

    $this->assertSame(
      [],
      $unguarded,
      'A controller decodes a JSON body inside a try guarded only by catch (\Exception), so a malformed body would return 500 instead of 400. Add a catch (HttpExceptionInterface) arm ahead of the backstop — see the API-1 registry row.',
    );
  }

  /**
   * The module root directory.
   */
  private function moduleRoot(): string {
    return dirname(__DIR__, 4);
  }

  /**
   * Yields every PHP file under a production controller directory.
   *
   * @param string $root
   *   The module root directory.
   *
   * @return \Generator<int, string>
   *   Absolute file paths.
   */
  private function controllerFiles(string $root): \Generator {
    $directories = array_merge(
      [$root . '/src/Controller'],
      glob($root . '/modules/*/src/Controller', GLOB_ONLYDIR) ?: [],
    );
    sort($directories);

    $found = FALSE;
    foreach ($directories as $directory) {
      if (!is_dir($directory)) {
        continue;
      }
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
      );
      foreach ($iterator as $file) {
        if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
          $found = TRUE;
          yield $file->getPathname();
        }
      }
    }

    if (!$found) {
      $this->fail('No controller files found — the scan roots are wrong.');
    }
  }

  /**
   * Asserts a body is refused with a 400 carrying the given message.
   *
   * @param string $body
   *   The raw request body.
   * @param string $message
   *   The expected exception message.
   */
  private function assertRejected(string $body, string $message): void {
    try {
      $this->decode($body);
      $this->fail('Expected the body to be refused: ' . $message);
    }
    catch (BadRequestHttpException $e) {
      $this->assertSame($message, $e->getMessage());
      $this->assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
    }
  }

  /**
   * Runs a raw body through the shared decoder.
   *
   * @param string $body
   *   The raw request body.
   *
   * @return array<mixed>
   *   The decoded payload.
   */
  private function decode(string $body): array {
    $subject = new class() {

      use ApiResponseTrait;

      /**
       * Exposes the protected decoder for testing.
       *
       * @param \Symfony\Component\HttpFoundation\Request $request
       *   The request to decode.
       *
       * @return array<mixed>
       *   The decoded payload.
       */
      public function decode(Request $request): array {
        return $this->decodeJsonRequest($request);
      }

    };

    return $subject->decode(Request::create('/api/flowdrop/test', 'POST', [], [], [], [], $body));
  }

}
