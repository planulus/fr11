# Usage overview

Open a workflow at `/admin/flowdrop/workflows`, find the AI nodes in the
editor sidebar (category **AI**; Session History is under **Memories**), drag
one onto the canvas and connect its ports.

## Ports and settings

Each node has two kinds of input:

- **Connectable** inputs are ports. Wire them from an upstream node's output.
- **Configurable** inputs are settings in the node's config panel. Some inputs
  are both, so you can type a value or wire one in.

Every AI node also returns `model` and `provider` outputs, so a later node can
log or branch on which model answered.

## The nodes

| Node | Plugin ID | Drupal AI operation | Page |
| --- | --- | --- | --- |
| Chat | `chat` | `chat` | [Text nodes](text-nodes.md#chat) |
| Simple Chat | `simple_chat` | `chat` | [Text nodes](text-nodes.md#simple-chat) |
| Summarize | `summarize` | `summarize` | [Text nodes](text-nodes.md#summarize) |
| Translate Text | `translate_text` | `translate_text` | [Text nodes](text-nodes.md#translate-text) |
| Text Classification | `text_classification` | `text_classification` | [Text nodes](text-nodes.md#text-classification) |
| Decision | `decision` | `decision` | [Text nodes](text-nodes.md#decision) |
| Extractive Question Answering | `extractive_question_answering` | `extractive_question_answering` | [Text nodes](text-nodes.md#extractive-question-answering) |
| Content Moderation | `moderation` | `moderation` | [Text nodes](text-nodes.md#content-moderation) |
| Embeddings | `embeddings` | `embeddings` | [Text nodes](text-nodes.md#embeddings) |
| Rerank | `rerank` | `rerank` | [Text nodes](text-nodes.md#rerank) |
| Text to Image | `text_to_image` | `text_to_image` | [Media nodes](media-nodes.md#text-to-image) |
| Image to Image | `image_to_image` | `image_to_image` | [Media nodes](media-nodes.md#image-to-image) |
| Image Classification | `image_classification` | `image_classification` | [Media nodes](media-nodes.md#image-classification) |
| Object Detection | `object_detection` | `object_detection` | [Media nodes](media-nodes.md#object-detection) |
| Image to Video | `image_to_video` | `image_to_video` | [Media nodes](media-nodes.md#image-to-video) |
| Image and Audio to Video | `image_and_audio_to_video` | `image_and_audio_to_video` | [Media nodes](media-nodes.md#image-and-audio-to-video) |
| Text to Speech | `text_to_speech` | `text_to_speech` | [Media nodes](media-nodes.md#text-to-speech) |
| Speech to Text | `speech_to_text` | `speech_to_text` | [Media nodes](media-nodes.md#speech-to-text) |
| Speech to Speech | `speech_to_speech` | `speech_to_speech` | [Media nodes](media-nodes.md#speech-to-speech) |
| Audio to Audio | `audio_to_audio` | `audio_to_audio` | [Media nodes](media-nodes.md#audio-to-audio) |
| AI Guardrails | `guardrails` | none | [Prompts and guardrails](prompts-and-guardrails.md#ai-guardrails-node) |
| Session History | `session_history` | none | [Chatbot integration](chatbot.md#session-history-node) |

Plugin IDs are namespaced in workflow config as
`flowdrop_ai_provider:<plugin id>`.

## Errors

A node throws, and the workflow takes its error path, when:

- a required input is empty;
- no model can be resolved (see [Configuration](../configuration.md));
- the selected model no longer exists;
- the provider call fails. The error is also logged to the
  `flowdrop_node_processor` channel.
