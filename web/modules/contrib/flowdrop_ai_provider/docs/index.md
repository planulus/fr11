# FlowDrop AI Provider

FlowDrop AI Provider connects [FlowDrop](https://www.drupal.org/project/flowdrop)
workflows to the [Drupal AI](https://www.drupal.org/project/ai) module. It adds
AI nodes to the FlowDrop editor, one per Drupal AI operation type, and runs
them through whatever provider and model the site has configured: a cloud API,
a local model, or anything else Drupal AI supports.

## Features

- **AI node processors.** 22 FlowDrop nodes covering chat, classification,
  decisions, question answering, embeddings, reranking, moderation,
  summarization, translation, and image, audio, speech and video operations.
  See [Text nodes](usage/text-nodes.md) and [Media nodes](usage/media-nodes.md).
- **Model selection.** Every node lists the models available for its operation
  type. Leave the model empty and the node uses the site default for that
  operation type, then the first available model.
- **AI Prompts.** The Chat node's system prompt can be typed in place or point
  to a reusable prompt entity from Drupal AI's prompt library.
- **AI Guardrails.** A Guardrails node runs a Drupal AI guardrail set against
  text in the middle of a workflow.
- **Chatbot integration.** A Drupal AI Chat Processor plugin lets the AI
  Chatbot block send messages to a FlowDrop workflow, with conversation memory
  and human-in-the-loop interrupts.
- **Reason node backend.** The module provides the Drupal AI implementation of
  FlowDrop's chat reasoner, so FlowDrop's Reason node can call tools.
- **No setup per node.** Node types install with the module. Nodes whose
  operation type has no configured provider are hidden from the editor.

## How it fits together

```mermaid
flowchart LR
    Editor[FlowDrop editor] --> Node[AI node]
    Node --> Processor[Node processor plugin]
    Processor --> ModelService[AiModelService]
    ModelService --> AI[Drupal AI provider manager]
    AI --> Provider[Configured provider and model]
    Provider --> Processor
    Processor --> Next[Next workflow node]
```

## Links

- Project page: <https://www.drupal.org/project/flowdrop_ai_provider>
- Issue queue: <https://www.drupal.org/project/issues/flowdrop_ai_provider>
- Source: <https://git.drupalcode.org/project/flowdrop_ai_provider>
