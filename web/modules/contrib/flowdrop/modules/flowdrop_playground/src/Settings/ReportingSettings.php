<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Settings;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop_playground\Constants\NoticeLevel;

/**
 * Reads the Playground's reporting keys for its observers.
 *
 * Both keys live in `flowdrop_playground.settings` and nothing outside this
 * module reads them (#3592465, D1/D3). A missing key reads as the behaviour
 * before it existed: job logs on, every notice.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class ReportingSettings {

  /**
   * The config object holding the keys.
   */
  public const string CONFIG_NAME = 'flowdrop_playground.settings';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Whether a log row is posted per finished job (`persist_job_logs`).
   */
  public function persistJobLogs(): bool {
    $value = $this->configFactory->get(self::CONFIG_NAME)->get('persist_job_logs');
    return $value === NULL ? TRUE : (bool) $value;
  }

  /**
   * Which notices are posted (`notice_level`).
   */
  public function noticeLevel(): NoticeLevel {
    return NoticeLevel::fromConfig($this->configFactory->get(self::CONFIG_NAME)->get('notice_level'));
  }

}
