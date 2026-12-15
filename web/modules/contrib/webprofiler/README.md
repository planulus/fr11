[[_TOC_]]

## Introduction

WebProfiler module extract, collect, store, and display profiling information for Drupal.

WebProfiler creates a profile file for every request containing all the collected information.
This information is then rendered on a toolbar on every HTML response and a dedicated back office dashboard.

WebProfiler replaces a lot of Drupal subsystems to collect profiling information, which can lead to some
performance issues. For this reason, WebProfiler must not be used in production.

## Installation

WebProfiler can be downloaded and installed like any other Drupal module.

## Collect time metrics

To enable the collection of time metrics, you need to add this line to the `settings.php` file:

```php
$settings['tracer_plugin'] = \Drupal\webprofiler\Plugin\Tracer\StopwatchTracer::class;
```

A better solution to trace Drupal internals is to use the `tracer` plugin to send
data to an external trace database like [Grafana Tempo](https://grafana.com/oss/tempo/). You can
find more information on [this](https://www.youtube.com/watch?v=6UKIbbbflAs) YouTube video.

## Configuration

After enabling the module, only some widgets are displayed; you can enable all the others on the
WebProfiler settings page (`/admin/config/development/devel/webprofiler`).

## Disable custom error handler

WebProfiler uses a custom error handler to collect errors and exceptions like Symfony does. You may
need to deactivate it if you are using a custom error handler in your project or if you are using a
module that does it (like [Ignition Error Pages](https://www.drupal.org/project/ignition)).

To deactivate the custom error handler, you need to add this line to the `settings.php` file:

```php
$settings['webprofiler_error_page_disabled'] = TRUE;
```

Remember to clear the cache.

## Choose a different folder to store profiles

Profiles are stored in the `profiler` folder under the public's files directory. You can change this folder by setting
the `webprofiler.file_profiler_storage_dns` parameter in a services file, like:

```yml
parameters:
  webprofiler.file_profiler_storage_dns: 'file:/tmp/profiler'
```

## Profile pages with an AI agent

The WebProfiler Tool submodule (`webprofiler_tool`) exposes profiles as [Tool API](https://www.drupal.org/project/tool)
tools. Agents call them through the AI module (Tool AI Connector), through MCP Server (Tool Bridge), or with
`drush tool:run`. Install `drupal/tool` and enable the submodule:

```bash
composer require 'drupal/tool:^1.0@beta'
drush en webprofiler_tool
```

Every tool requires the `access webprofiler` permission, because profiles contain request headers, cookies and session
data. The agent runs as a Drupal account that holds it.

To call the tools from an MCP client, install `drupal/mcp_server_tool_bridge` and enable `mcp_server_tool_bridge`. The
submodule ships one MCP tool configuration per tool, so every tool is available at the `/mcp` endpoint, prefixed with
`tool_api__`, to accounts with the `access mcp server` permission. Disable a tool at
`/admin/config/services/mcp-server/tools`.

| Tool                               | What it does                                                                            |
| ---------------------------------- | --------------------------------------------------------------------------------------- |
| `webprofiler_list_collectors`      | Lists the data collectors and whether each one is enabled.                              |
| `webprofiler_configure_collectors` | Enables or disables collectors, from the next request on.                               |
| `webprofiler_find_profiles`        | Finds profiles by URL, HTTP method, status code and time range, most recent first.      |
| `webprofiler_profile_summary`      | Returns the request and the headline metrics of each collector for one profile.         |
| `webprofiler_collector_data`       | Returns the data of one collector, with long lists paged.                               |
| `webprofiler_database_queries`     | Lists the queries of a profile, slowest first, and the queries that ran more than once. |
| `webprofiler_explain_query`        | Runs `EXPLAIN` for one `SELECT` query of a profile.                                     |

To answer "why is `/node/1` slow?", an agent:

1. Enables the collectors it needs, such as `database`, `cache` and `time`.
2. Loads `/node/1` in a browser and reads the profile token from the `X-Debug-Token` response header. Sub-requests of
   the page have their own profiles, listed in the summary of the page.
3. Reads the summary of the profile, then the data of the collectors that stand out.

The `time` collector only reports durations when time metrics are collected (see above). The `frontend` metrics are
available once the browser has reported navigation timing and Core Web Vitals for the page.

Collectors that provide data to the tools implement `Drupal\webprofiler\DataCollector\StructuredDataCollectorInterface`.

## Export database queries

WebProfiler can export database queries to a file using a Drush command:

```bash
drush webprofiler:export-database-data <token> <output_folder>
```

The CSV file generated is tab-separated and contains the following columns:

- Query: the SQL query.
- Database: the database connection name.
- Target: the target of the query.
- Time: the time spent executing the query.
- Caller class: the class that called the query.
- Caller function: the function that called the query.
