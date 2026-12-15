<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Turn;

/**
 * One tool-calling turn of the chat assistant: state between HTTP requests.
 *
 * A user message opens a turn. The reasoner answers tool calls; the browser
 * runs them and posts the results; the reasoner is asked again — until it
 * answers in text or the round bound is reached. Between those requests the
 * turn keeps what the next request must know: its id, the tool catalogue the
 * reasoner sees (browser tools the panel sent plus server tools fddo owns),
 * the calls still waiting for a result, the rounds used, and a compact
 * summary of the workflow as it was when the message arrived.
 *
 * Stored as a plain array in the memory backend under the conversation; one
 * open turn per conversation. Immutable except through the `with*` methods.
 *
 * @internal
 */
final class ChatTurn {

  /**
   * Tool origin: the panel sent it and runs it in the page.
   */
  public const ORIGIN_BROWSER = 'browser';

  /**
   * Tool origin: registered in fddo and executed inside advance().
   */
  public const ORIGIN_SERVER = 'server';

  /**
   * Seconds an open turn stays valid without a continuation.
   */
  public const TTL_SECONDS = 900;

  /**
   * Constructs a ChatTurn.
   *
   * @param string $turnId
   *   The turn id (opaque to the browser).
   * @param array<int, array{name: string, description: string, input_schema: array<string, mixed>, readOnly: bool, origin: string}> $tools
   *   The catalogue the reasoner sees, browser and server tools alike.
   * @param string $workflowSummary
   *   A compact description of the workflow at the start of the turn.
   * @param int $startedAt
   *   Unix timestamp the turn opened.
   * @param int $rounds
   *   Reasoning rounds used so far.
   * @param array<string, string> $pendingCalls
   *   Browser calls awaiting a result: tool_call_id => tool name.
   */
  public function __construct(
    private readonly string $turnId,
    private readonly array $tools,
    private readonly string $workflowSummary,
    private readonly int $startedAt,
    private readonly int $rounds = 0,
    private readonly array $pendingCalls = [],
  ) {}

  /**
   * The turn id.
   */
  public function getTurnId(): string {
    return $this->turnId;
  }

  /**
   * The full catalogue, with origins.
   *
   * @return array<int, array{name: string, description: string, input_schema: array<string, mixed>, readOnly: bool, origin: string}>
   *   The tools.
   */
  public function getTools(): array {
    return $this->tools;
  }

  /**
   * The catalogue as the reasoner takes it: {name, description, input_schema}.
   *
   * @return array<int, array<string, mixed>>
   *   The definitions.
   */
  public function getToolDefinitions(): array {
    return array_map(
      static fn(array $tool): array => [
        'name' => $tool['name'],
        'description' => $tool['description'],
        'input_schema' => $tool['input_schema'],
      ],
      $this->tools,
    );
  }

  /**
   * The origin of a tool on this turn's catalogue, or NULL when unknown.
   */
  public function getToolOrigin(string $name): ?string {
    foreach ($this->tools as $tool) {
      if ($tool['name'] === $name) {
        return $tool['origin'];
      }
    }
    return NULL;
  }

  /**
   * The names on the catalogue, for an "unknown tool" message.
   *
   * @return string[]
   *   The tool names.
   */
  public function getToolNames(): array {
    return array_map(static fn(array $tool): string => $tool['name'], $this->tools);
  }

  /**
   * The compact workflow summary captured when the turn opened.
   */
  public function getWorkflowSummary(): string {
    return $this->workflowSummary;
  }

  /**
   * Unix timestamp the turn opened.
   */
  public function getStartedAt(): int {
    return $this->startedAt;
  }

  /**
   * Reasoning rounds used so far.
   */
  public function getRounds(): int {
    return $this->rounds;
  }

  /**
   * Browser calls awaiting a result: tool_call_id => tool name.
   *
   * @return array<string, string>
   *   The pending calls.
   */
  public function getPendingCalls(): array {
    return $this->pendingCalls;
  }

  /**
   * Whether the turn has outlived its TTL at the given time.
   */
  public function isExpired(int $now): bool {
    return $now - $this->startedAt > self::TTL_SECONDS;
  }

  /**
   * A copy with one more round used.
   */
  public function withRoundUsed(): self {
    return new self($this->turnId, $this->tools, $this->workflowSummary, $this->startedAt, $this->rounds + 1, $this->pendingCalls);
  }

  /**
   * A copy waiting on the given browser calls.
   *
   * @param array<string, string> $pendingCalls
   *   The calls to wait on: tool_call_id => tool name.
   */
  public function withPendingCalls(array $pendingCalls): self {
    return new self($this->turnId, $this->tools, $this->workflowSummary, $this->startedAt, $this->rounds, $pendingCalls);
  }

