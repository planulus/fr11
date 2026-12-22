<?php

namespace Drupal\ai_automators\PluginBaseClasses;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInput;
use Drupal\ai_automators\PluginInterfaces\AiAutomatorTypeInterface;

/**
 * Helper function for audio to text.
 */
class AudioToText extends RuleBase implements AiAutomatorTypeInterface, ContainerFactoryPluginInterface {

  /**
   * {@inheritDoc}
   */
  public $title = 'LLM: Audio To Text';

  /**
   * {@inheritDoc}
   */
  protected string $llmType = 'speech_to_text';

  /**
   * The audio mime types that are handed to the speech to text provider.
   *
   * Drupal derives the mime type from the file extension, and the names it
   * uses are not always the ones a format is commonly called by. A .wav
   * upload becomes audio/x-wav rather than audio/wav, .m4a becomes audio/mp4
   * and .ogg becomes audio/ogg, so a list of the common names alone never
   * matched them. See \Drupal\Core\File\MimeType\MimeTypeMap.
   *
   * audio/wav is kept because a file whose mime type was set by something
   * other than Drupal's own guesser can still carry it.
   */
  const ALLOWED_AUDIO_MIME_TYPES = [
    'audio/aac',
    'audio/flac',
    'audio/mp4',
    'audio/mpeg',
    'audio/ogg',
    'audio/wav',
    'audio/webm',
    'audio/x-wav',
  ];

  /**
   * {@inheritDoc}
   */
  public function needsPrompt() {
    return FALSE;
  }

  /**
   * {@inheritDoc}
   */
  public function advancedMode() {
    return FALSE;
  }

  /**
   * {@inheritDoc}
   */
  public function placeholderText() {
    return "";
  }

  /**
   * {@inheritDoc}
   */
  public function allowedInputs() {
    return [
      'file',
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function generate(ContentEntityInterface $entity, FieldDefinitionInterface $fieldDefinition, array $automatorConfig) {
    $values = [];
    $instance = $this->prepareLlmInstance('speech_to_text', $automatorConfig);

    foreach ($entity->get($automatorConfig['base_field']) as $entityWrapper) {
      if ($entityWrapper->entity) {
        $fileEntity = $entityWrapper->entity;
        $mimeType = (string) $fileEntity->getMimeType();
        if (!in_array($mimeType, $this->allowedMimeTypes(), TRUE)) {
          // Passing over the file without a word is what made this hard to
          // spot: the target field simply stayed empty.
          if ($this->logger) {
            $this->logger->warning('AI Automator skipped the file %file on @field because its mime type @mime is not one of the audio types it handles: @allowed.', [
              '%file' => $fileEntity->getFilename(),
              '@field' => $fieldDefinition->getName(),
              '@mime' => $mimeType,
              '@allowed' => implode(', ', $this->allowedMimeTypes()),
            ]);
          }
          continue;
        }
        $input = new SpeechToTextInput(new AudioFile(file_get_contents($fileEntity->getFileUri()), $mimeType, $fileEntity->getFilename()));
        $response = $instance->speechToText($input, $automatorConfig['ai_model'], ['ai_automator_speech_to_text']);
        $values[] = $response->getNormalized();
      }
    }
    return $values;
  }

  /**
   * The audio mime types this rule hands to the provider.
   *
   * Override this to widen or narrow the list, for a provider that accepts
   * more formats or fewer.
   *
   * @return array
   *   The mime types to accept.
   */
  protected function allowedMimeTypes() {
    return static::ALLOWED_AUDIO_MIME_TYPES;
  }

  /**
   * {@inheritDoc}
   */
  public function verifyValue(ContentEntityInterface $entity, $value, FieldDefinitionInterface $fieldDefinition, array $automatorConfig) {
    // Should be a string.
    if (!is_string($value)) {
      return FALSE;
    }
    // Otherwise it is ok.
    return TRUE;
  }

  /**
   * {@inheritDoc}
   */
  public function storeValues(ContentEntityInterface $entity, array $values, FieldDefinitionInterface $fieldDefinition, array $automatorConfig) {
    // Then set the value.
    $entity->set($fieldDefinition->getName(), $values);
    return TRUE;
  }

}
