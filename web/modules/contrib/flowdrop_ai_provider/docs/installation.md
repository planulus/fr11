# Installation

## Requirements

From `composer.json` and `flowdrop_ai_provider.info.yml`:

| Requirement | Version |
| --- | --- |
| PHP | 8.2 or later |
| Drupal core | 11.3 or later |
| [FlowDrop](https://www.drupal.org/project/flowdrop) | `^2.7` |
| [AI Agents](https://www.drupal.org/project/ai_agents) | `^1.3.2` |
| [Drupal AI](https://www.drupal.org/project/ai) | installed with AI Agents |

The module enables these Drupal modules as dependencies: `ai`, `ai_agents`,
`flowdrop`, `flowdrop_node_type`, `flowdrop_session` and
`flowdrop_interrupt`.

You also need at least one Drupal AI provider module, for example
[OpenAI Provider](https://www.drupal.org/project/ai_provider_openai),
[Anthropic Provider](https://www.drupal.org/project/ai_provider_anthropic)
or [Ollama Provider](https://www.drupal.org/project/ai_provider_ollama).

## Install

```bash
composer require drupal/flowdrop_ai_provider
drush pm:enable flowdrop_ai_provider
drush cache:rebuild
```

Installing the module creates:

- one FlowDrop node type per AI node, listed at
  `/admin/flowdrop/config/node-types`;
- the **FlowDrop Workflow Prompt** prompt type (`flowdrop`) in Drupal AI's
  prompt library.

## Updating

Run database updates after every update of the module:

```bash
drush updatedb
```

Update hooks add the node types that newer releases ship and migrate the
settings of existing ones. A site still on an older FlowDrop must update
FlowDrop first; see `CHANGELOG.md` for the minimum version per release.