  /**
   * Serializes for the memory backend.
   *
   * @return array<string, mixed>
   *   The turn as a plain array.
   */
  public function toArray(): array {
    return [
      'turnId' => $this->turnId,
      'tools' => $this->tools,
      'workflowSummary' => $this->workflowSummary,
      'startedAt' => $this->startedAt,
      'rounds' => $this->rounds,
      'pendingCalls' => $this->pendingCalls,
    ];
  }

  /**
   * Rebuilds a turn from the memory backend; NULL when the data is not a turn.
   *
   * @param mixed $data
   *   Whatever the backend returned.
   */
  public static function fromArray(mixed $data): ?self {
    if (!is_array($data) || !is_string($data['turnId'] ?? NULL) || !is_array($data['tools'] ?? NULL)) {
      return NULL;
    }
    $tools = self::normalizeTools($data['tools'], NULL);
    $pending = [];
    if (is_array($data['pendingCalls'] ?? NULL)) {
      foreach ($data['pendingCalls'] as $id => $name) {
        if (is_scalar($id) && is_string($name)) {
          $pending[(string) $id] = $name;
        }
      }
    }
    $startedAt = $data['startedAt'] ?? 0;
    $rounds = $data['rounds'] ?? 0;
    $summary = $data['workflowSummary'] ?? '';
    return new self(
      $data['turnId'],
      $tools,
      is_string($summary) ? $summary : '',
      is_numeric($startedAt) ? (int) $startedAt : 0,
      is_numeric($rounds) ? (int) $rounds : 0,
      $pending,
    );
  }

  /**
   * Validates raw tool records into the catalogue shape.
   *
   * A record needs a `name` matching `^[a-z][a-z0-9_]*$` (max 64 chars), a
   * string `description` and an object `input_schema`; anything else is
   * dropped. `readOnly` defaults to FALSE. When `$origin` is given every
   * record gets it (the browser cannot claim to be a server tool); when NULL
   * the record's own origin is kept, browser by default.
   *
   * @param array<mixed> $raw
   *   The records to validate.
   * @param string|null $origin
   *   The origin to stamp, or NULL to keep each record's own.
   *
   * @return array<int, array{name: string, description: string, input_schema: array<string, mixed>, readOnly: bool, origin: string}>
   *   The valid tools, first occurrence of a name wins.
   */
  public static function normalizeTools(array $raw, ?string $origin): array {
    $out = [];
    $seen = [];
    foreach ($raw as $record) {
      if (!is_array($record)) {
        continue;
      }
      $name = $record['name'] ?? NULL;
      $description = $record['description'] ?? NULL;
      $schema = $record['input_schema'] ?? NULL;
      if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name)) {
        continue;
      }
      if (!is_string($description) || !is_array($schema)) {
        continue;
      }
      if (isset($seen[$name])) {
        continue;
      }
      $seen[$name] = TRUE;
      $recordOrigin = $origin ?? (($record['origin'] ?? NULL) === self::ORIGIN_SERVER ? self::ORIGIN_SERVER : self::ORIGIN_BROWSER);
      /** @var array<string, mixed> $schema */
      $out[] = [
        'name' => $name,
        'description' => $description,
        'input_schema' => $schema,
        'readOnly' => ($record['readOnly'] ?? FALSE) === TRUE,
        'origin' => $recordOrigin,
      ];
    }
    return $out;
  }

  /**
   * Merges browser tools with server tools; a server tool wins a name clash.
   *
   * @param array<int, array{name: string, description: string, input_schema: array<string, mixed>, readOnly: bool, origin: string}> $browserTools
   *   The panel's tools.
   * @param array<int, array{name: string, description: string, input_schema: array<string, mixed>, readOnly: bool, origin: string}> $serverTools
   *   The registry's tools.
   *
   * @return array<int, array{name: string, description: string, input_schema: array<string, mixed>, readOnly: bool, origin: string}>
   *   The union, browser tools first.
   */
  public static function mergeCatalogue(array $browserTools, array $serverTools): array {
    $serverNames = [];
    foreach ($serverTools as $tool) {
      $serverNames[$tool['name']] = TRUE;
    }
    $out = [];
    foreach ($browserTools as $tool) {
      if (!isset($serverNames[$tool['name']])) {
        $out[] = $tool;
      }
    }
    foreach ($serverTools as $tool) {
      $out[] = $tool;
    }
    return $out;
  }

}
