# FlowDrop AI Provider

Provides AI provider integration for FlowDrop workflows through the Drupal AI
module. Includes 22 node processors covering chat, classification, decisions,
question answering, embeddings, reranking, moderation, summarization,
translation, guardrails, session history, and speech, image, audio and video
operations.

For a full description of the module, visit the
[project page](https://www.drupal.org/project/flowdrop_ai_provider).

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/flowdrop_ai_provider).


## Table of contents

- Requirements
- Installation
- Configuration
- Node Processors
- Token usage and cost
- Services
- Security
- Maintainers


## Requirements

This module requires the following modules:

- [Drupal AI](https://www.drupal.org/project/ai) (^1.5), installed with AI Agents
- [AI Agents](https://www.drupal.org/project/ai_agents) (^1.3.2)
- [FlowDrop](https://www.drupal.org/project/flowdrop) (^2.7), with its
  submodules FlowDrop Node Type, FlowDrop Session and FlowDrop Interrupt

The optional submodule FlowDrop AI Provider Metering additionally requires
[AI Metering](https://www.drupal.org/project/ai_metering) (^1.1).

Drupal 11.3 or higher and PHP 8.2 or higher are required.


## Installation

Install as you would normally install a contributed Drupal module. For further
information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).


## Configuration

The module provides AI model configurations out of the box. Configure AI
providers at `/admin/config/ai/providers` through the Drupal AI module. Node
types are registered automatically at
`/admin/flowdrop/config/node-types`.


## Node Processors

Each processor is a `FlowDropNodeProcessor` plugin. All but AI Guardrails and
Session History integrate with a specific Drupal AI operation type.

| Processor | Plugin ID | Operation Type | Description |
|-----------|-----------|---------------|-------------|
| Chat | `chat` | `chat` | Conversational AI with multi-turn history and AI Prompt support |
| Simple Chat | `simple_chat` | `chat` | Chat with a plain text system prompt |
| Summarize | `summarize` | `summarize` | Summarize long text |
| Text Classification | `text_classification` | `text_classification` | Classify text into labels |
| Decision | `decision` | `decision` | Answer typed questions (true/false, choice, score) about a state with probabilities |
| Extractive Question Answering | `extractive_question_answering` | `extractive_question_answering` | Extract the answer to a question from a context passage |
| Rerank | `rerank` | `rerank` | Rerank documents by relevance to a query |
| Object Detection | `object_detection` | `object_detection` | Detect and locate objects in images |
| AI Guardrails | `guardrails` | none | Apply a Drupal AI guardrail set to text |
| Session History | `session_history` | none | Load the recent conversation of a FlowDrop session |
| Speech to Text | `speech_to_text` | `speech_to_text` | Transcribe audio to text |
| Text to Speech | `text_to_speech` | `text_to_speech` | Convert text to audio |
| Text to Image | `text_to_image` | `text_to_image` | Generate images from text prompts |
| Image to Image | `image_to_image` | `image_to_image` | Transform images (style transfer, enhancement) |
| Image Classification | `image_classification` | `image_classification` | Classify and identify image content |
| Image to Video | `image_to_video` | `image_to_video` | Generate video from images |
| Image and Audio to Video | `image_and_audio_to_video` | `image_and_audio_to_video` | Combine image and audio into video |
| Audio to Audio | `audio_to_audio` | `audio_to_audio` | Audio transformation |
| Speech to Speech | `speech_to_speech` | `speech_to_speech` | Speech transformation |
| Embeddings | `embeddings` | `embeddings` | Generate vector embeddings from text |
| Moderation | `moderation` | `moderation` | Content moderation for harmful material |
| Translate Text | `translate_text` | `translate_text` | Translate text between languages |

All processors automatically discover configured AI providers and models.
Model selection falls back from explicit configuration to the default model
for the operation type, then to the first available model.


## Token usage and cost

The Chat, Simple Chat and Decision processors return a `usage` object with
the token counts the provider reported (`input`, `output`, `total`,
`reasoning`, `cached`, `cache_write`; each is null when not reported). The processors tag
their provider calls with the FlowDrop run (`flowdrop`,
`flowdrop_workflow:<id>`, `flowdrop_execution:<id>`, `flowdrop_node:<id>`);
calls from the Reason node and from guardrail plugins carry no run tags.

The submodule `flowdrop_ai_provider_metering` adds `usage.cost`, an estimate in
USD priced with AI Metering, and groups the calls of one run in AI Metering.
Its run totals do not include calls from the Reason node or from the guardrail
plugins in the Guardrails node.

`tokens_used` on the Chat and Simple Chat outputs is deprecated in 2.2.0 and
removed in 3.0.0. Use `usage.total`.


## Services

### AiModelService (`flowdrop_ai_provider.model_service`)

Manages AI model discovery and caching. Provides methods to list available
models by operation type, resolve model configurations, and check provider
availability. Results are cached per request to avoid redundant provider
instantiation.

### SecureFileLoader (`flowdrop_ai_provider.secure_file_loader`)

Handles file and URL loading with security protections:

- **SSRF prevention**: Validates URL schemes, resolves hostnames, and blocks
  private/reserved IP ranges and cloud metadata endpoints.
- **Path traversal prevention**: Rejects `..` sequences, resolves paths with
  `realpath()`, and restricts access to Drupal's file directories
  (public://, private://, temporary://).
- **Timeouts**: Uses Guzzle HTTP client with 30s request timeout and 10s
  connect timeout.
- **Size limits**: Enforces a 50 MB maximum for both file reads and URL
  responses.


## Security

The module includes protections against common attack vectors:

- **SSRF**: All URL fetches go through `SecureFileLoader` which blocks
  private IPs, reserved ranges, and cloud metadata endpoints.
- **Path traversal**: File loads are restricted to Drupal's managed
  directories.
- **Role injection**: Chat history messages are validated against an allowlist
  (`user`, `assistant`) to prevent `system` role injection.
- **Return validation**: All file/URL load operations throw exceptions on
  failure instead of passing `false` to downstream code.


## Maintainers

- David Galeano - [gxleano](https://www.drupal.org/u/gxleano)


## Documentation

Full documentation is under [`docs/`](docs/) and published at
https://project.pages.drupalcode.org/flowdrop_ai_provider.
