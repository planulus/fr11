<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit\Plugin\AiApiExplorer;

use Drupal\Tests\UnitTestCase;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\AudioToAudioGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how the Audio to Audio explorer finds the format of returned audio.
 */
#[Group('ai_api_explorer')]
final class AudioToAudioFormatTest extends UnitTestCase {

  /**
   * Tests that the first bytes win over the reported type and the name.
   */
  #[DataProvider('audioProvider')]
  public function testAudioFormat(string $binary, string $mime, string $filename, string $requested, string $expected): void {
    $explorer = (new \ReflectionClass(AudioToAudioGenerator::class))->newInstanceWithoutConstructor();
    $format = (new \ReflectionMethod($explorer, 'audioFormat'))->invoke($explorer, new AudioFile($binary, $mime, $filename), $requested);
    $this->assertSame($expected, $format);
  }

  /**
   * Provides audio and the format the explorer saves it as.
   */
  public static function audioProvider(): array {
    $unknown = str_repeat("\x00", 16);
    return [
      // Audio that starts with a known signature, whatever it is called.
      'WAV called MP3' => ["RIFF\x24\x00\x00\x00WAVE" . $unknown, 'audio/mpeg', 'clean.mp3', 'mp3', 'wav'],
      'RIFF that is not WAVE' => ["RIFF\x24\x00\x00\x00AVI LIST", 'audio/mpeg', 'clean.mp3', 'flac', 'mp3'],
      'FLAC' => ["fLaC\x00\x00\x00\x22" . $unknown, 'audio/mpeg', 'clean.mp3', 'mp3', 'flac'],
      'Ogg' => ["OggS\x00\x02" . $unknown, 'audio/mpeg', 'clean.mp3', 'mp3', 'ogg'],
      'MP3 with an ID3 tag' => ["ID3\x04\x00\x00" . $unknown, 'audio/wav', 'clean.wav', 'wav', 'mp3'],
      'MP3 frame' => ["\xFF\xFB\x90\x64" . $unknown, 'audio/wav', 'clean.wav', 'wav', 'mp3'],
      'AAC frame' => ["\xFF\xF1\x50\x80" . $unknown, 'audio/mpeg', 'clean.mp3', 'mp3', 'aac'],
      'M4A' => ["\x00\x00\x00\x20ftypM4A " . $unknown, 'audio/mpeg', 'clean.mp3', 'mp3', 'm4a'],
      'WebM' => ["\x1A\x45\xDF\xA3" . $unknown, 'audio/mpeg', 'clean.mp3', 'mp3', 'webm'],
      // Without a signature: the reported type, then the name, then what was
      // asked for.
      'reported type' => [$unknown, 'audio/flac', 'clean.mp3', 'mp3', 'flac'],
      'reported type with a parameter' => [$unknown, 'audio/ogg; codecs=opus', 'clean.mp3', 'mp3', 'ogg'],
      'other name of a type' => [$unknown, 'audio/x-wav', 'clean.mp3', 'mp3', 'wav'],
      'file name' => [$unknown, 'application/octet-stream', 'clean.flac', 'mp3', 'flac'],
      'requested format' => [$unknown, 'application/octet-stream', 'clean', 'wav', 'wav'],
      'nothing known' => [$unknown, '', '', 'opus', 'mp3'],
    ];
  }

}
