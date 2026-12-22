<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\AudioToAudio\AudioToAudioInput;
use Drupal\ai\OperationType\AudioToAudio\AudioToAudioInterface;
use Drupal\ai\OperationType\AudioToAudio\AudioToAudioOutput;
use Drupal\ai\OperationType\GenericType\AudioFile;

/**
 * Returns a short generated tone for any audio.
 *
 * The "cleaner" model has settings for strength, room sound, sample rate,
 * stem and output format; with a stem it returns the kept part and the rest.
 * Its target loudness is a setting of its own, though "target" is also a
 * name of the part to keep.
 * The "narrow" model has the same settings with fewer choices: 16 or 48 kHz,
 * and MP3 or WAV.
 * The "isolator" model has no settings and, like some real providers, calls
 * its WAV audio/mpeg. Audio named "fail" fails, "empty" returns no audio.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_audio_to_audio',
  label: new TranslatableMarkup('Test audio cleaner'),
)]
final class TestAudioToAudioProvider extends AiProviderClientBase implements AudioToAudioInterface {

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    return $this->configFactory->get('system.site');
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    return [
      'audio_to_audio' => [
        'configuration' => [
          'strength' => [
            'label' => 'Strength',
            'type' => 'integer',
            'default' => 50,
            'required' => FALSE,
            'constraints' => ['min' => 0, 'max' => 100],
          ],
          'keep_room_sound' => [
            'label' => 'Keep room sound',
            'type' => 'boolean',
            'default' => FALSE,
            'required' => FALSE,
          ],
          'sample_rate' => [
            'label' => 'Sample rate',
            'type' => 'integer',
            'default' => 16000,
            'required' => FALSE,
            'constraints' => ['options' => [16000, 24000, 48000]],
          ],
          'stem' => [
            'label' => 'Stem',
            'type' => 'string',
            'required' => FALSE,
            'constraints' => ['options' => ['vocals', 'accompaniment']],
          ],
          'target' => [
            'label' => 'Target loudness',
            'type' => 'string',
            'default' => '-16 LUFS',
            'required' => FALSE,
          ],
          'output_format' => [
            'label' => 'Output format',
            'type' => 'string',
            'default' => 'mp3_44100_128',
            'required' => FALSE,
            'constraints' => ['options' => ['mp3_44100_128', 'wav_24000', 'flac_48000']],
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    if ($model_id === 'narrow') {
      $generalConfig['sample_rate']['constraints']['options'] = [16000, 48000];
      $generalConfig['output_format']['constraints']['options'] = ['mp3_44100_128', 'wav_24000'];
      return $generalConfig;
    }
    return $model_id === 'cleaner' ? $generalConfig : [];
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return ['cleaner' => 'Cleaner', 'narrow' => 'Narrow', 'isolator' => 'Isolator'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'audio_to_audio';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['audio_to_audio'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function audioToAudio(string|array|AudioToAudioInput $input, string $model_id, array $tags = []): AudioToAudioOutput {
    $name = $input instanceof AudioToAudioInput ? $input->getAudioFile()->getFilename() : '';
    if (str_contains($name, 'fail')) {
      throw new AiResponseErrorException('The test cleaner could not read the audio.');
    }
    $raw = ['model' => $model_id, 'configuration' => $this->configuration];
    if (str_contains($name, 'empty')) {
      return new AudioToAudioOutput([], $raw, []);
    }
    $rate = (int) ($this->configuration['sample_rate'] ?? 8000);
    // Only an asked for WAV is called WAV; anything else is called MP3.
    $wav = str_starts_with((string) ($this->configuration['output_format'] ?? ''), 'wav');
    [$mime, $extension] = $wav ? ['audio/wav', 'wav'] : ['audio/mpeg', 'mp3'];
    $files = [new AudioFile($this->tone(440, $rate), $mime, 'clean.' . $extension)];
    if (!empty($this->configuration['stem'])) {
      $files[] = new AudioFile($this->tone(220, $rate), $mime, 'rest.' . $extension);
    }
    return new AudioToAudioOutput($files, $raw, []);
  }

  /**
   * Generates a fifth of a second of a sine tone as 16-bit mono WAV.
   *
   * @param int $frequency
   *   The frequency in Hz.
   * @param int $rate
   *   The sample rate in Hz.
   *
   * @return string
   *   The WAV file.
   */
  private function tone(int $frequency, int $rate): string {
    $samples = '';
    $count = intdiv($rate, 5);
    for ($i = 0; $i < $count; $i++) {
      $samples .= pack('v', ((int) round(sin(2 * M_PI * $frequency * $i / $rate) * 8000)) & 0xFFFF);
    }
    return 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVE'
      . 'fmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
      . 'data' . pack('V', strlen($samples)) . $samples;
  }

}
