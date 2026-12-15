<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Service;

use Drupal\Core\File\FileSystemInterface;
use GuzzleHttp\ClientInterface;

/**
 * Secure file and URL loader with SSRF and path traversal prevention.
 */
class SecureFileLoader {

  /**
   * Maximum allowed file size in bytes (50 MB).
   */
  protected const MAX_FILE_SIZE = 52428800;

  /**
   * HTTP request timeout in seconds.
   */
  protected const REQUEST_TIMEOUT = 30;

  /**
   * HTTP connect timeout in seconds.
   */
  protected const CONNECT_TIMEOUT = 10;

  public function __construct(
    protected readonly ClientInterface $httpClient,
    protected readonly FileSystemInterface $fileSystem,
  ) {}

  /**
   * Load content from a local file path with path traversal prevention.
   *
   * @param string $path
   *   The file path to load.
   *
   * @return string
   *   The file contents.
   *
   * @throws \RuntimeException
   *   If the path is invalid or the file cannot be read.
   */
  public function loadFromFile(string $path): string {
    if (empty($path)) {
      throw new \RuntimeException('File path cannot be empty.');
    }

    // Block path traversal sequences.
    if (str_contains($path, '..')) {
      throw new \RuntimeException('Path traversal sequences are not allowed.');
    }

    // Handle Drupal stream wrappers (public://, private://, temporary://).
    if ($this->isStreamWrapper($path)) {
      $real_path = $this->fileSystem->realpath($path);
      if ($real_path === FALSE) {
        throw new \RuntimeException("Cannot resolve stream wrapper path: {$path}");
      }
      $path = $real_path;
    }

    // Resolve to absolute path.
    $real_path = realpath($path);
    if ($real_path === FALSE) {
      throw new \RuntimeException("File not found: {$path}");
    }

    // Verify the file is within allowed Drupal directories.
    $this->validateFileLocation($real_path);

    // Check file size before loading.
    $file_size = filesize($real_path);
    if ($file_size === FALSE) {
      throw new \RuntimeException("Cannot determine file size: {$path}");
    }
    if ($file_size > static::MAX_FILE_SIZE) {
      throw new \RuntimeException(
        sprintf('File size (%d bytes) exceeds maximum allowed (%d bytes).', $file_size, static::MAX_FILE_SIZE)
      );
    }

    $content = file_get_contents($real_path);
    if ($content === FALSE) {
      throw new \RuntimeException("Failed to read file: {$path}");
    }

    return $content;
  }

  /**
   * Load content from a URL with SSRF prevention.
   *
   * @param string $url
   *   The URL to fetch.
   *
   * @return string
   *   The response body.
   *
   * @throws \RuntimeException
   *   If the URL is invalid or the request fails.
   */
  public function loadFromUrl(string $url): string {
    if (empty($url)) {
      throw new \RuntimeException('URL cannot be empty.');
    }

    $this->validateUrl($url);

    try {
      $response = $this->httpClient->request('GET', $url, [
        'timeout' => static::REQUEST_TIMEOUT,
        'connect_timeout' => static::CONNECT_TIMEOUT,
        'headers' => [
          'User-Agent' => 'FlowDrop/1.0',
        ],
      ]);

      $body = (string) $response->getBody();
      if (strlen($body) > static::MAX_FILE_SIZE) {
        throw new \RuntimeException(
          sprintf('Response size exceeds maximum allowed (%d bytes).', static::MAX_FILE_SIZE)
        );
      }

      return $body;
    }
    catch (\RuntimeException $e) {
      throw $e;
    }
    catch (\Exception $e) {
      throw new \RuntimeException("Failed to fetch URL '{$url}': " . $e->getMessage(), 0, $e);
    }
  }

  /**
   * Validate a URL for SSRF prevention.
   *
   * @param string $url
   *   The URL to validate.
   *
   * @throws \RuntimeException
   *   If the URL is not safe.
   */
  protected function validateUrl(string $url): void {
    $parsed = parse_url($url);
    if ($parsed === FALSE || empty($parsed['scheme']) || empty($parsed['host'])) {
      throw new \RuntimeException("Invalid URL: {$url}");
    }

    // Allow only HTTPS (and HTTP for local dev via DDEV).
    $scheme = strtolower($parsed['scheme']);
    if (!in_array($scheme, ['https', 'http'], TRUE)) {
      throw new \RuntimeException("Only HTTP(S) URLs are allowed. Got: {$scheme}");
    }

    $host = strtolower($parsed['host']);

    // Resolve hostname to IP for private range checking.
    $ip = gethostbyname($host);

    // Block private, reserved, and link-local IP ranges.
    if ($this->isPrivateIp($ip)) {
      throw new \RuntimeException('URLs pointing to private or internal IP addresses are not allowed.');
    }

    // Block cloud metadata endpoints.
    if ($host === 'metadata.google.internal' || $ip === '169.254.169.254') {
      throw new \RuntimeException('Access to cloud metadata endpoints is not allowed.');
    }
  }

  /**
   * Check if an IP address is in a private or reserved range.
   *
   * @param string $ip
   *   The IP address to check.
   *
   * @return bool
   *   TRUE if the IP is private or reserved.
   */
  protected function isPrivateIp(string $ip): bool {
    return filter_var(
      $ip,
      FILTER_VALIDATE_IP,
      FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) === FALSE;
  }

  /**
   * Validate that a file path is within allowed Drupal directories.
   *
   * @param string $real_path
   *   The resolved absolute file path.
   *
   * @throws \RuntimeException
   *   If the file is outside allowed directories.
   */
  protected function validateFileLocation(string $real_path): void {
    $allowed_dirs = [];

    // Add Drupal public files directory.
    $public_path = $this->fileSystem->realpath('public://');
    if ($public_path !== FALSE) {
      $allowed_dirs[] = $public_path;
    }

    // Add Drupal private files directory.
    $private_path = $this->fileSystem->realpath('private://');
    if ($private_path !== FALSE) {
      $allowed_dirs[] = $private_path;
    }

    // Add Drupal temporary directory.
    $temp_path = $this->fileSystem->realpath('temporary://');
    if ($temp_path !== FALSE) {
      $allowed_dirs[] = $temp_path;
    }

    // Also allow system temp directory.
    $sys_temp = sys_get_temp_dir();
    if (!empty($sys_temp)) {
      $allowed_dirs[] = realpath($sys_temp) ?: $sys_temp;
    }

    if (empty($allowed_dirs)) {
      throw new \RuntimeException('No allowed file directories are configured.');
    }

    foreach ($allowed_dirs as $allowed_dir) {
      if (str_starts_with($real_path, $allowed_dir . DIRECTORY_SEPARATOR)) {
        return;
      }
    }

    throw new \RuntimeException('File is outside of allowed directories.');
  }

  /**
   * Check if a path uses a Drupal stream wrapper.
   *
   * @param string $path
   *   The path to check.
   *
   * @return bool
   *   TRUE if the path uses a stream wrapper.
   */
  protected function isStreamWrapper(string $path): bool {
    return (bool) preg_match('/^[\w]+:\/\//', $path);
  }

}
