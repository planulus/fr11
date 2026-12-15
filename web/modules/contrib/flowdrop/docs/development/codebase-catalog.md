# fddo codebase catalog

Generated 2026-07-27 by a multi-agent audit (double-blind per-module inventory,
3-lens adversarial verification of dead-candidates, completeness + spot-check audits).
Method and evidence: `.claude/plans/codebase-catalog-dead-code.md` and `.claude/plans/catalog/`.
Cross-module synthesis (layering verification, per-module verdicts, questionable-unit
recommendations): `.claude/plans/catalog/synthesis.md`.

Tiers: 

- **essential** = live execution path (editor API, workflow run, triggers, jobs).
- **supporting** = admin UX / diagnostics / extension points that earn their keep.
- **questionable** = reachable but low/no apparent value — needs a product decision.

Units tagged **[demo]** exist primarily to demonstrate or sample the system (showcase
workflows, illustrative nodes, manual try-out pages) rather than to serve a production
need — even where the unit itself is not named or documented as such.

Units the audit confirmed dead were deleted in the 2026-07-27 cleanup pass and are no
longer listed here; see UPGRADE.md "1.x to 2.0.0" for migration notes.


## flowdrop_root

The root `flowdrop` module is the framework kernel of the FlowDrop visual workflow engine: it defines the two plugin systems everything else builds on (FlowDropNodeProcessor and ExpressionEvaluator plugin managers plus their PHP attributes and base class/interface hierarchy), the shared execution DTOs (Data/Output/ParameterBag/ExecutionContextDTO/ValidationResult, JsApi Workflow/Node/Edge shapes, NodeMetadata, Tool and Reason DTOs), cross-module service boundaries (ChatReasonerInterface with a Null default, JsonPathServiceInterface, ToolInvokerInterface — implemented/overridden by submodules o


## Summary

| Module | Units | Essential | Supporting | Questionable |
|---|---:|---:|---:|---:|
| flowdrop_root | 51 | 35 | 14 | 2 |
| flowdrop_runtime | 84 | 63 | 21 | 0 |
| flowdrop_interrupt | 71 | 57 | 12 | 2 |
| flowdrop_workflow | 46 | 29 | 17 | 0 |
| flowdrop_trigger | 72 | 49 | 23 | 0 |
| flowdrop_stategraph | 40 | 30 | 9 | 1 |
| flowdrop_node_processor | 49 | 43 | 5 | 1 |
| flowdrop_memory | 32 | 23 | 8 | 1 |
| flowdrop_session | 43 | 35 | 6 | 2 |
| flowdrop_node_type | 31 | 16 | 14 | 1 |
| flowdrop_workflow_executor | 28 | 28 | 0 | 0 |
| flowdrop_pipeline | 40 | 20 | 20 | 0 |
| flowdrop_orchestration | 21 | 20 | 1 | 0 |
| flowdrop_job | 26 | 9 | 16 | 1 |
| flowdrop_chat | 19 | 13 | 6 | 0 |
| flowdrop_node_category | 14 | 9 | 5 | 0 |
| flowdrop_orchestration_connector | 9 | 8 | 1 | 0 |
| flowdrop_playground | 17 | 6 | 11 | 0 |
| flowdrop_ui_components | 29 | 9 | 20 | 0 |
| **Total** | **723** | **503** | **209** | **11** |


| Unit | Kind | Tier | File |
|---|---|---|---|
| flowdrop.info.yml (module definition) | config | essential | `flowdrop.info.yml` |
| flowdrop.permissions.yml (administer flowdrop / configuration / truste | config | essential | `flowdrop.permissions.yml` |
| flowdrop.services.yml | config | essential | `flowdrop.services.yml` |
| ApiResponseTrait (shared JSON API response helper) | controller | essential | `src/Controller/Api/ApiResponseTrait.php` |
| ConfigEdit DTOs: ConfigEdit, ConfigEditApiEndpoints, ExternalEditLink, | dto | essential | `src/DTO/ConfigEdit/ConfigEdit.php` |
| Core execution DTOs: Data, Output, ParameterBag, ExecutionContextDTO,  | dto | essential | `src/DTO/Data.php` |
| JsApi DTOs: Workflow, Node, Edge (editor graph shape) | dto | essential | `src/DTO/JsApi/Workflow.php` |
| NodeMetadata DTOs: NodeMetadata, NodeMetadataBuilder, NodePort | dto | essential | `src/DTO/NodeMetadata/NodeMetadata.php` |
| Reason DTOs: ReasonRequest, ReasonResult, ReasonMessage, ModelChoices, | dto | essential | `src/DTO/Reason/ReasonRequest.php` |
| Tool DTOs: ToolBinding, ToolName, ToolResult, ToolCollection (+ interf | dto | essential | `src/DTO/Tool/ToolCollection.php` |
| Validation DTOs (ValidationResult, ValidationError, ValidationWarning) | dto | essential | `src/DTO/ValidationResult.php` |
| flowdrop_update_10001 / flowdrop_update_10002 (executor-plugin namespa | hook | essential | `flowdrop.install` |
| Constants: Permissions, ReservedName, EdgeKeys | other | essential | `src/Constants/Permissions.php` |
| Exception hierarchy: FlowDropException, NodeProcessingException, Retry | other | essential | `src/Exception/FlowDropException.php` |
| Utilities: NodeAnchor, GatewayBranches, PortExposure, EdgePortClassifi | other | essential | `src/Utility/NodeAnchor.php` |
| Utility helpers (BranchActivation, Duration, EdgePortClassifier, Gatew | other | essential | `src/Utility/PortExposure.php` |
| AbstractFlowDropNodeProcessor (base class for all processors) | plugin | essential | `src/Plugin/FlowDropNodeProcessor/AbstractFlowDropNodeProcessor.php` |
| ExpressionEvaluator attribute | plugin | essential | `src/Attribute/ExpressionEvaluator.php` |
| ExpressionEvaluator plugins: TwigEvaluator, PropertyPathEvaluator, Exp | plugin | essential | `src/Plugin/ExpressionEvaluator/TwigEvaluator.php` |
| ExpressionEvaluatorInterface | plugin | essential | `src/Plugin/ExpressionEvaluator/ExpressionEvaluatorInterface.php` |
| ExpressionLanguageEvaluator (id: expression_language) | plugin | essential | `src/Plugin/ExpressionEvaluator/ExpressionLanguageEvaluator.php` |
| FlowDropNodeProcessor attribute (plugin discovery attribute) | plugin | essential | `src/Attribute/FlowDropNodeProcessor.php` |
| FlowDropNodeProcessorInterface + NodeExecutorInterface (processor cont | plugin | essential | `src/Plugin/FlowDropNodeProcessor/FlowDropNodeProcessorInterface.php` |
| Processor capability/marker interfaces (Trigger, Start, Terminal, Bran | plugin | essential | `src/Plugin/FlowDropNodeProcessor/TriggerNodeProcessorInterface.php` |
| Processor traits: ToolsAwareTrait, DynamicPortTrait | plugin | essential | `src/Plugin/FlowDropNodeProcessor/ToolsAwareTrait.php` |
| PropertyPathEvaluator (id: property_path) | plugin | essential | `src/Plugin/ExpressionEvaluator/PropertyPathEvaluator.php` |
| JsonPathServiceInterface (JSONPath boundary) | service | essential | `src/Service/JsonPath/JsonPathServiceInterface.php` |
| Reasoning boundary (ChatReasonerInterface + NullChatReasoner) | service | essential | `src/Service/Reasoning/ChatReasonerInterface.php` |
| ToolInvokerInterface (tool invocation boundary) | service | essential | `src/Service/Tool/ToolInvokerInterface.php` |
| flowdrop.chat_reasoner (NullChatReasoner + ChatReasonerInterface bound | service | essential | `src/Service/Reasoning/NullChatReasoner.php` |
| flowdrop.entity_serializer (EntitySerializer) | service | essential | `src/Service/EntitySerializer.php` |
| flowdrop.expression_evaluator_plugin_manager (ExpressionEvaluatorPlugi | service | essential | `src/Service/ExpressionEvaluatorPluginManager.php` |
| flowdrop.node_processor_plugin_manager (FlowDropNodeProcessorPluginMan | service | essential | `src/Service/FlowDropNodeProcessorPluginManager.php` |
| flowdrop.schema_form_builder (FlowDropSchemaFormBuilder + interface) | service | essential | `src/Service/FlowDropSchemaFormBuilder.php` |
| flowdrop.trusted_publisher_resolver (TrustedPublisherResolver + interf | service | essential | `src/Service/Bundle/TrustedPublisherResolver.php` |
| flowdrop.libraries.yml (toolbar, mdi-webfont, vanilla-icon-picker, ico | config | supporting | `flowdrop.libraries.yml` |
| flowdrop.links.menu.yml + flowdrop.links.action.yml | config | supporting | `flowdrop.links.menu.yml` |
| flowdrop.routing.yml | config | supporting | `flowdrop.routing.yml` |
| mkdocs.yml (documentation site config) | config | supporting | `mkdocs.yml` |
| FlowDropDashboardController | controller | supporting | `src/Controller/FlowDropDashboardController.php` |
| FlowDropTrustedPublisher config entity (+ interface, list builder, for | entity | supporting | `src/Entity/FlowDropTrustedPublisher.php` |
| flowdrop.route_subscriber (RouteSubscriber — admin theme for /admin/fl | event | supporting | `src/Routing/RouteSubscriber.php` |
| FlowDropSettingsForm (flowdrop.settings route) | form | supporting | `src/Form/FlowDropSettingsForm.php` |
| FlowDropHooks (toolbar, page_attachments, flowdrop_node_processor_info | hook | supporting | `src/Hook/FlowDropHooks.php` |
| icon-picker.js (Drupal behavior enhancing icon textfields) | js | supporting | `js/icon-picker.js` |
| ListBuilder traits: FlowDropListBuilderTrait, ListBuilderRequestTrait | other | supporting | `src/ListBuilder/FlowDropListBuilderTrait.php` |
| flowdrop.dashboard / flowdrop.config / flowdrop.structure -> FlowDropD | route | supporting | `src/Controller/FlowDropDashboardController.php` |
| flowdrop.routing.yml (dashboard/config/structure/settings) | route | supporting | `flowdrop.routing.yml` |
| Workflow-bundle transport: BundleCanonicalizer, BundleSigner, BundleVe | service | supporting | `src/Service/Bundle/BundleVerifier.php` |
| flowdrop.module (empty hook file) | hook | questionable | `flowdrop.module` |
| Constants: PortDirection | other | questionable | `src/Constants/PortDirection.php` |

## flowdrop_runtime

Runtime execution engine for FlowDrop workflows. It compiles a workflow definition into a dependency/execution graph (WorkflowCompiler), executes nodes via NodeRuntimeService and three orchestrator strategies (synchronous direct, synchronous pipeline-based, asynchronous queue-based), persists execution state as flowdrop_workflow_snapshot entities to support pause/resume and interrupt handling, projects tool_availability edges into tool collections for agent nodes, resolves node parameters/port exposure, and publishes real-time execution status through a snake_case JSON polling API (StatusTrack

| Unit | Kind | Tier | File |
|---|---|---|---|
| config/install in_memory pipeline bundle | config | essential | `modules/flowdrop_runtime/config/install/flowdrop_pipeline.flowdrop_pipeline_type.in_memory.yml` |
| flowdrop_runtime.info.yml | config | essential | `modules/flowdrop_runtime/flowdrop_runtime.info.yml` |
| flowdrop_runtime.permissions.yml | config | essential | `modules/flowdrop_runtime/flowdrop_runtime.permissions.yml` |
| flowdrop_runtime.routing.yml | config | essential | `modules/flowdrop_runtime/flowdrop_runtime.routing.yml` |
| flowdrop_runtime.services.yml | config | essential | `modules/flowdrop_runtime/flowdrop_runtime.services.yml` |
| Compiler DTOs (CompiledWorkflow, DependencyGraph, DependencyEdge, Depe | dto | essential | `modules/flowdrop_runtime/src/DTO/Compiler/CompiledWorkflow.php` |
| Compiler DTOs (CompiledWorkflow, DependencyGraph, DependencyNode, Depe | dto | essential | `modules/flowdrop_runtime/src/DTO/Compiler/DependencyGraph.php` |
| Constants (ExecutionStatus, Permissions) | dto | essential | `modules/flowdrop_runtime/src/Constants/Permissions.php` |
| RealTime DTOs (RealTimeEvent) | dto | essential | `modules/flowdrop_runtime/src/DTO/RealTime/RealTimeEvent.php` |
| Runtime DTOs (NodeExecutionContext, NodeExecutionResult) | dto | essential | `modules/flowdrop_runtime/src/DTO/Runtime/NodeExecutionContext.php` |
| ValidationResult (Snapshot) | dto | essential | `modules/flowdrop_runtime/src/DTO/Snapshot/ValidationResult.php` |
| FlowDropWorkflowSnapshot (+ interface) | entity | essential | `modules/flowdrop_runtime/src/Entity/FlowDropWorkflowSnapshot.php` |
| Execution lifecycle events (JobCompletedEvent, JobInterruptCaughtEvent | event | essential | `modules/flowdrop_runtime/src/Event/PipelineCompletedEvent.php` |
| JobCompletedEvent | event | essential | `modules/flowdrop_runtime/src/Event/JobCompletedEvent.php` |
| JobInterruptCaughtEvent | event | essential | `modules/flowdrop_runtime/src/Event/JobInterruptCaughtEvent.php` |
| PipelineSignalPollEvent | event | essential | `modules/flowdrop_runtime/src/Event/PipelineSignalPollEvent.php` |
| PlaygroundContext | event | essential | `modules/flowdrop_runtime/src/Event/PlaygroundContext.php` |
| WorkflowExecutionForm | form | essential | `modules/flowdrop_runtime/src/Form/WorkflowExecutionForm.php` |
| RuntimeHooks (hook_help, hook_cron snapshot cleanup) | hook | essential | `modules/flowdrop_runtime/src/Hook/RuntimeHooks.php` |
| flowdrop_runtime.install (install/uninstall, update_10001-10004, requi | hook | essential | `modules/flowdrop_runtime/flowdrop_runtime.install` |
| flowdrop_runtime.module (hook_entity_base_field_info) | hook | essential | `modules/flowdrop_runtime/flowdrop_runtime.module` |
| Constants/ExecutionStatus | other | essential | `modules/flowdrop_runtime/src/Constants/ExecutionStatus.php` |
| Constants/Permissions | other | essential | `modules/flowdrop_runtime/src/Constants/Permissions.php` |
| DataFlowException | other | essential | `modules/flowdrop_runtime/src/Exception/DataFlowException.php` |
| Exception hierarchy (RuntimeException, OrchestrationException, Compila | other | essential | `modules/flowdrop_runtime/src/Exception/RuntimeException.php` |
| Thrown exception types (CompilationException, OrchestrationException,  | other | essential | `modules/flowdrop_runtime/src/Exception/CompilationException.php` |
| AsynchronousOrchestratorPlugin (id: asynchronous) | plugin | essential | `modules/flowdrop_runtime/src/Plugin/Orchestrator/AsynchronousOrchestratorPlugin.php` |
| JsonPathEvaluator (ExpressionEvaluator plugin) | plugin | essential | `modules/flowdrop_runtime/src/Plugin/ExpressionEvaluator/JsonPathEvaluator.php` |
| PipelineExecutionWorker (QueueWorker flowdrop_runtime_pipeline_executi | plugin | essential | `modules/flowdrop_runtime/src/Plugin/QueueWorker/PipelineExecutionWorker.php` |
| SynchronousOrchestratorPlugin (id: synchronous) | plugin | essential | `modules/flowdrop_runtime/src/Plugin/Orchestrator/SynchronousOrchestratorPlugin.php` |
| SynchronousPipelineOrchestratorPlugin (id: synchronous_pipeline) | plugin | essential | `modules/flowdrop_runtime/src/Plugin/Orchestrator/SynchronousPipelineOrchestratorPlugin.php` |
| AbstractOrchestratorBase | service | essential | `modules/flowdrop_runtime/src/Service/Orchestrator/AbstractOrchestratorBase.php` |
| AsynchronousOrchestrator | service | essential | `modules/flowdrop_runtime/src/Service/Orchestrator/AsynchronousOrchestrator.php` |
| DrupalJobStorage (+JobStorageInterface) | service | essential | `modules/flowdrop_runtime/src/Service/Storage/DrupalJobStorage.php` |
| EntitySnapshotStorage | service | essential | `modules/flowdrop_runtime/src/Service/WorkflowState/EntitySnapshotStorage.php` |
| EventBroadcaster | service | essential | `modules/flowdrop_runtime/src/Service/RealTime/EventBroadcaster.php` |
| ExecutionContext | service | essential | `modules/flowdrop_runtime/src/Service/Runtime/ExecutionContext.php` |
| FlowDropWorkflowSnapshotAccessControlHandler | service | essential | `modules/flowdrop_runtime/src/FlowDropWorkflowSnapshotAccessControlHandler.php` |
| FlowdropRuntimeServiceProvider | service | essential | `modules/flowdrop_runtime/src/FlowdropRuntimeServiceProvider.php` |
| InMemoryPipelineStorage (+InMemoryPipeline) | service | essential | `modules/flowdrop_runtime/src/Service/Storage/InMemoryPipelineStorage.php` |
| InterruptCancellationDispatcher | service | essential | `modules/flowdrop_runtime/src/Service/Runtime/InterruptCancellationDispatcher.php` |
| JsonPathService | service | essential | `modules/flowdrop_runtime/src/Service/JsonPath/JsonPathService.php` |
| Logging: FilteredLoggerChannelFactory, FilteredLoggerChannel, Executio | service | essential | `modules/flowdrop_runtime/src/Service/Logging/FilteredLoggerChannelFactory.php` |
| NodeRuntimeService (+ interface) | service | essential | `modules/flowdrop_runtime/src/Service/Runtime/NodeRuntimeService.php` |
| Orchestrator contracts (PipelineExecutorInterface, PipelineAwareOrches | service | essential | `modules/flowdrop_runtime/src/Service/Orchestrator/PipelineExecutorInterface.php` |
| Orchestrator traits (InterruptHandlingTrait, JobSkippingTrait, Pipelin | service | essential | `modules/flowdrop_runtime/src/Service/Orchestrator/InterruptHandlingTrait.php` |
| ParameterResolver (+ interface) | service | essential | `modules/flowdrop_runtime/src/Service/ParameterResolver.php` |
| Pipeline/Job storage layer (DrupalPipelineStorage, DrupalJobStorage, I | service | essential | `modules/flowdrop_runtime/src/Service/Storage/DrupalPipelineStorage.php` |
| PipelineExecutorResolver | service | essential | `modules/flowdrop_runtime/src/Service/Orchestrator/PipelineExecutorResolver.php` |
| PipelineStorageRegistry (+ interface) | service | essential | `modules/flowdrop_runtime/src/Service/Storage/PipelineStorageRegistry.php` |
| RealTime services (RealTimeManager + interface, EventBroadcaster) | service | essential | `modules/flowdrop_runtime/src/Service/RealTime/RealTimeManager.php` |
| RegisterPipelineStoragesPass | service | essential | `modules/flowdrop_runtime/src/DependencyInjection/Compiler/RegisterPipelineStoragesPass.php` |
| ScopedToolInvoker | service | essential | `modules/flowdrop_runtime/src/Service/Runtime/ScopedToolInvoker.php` |
| SynchronousOrchestrator | service | essential | `modules/flowdrop_runtime/src/Service/Orchestrator/SynchronousOrchestrator.php` |
| SynchronousPipelineOrchestrator | service | essential | `modules/flowdrop_runtime/src/Service/Orchestrator/SynchronousPipelineOrchestrator.php` |
| Tool wiring: ToolProjector, ScopedToolInvoker, ToolParameterScope (+ T | service | essential | `modules/flowdrop_runtime/src/Service/Runtime/ToolProjector.php` |
| ToolConsumerValidator (+ interface) | service | essential | `modules/flowdrop_runtime/src/Service/Compiler/ToolConsumerValidator.php` |
| ToolGraphFlattener (+ interface) | service | essential | `modules/flowdrop_runtime/src/Service/Tool/ToolGraphFlattener.php` |
| ToolParameterScope | service | essential | `modules/flowdrop_runtime/src/Service/Runtime/ToolParameterScope.php` |
| WorkflowCompiler (+ interface) | service | essential | `modules/flowdrop_runtime/src/Service/Compiler/WorkflowCompiler.php` |
| WorkflowStateManager (+ interface) and EntitySnapshotStorage | service | essential | `modules/flowdrop_runtime/src/Service/WorkflowState/WorkflowStateManager.php` |
| config/install/flowdrop_runtime.settings.yml | config | supporting | `modules/flowdrop_runtime/config/install/flowdrop_runtime.settings.yml` |
| config/schema/flowdrop_runtime.schema.yml | config | supporting | `modules/flowdrop_runtime/config/schema/flowdrop_runtime.schema.yml` |
| flowdrop_runtime.libraries.yml (pipeline-monitor) | config | supporting | `modules/flowdrop_runtime/flowdrop_runtime.libraries.yml` |
| flowdrop_runtime.links.menu.yml | config | supporting | `modules/flowdrop_runtime/flowdrop_runtime.links.menu.yml` |
| ExecutionController (overview) | controller | supporting | `modules/flowdrop_runtime/src/Controller/ExecutionController.php` |
| SnapshotApiController (snapshot REST API) | controller | supporting | `modules/flowdrop_runtime/src/Controller/Api/SnapshotApiController.php` |
| SnapshotController (admin view page) | controller | supporting | `modules/flowdrop_runtime/src/Controller/SnapshotController.php` |
| LogVerbosity | dto | supporting | `modules/flowdrop_runtime/src/DTO/LogVerbosity.php` |
| MonitoringStartedEvent | event | supporting | `modules/flowdrop_runtime/src/Event/MonitoringStartedEvent.php` |
| Orchestrator lifecycle events (NodePreExecute, NodePostExecute, NodeSk | event | supporting | `modules/flowdrop_runtime/src/Event/NodePreExecuteEvent.php` |
| RealTimeBroadcastEvent | event | supporting | `modules/flowdrop_runtime/src/Event/RealTimeBroadcastEvent.php` |
| Form traits (WorkflowExecutionDataAccessTrait, WorkflowExecutionPipeli | form | supporting | `modules/flowdrop_runtime/src/Form/Trait/WorkflowExecutionPipelineTrait.php` |
| PipelineExecutionForm | form | supporting | `modules/flowdrop_runtime/src/Form/PipelineExecutionForm.php` |
| PipelineInteractionForm | form | supporting | `modules/flowdrop_runtime/src/Form/PipelineInteractionForm.php` |
| SnapshotCleanupForm | form | supporting | `modules/flowdrop_runtime/src/Form/SnapshotCleanupForm.php` |
| WorkflowExecutionDataAccessTrait | form | supporting | `modules/flowdrop_runtime/src/Form/Trait/WorkflowExecutionDataAccessTrait.php` |
| WorkflowSnapshotFilterForm | form | supporting | `modules/flowdrop_runtime/src/Form/WorkflowSnapshotFilterForm.php` |
| pipeline-monitor.js | js | supporting | `modules/flowdrop_runtime/js/pipeline-monitor.js` |
| ExecutionLogger (+ExecutionLoggerInterface) | service | supporting | `modules/flowdrop_runtime/src/Service/Logging/ExecutionLogger.php` |
| FlowDropWorkflowSnapshotListBuilder | service | supporting | `modules/flowdrop_runtime/src/FlowDropWorkflowSnapshotListBuilder.php` |

## flowdrop_interrupt

Human-in-the-loop interrupt system for FlowDrop workflows. It lets a running pipeline pause and wait for external input — user confirmations, choices, free text, or JSON-schema forms — and also implements timing gates (delay, schedule, rate-limit) and inward pipeline signals (cancel/pause/resume). Core pieces: a FlowDropInterrupt content entity persisting interrupt state; an InterruptRequiredException/ExecutionStamp contract that node processors throw and the runtime orchestrator catches; a message bus (typed messages + tagged handlers, validated by a compiler pass) that turns caught interrupt

| Unit | Kind | Tier | File |
|---|---|---|---|
| Shipped node types + categories (7 node types, 2 categories) | config | essential | `modules/flowdrop_interrupt/config/install/flowdrop_node_type.flowdrop_node_type.confirmation.yml` |
| Shipped timing node types (delay, schedule, rate_limit) | config | essential | `modules/flowdrop_interrupt/config/install/flowdrop_node_type.flowdrop_node_type.delay.yml` |
| flowdrop_interrupt.info.yml | config | essential | `modules/flowdrop_interrupt/flowdrop_interrupt.info.yml` |
| flowdrop_interrupt.permissions.yml | config | essential | `modules/flowdrop_interrupt/flowdrop_interrupt.permissions.yml` |
| flowdrop_interrupt.services.yml | config | essential | `modules/flowdrop_interrupt/flowdrop_interrupt.services.yml` |
| flowdrop_interrupt.settings + config schema | config | essential | `modules/flowdrop_interrupt/config/install/flowdrop_interrupt.settings.yml` |
| InterruptApiController (6 REST routes: get/resolve/cancel, session/pip | controller | essential | `modules/flowdrop_interrupt/src/Controller/InterruptApiController.php` |
| PipelineSignalController (cancel/pause/resume signal routes + access c | controller | essential | `modules/flowdrop_interrupt/src/Controller/PipelineSignalController.php` |
| ExecutionStamp | dto | essential | `modules/flowdrop_interrupt/src/DTO/ExecutionStamp.php` |
| Interrupt message shapes (InterruptMessageInterface, AbstractInterrupt | dto | essential | `modules/flowdrop_interrupt/src/Message/InterruptMessageInterface.php` |
| Interrupt messages (Abstract + Hitl/Timer/Linked/InwardSignal + interf | dto | essential | `modules/flowdrop_interrupt/src/Message/AbstractInterruptMessage.php` |
| InterruptCreationData | dto | essential | `modules/flowdrop_interrupt/src/DTO/InterruptCreationData.php` |
| InterruptState | dto | essential | `modules/flowdrop_interrupt/src/DTO/InterruptState.php` |
| FlowDropInterrupt entity type | entity | essential | `modules/flowdrop_interrupt/src/Entity/FlowDropInterrupt.php` |
| BudgetPauseSignalSubscriber | event | essential | `modules/flowdrop_interrupt/src/EventSubscriber/BudgetPauseSignalSubscriber.php` |
| Interrupt lifecycle events (Created/Resolved/Cancelled/Expired) | event | essential | `modules/flowdrop_interrupt/src/Event/InterruptResolvedEvent.php` |
| InterruptCreatedEvent | event | essential | `modules/flowdrop_interrupt/src/Event/InterruptCreatedEvent.php` |
| InterruptResolvedSubscriber | event | essential | `modules/flowdrop_interrupt/src/EventSubscriber/InterruptResolvedSubscriber.php` |
| JobInterruptCaughtSubscriber | event | essential | `modules/flowdrop_interrupt/src/EventSubscriber/JobInterruptCaughtSubscriber.php` |
| LinkedInterruptResolvedSubscriber | event | essential | `modules/flowdrop_interrupt/src/EventSubscriber/LinkedInterruptResolvedSubscriber.php` |
| PipelineSignalPollSubscriber | event | essential | `modules/flowdrop_interrupt/src/EventSubscriber/PipelineSignalPollSubscriber.php` |
| SessionInterruptResolvedSubscriber | event | essential | `modules/flowdrop_interrupt/src/EventSubscriber/SessionInterruptResolvedSubscriber.php` |
| CronHooks (hook_cron) | hook | essential | `modules/flowdrop_interrupt/src/Hook/CronHooks.php` |
| flowdrop_interrupt.install (install/uninstall + update_10001-10004) | hook | essential | `modules/flowdrop_interrupt/flowdrop_interrupt.install` |
| flowdrop_interrupt.post_update.php (2 backfills) | hook | essential | `modules/flowdrop_interrupt/flowdrop_interrupt.post_update.php` |
| Constants\Permissions | other | essential | `modules/flowdrop_interrupt/src/Constants/Permissions.php` |
| Enums: InterruptType / InterruptStatus / InterruptDirection | other | essential | `modules/flowdrop_interrupt/src/Enum/InterruptType.php` |
| FlowDropInterruptAccessControlHandler | other | essential | `modules/flowdrop_interrupt/src/Access/FlowDropInterruptAccessControlHandler.php` |
| FlowDropInterruptHandler attribute | other | essential | `modules/flowdrop_interrupt/src/Attribute/FlowDropInterruptHandler.php` |
| InterruptDirection enum | other | essential | `modules/flowdrop_interrupt/src/Enum/InterruptDirection.php` |
| InterruptRequiredException | other | essential | `modules/flowdrop_interrupt/src/Exception/InterruptRequiredException.php` |
| InterruptStatus enum | other | essential | `modules/flowdrop_interrupt/src/Enum/InterruptStatus.php` |
| AbstractTimerNode (shared base for Delay/Schedule) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/FlowDropNodeProcessor/AbstractTimerNode.php` |
| ChoiceNode processor (id: choice_input) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/FlowDropNodeProcessor/ChoiceNode.php` |
| ConfirmationNode processor (id: confirmation) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/FlowDropNodeProcessor/ConfirmationNode.php` |
| DelayNode processor (id: delay) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/FlowDropNodeProcessor/DelayNode.php` |
| FormInputNode processor (id: form_input) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/FlowDropNodeProcessor/FormInputNode.php` |
| InterruptHandler base + contract interfaces | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/InterruptHandler/AbstractInterruptHandler.php` |
| InterruptHandler plugin base and core interfaces (InterruptHandlerInte | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/InterruptHandler/InterruptHandlerInterface.php` |
| PauseInterruptHandler (id: pause) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/InterruptHandler/PauseInterruptHandler.php` |
| RateLimitNode processor (id: rate_limit) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/FlowDropNodeProcessor/RateLimitNode.php` |
| ScheduleNode processor (id: schedule) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/FlowDropNodeProcessor/ScheduleNode.php` |
| SchemaFormHandler (id: schema_form) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/InterruptHandler/SchemaFormHandler.php` |
| TextInputNode processor (id: text_input_interrupt) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/FlowDropNodeProcessor/TextInputNode.php` |
| TimerInterruptHandler (id: timer) | plugin | essential | `modules/flowdrop_interrupt/src/Plugin/InterruptHandler/TimerInterruptHandler.php` |
| Module wiring YAMLs (routing, services, permissions, links.menu, info) | route | essential | `modules/flowdrop_interrupt/flowdrop_interrupt.routing.yml` |
| FlowdropInterruptServiceProvider + InterruptMessageHandlerPass | service | essential | `modules/flowdrop_interrupt/src/FlowdropInterruptServiceProvider.php` |
| InterruptMessageHandlerPass | service | essential | `modules/flowdrop_interrupt/src/DependencyInjection/Compiler/InterruptMessageHandlerPass.php` |
| InwardSignalMessageHandler | service | essential | `modules/flowdrop_interrupt/src/Handler/InwardSignalMessageHandler.php` |
| LinkedInterruptMessageHandler | service | essential | `modules/flowdrop_interrupt/src/Handler/LinkedInterruptMessageHandler.php` |
| Message handlers (Hitl/Linked/InwardSignal/Timer) | service | essential | `modules/flowdrop_interrupt/src/Handler/HitlInterruptMessageHandler.php` |
| TimerInterruptMessageHandler | service | essential | `modules/flowdrop_interrupt/src/Handler/TimerInterruptMessageHandler.php` |
| flowdrop_interrupt.factory (InterruptFactory) | service | essential | `modules/flowdrop_interrupt/src/Service/InterruptFactory.php` |
| flowdrop_interrupt.manager (InterruptManager) | service | essential | `modules/flowdrop_interrupt/src/Service/InterruptManager.php` |
| flowdrop_interrupt.message_bus (InterruptMessageBus) | service | essential | `modules/flowdrop_interrupt/src/Service/InterruptMessageBus.php` |
| flowdrop_interrupt.scheduled_sweeper (ScheduledInterruptSweeper) | service | essential | `modules/flowdrop_interrupt/src/Service/ScheduledInterruptSweeper.php` |
| plugin.manager.flowdrop_interrupt_handler | service | essential | `modules/flowdrop_interrupt/src/Service/InterruptHandlerPluginManager.php` |
| Node categories human_in_loop + timing | config | supporting | `modules/flowdrop_interrupt/config/install/flowdrop_node_category.flowdrop_node_category.human_in_loop.yml` |
| flowdrop_interrupt.links.menu.yml | config | supporting | `modules/flowdrop_interrupt/flowdrop_interrupt.links.menu.yml` |
| InterruptDetailController (detail/respond + cancel confirm pages) | controller | supporting | `modules/flowdrop_interrupt/src/Controller/InterruptDetailController.php` |
| InterruptInboxController (admin inbox page + menu link) | controller | supporting | `modules/flowdrop_interrupt/src/Controller/InterruptInboxController.php` |
| InterruptCancelledEvent | event | supporting | `modules/flowdrop_interrupt/src/Event/InterruptCancelledEvent.php` |
| InterruptExpiredEvent | event | supporting | `modules/flowdrop_interrupt/src/Event/InterruptExpiredEvent.php` |
| CancelInterruptForm | form | supporting | `modules/flowdrop_interrupt/src/Form/CancelInterruptForm.php` |
| DismissInterruptsConfirmForm | form | supporting | `modules/flowdrop_interrupt/src/Form/DismissInterruptsConfirmForm.php` |
| InterruptFilterForm | form | supporting | `modules/flowdrop_interrupt/src/Form/InterruptFilterForm.php` |
| InterruptInboxForm | form | supporting | `modules/flowdrop_interrupt/src/Form/InterruptInboxForm.php` |
| ResolveInterruptForm | form | supporting | `modules/flowdrop_interrupt/src/Form/ResolveInterruptForm.php` |
| InterruptHooks (hook_help) | hook | supporting | `modules/flowdrop_interrupt/src/Hook/InterruptHooks.php` |

## flowdrop_workflow

Defines the FlowDropWorkflow config entity — the stored workflow definition (nodes, edges, metadata, exposed ports, parameter/output schemas) that the whole FlowDrop stack executes. It provides the save-path structural validator shared by the entity form and REST API, the schema snapshot pipeline (builder → differ → snapshotter, wired via presave hook, with drift detection against live plugins), the editor-facing REST API (CRUD, import, export, schema), signed-bundle export/import (service + drush commands), the Workflow Doctor diagnostics/remedy subsystem for repairing stored workflows, and t

| Unit | Kind | Tier | File |
|---|---|---|---|
| Config schema (flowdrop_workflow.schema.yml) | config | essential | `modules/flowdrop_workflow/config/schema/flowdrop_workflow.schema.yml` |
| Permissions definitions | config | essential | `modules/flowdrop_workflow/flowdrop_workflow.permissions.yml` |
| routing/services/permissions/links yml wiring | config | essential | `modules/flowdrop_workflow/flowdrop_workflow.routing.yml` |
| WorkflowController (editor host page) | controller | essential | `modules/flowdrop_workflow/src/Controller/WorkflowController.php` |
| WorkflowSchemaController | controller | essential | `modules/flowdrop_workflow/src/Controller/Api/WorkflowSchemaController.php` |
| WorkflowsController (REST API) | controller | essential | `modules/flowdrop_workflow/src/Controller/Api/WorkflowsController.php` |
| Bundle/import DTOs (BundleImportResult, NodeCapability, WorkflowCapabi | dto | essential | `modules/flowdrop_workflow/src/DTO/BundleImportResult.php` |
| WorkflowDTO / WorkflowNodeDTO / WorkflowEdgeDTO | dto | essential | `modules/flowdrop_workflow/src/DTO/WorkflowDTO.php` |
| WorkflowEdgeDTO | dto | essential | `modules/flowdrop_workflow/src/DTO/WorkflowEdgeDTO.php` |
| WorkflowNodeDTO | dto | essential | `modules/flowdrop_workflow/src/DTO/WorkflowNodeDTO.php` |
| FlowDropWorkflow config entity | entity | essential | `modules/flowdrop_workflow/src/Entity/FlowDropWorkflow.php` |
| Hooks (presave snapshot, insert/update/delete plugin-cache clear) | hook | essential | `modules/flowdrop_workflow/src/Hook/Hooks.php` |
| post_update hooks (schema fields, slim edges/metadata, slim node ident | hook | essential | `modules/flowdrop_workflow/flowdrop_workflow.post_update.php` |
| Editor library + layout CSS | js | essential | `modules/flowdrop_workflow/css/editor-layout.css` |
| FlowDropWorkflowAccessControlHandler | other | essential | `modules/flowdrop_workflow/src/FlowDropWorkflowAccessControlHandler.php` |
| FlowDropWorkflowInterface | other | essential | `modules/flowdrop_workflow/src/FlowDropWorkflowInterface.php` |
| Permissions constants | other | essential | `modules/flowdrop_workflow/src/Constants/Permissions.php` |
| WorkflowDefinitionInterface | other | essential | `modules/flowdrop_workflow/src/WorkflowDefinitionInterface.php` |
| WorkflowExecutionException | other | essential | `modules/flowdrop_workflow/src/Exception/WorkflowExecutionException.php` |
| Editor API: workflows CRUD + import/export (WorkflowsController) | route | essential | `modules/flowdrop_workflow/src/Controller/Api/WorkflowsController.php` |
| Workflow schema API (WorkflowSchemaController) | route | essential | `modules/flowdrop_workflow/src/Controller/Api/WorkflowSchemaController.php` |
| BundleExporter | service | essential | `modules/flowdrop_workflow/src/Service/BundleExporter.php` |
| BundleImporter | service | essential | `modules/flowdrop_workflow/src/Service/BundleImporter.php` |
| WorkflowCapabilityManifestBuilder | service | essential | `modules/flowdrop_workflow/src/Service/WorkflowCapabilityManifestBuilder.php` |
| WorkflowSchemaBuilder (+ interface) | service | essential | `modules/flowdrop_workflow/src/Service/WorkflowSchemaBuilder.php` |
| WorkflowSchemaDiffer (+ interface) | service | essential | `modules/flowdrop_workflow/src/Service/WorkflowSchemaDiffer.php` |
| WorkflowSchemaResolver (+ interface) | service | essential | `modules/flowdrop_workflow/src/Service/WorkflowSchemaResolver.php` |
| WorkflowSchemaSnapshotter (+ interface) | service | essential | `modules/flowdrop_workflow/src/Service/WorkflowSchemaSnapshotter.php` |
| WorkflowValidator (+ interface) | service | essential | `modules/flowdrop_workflow/src/Service/WorkflowValidator.php` |
| Drush: flowdrop:workflow:export / :import / :diagnose | command | supporting | `modules/flowdrop_workflow/src/Drush/Commands/WorkflowBundleCommands.php` |
| Menu/task/action links | config | supporting | `modules/flowdrop_workflow/flowdrop_workflow.links.menu.yml` |
| Doctor mutations (RemoveEdge, RemoveNode, RemoveNodeConfigKey, Replace | dto | supporting | `modules/flowdrop_workflow/src/Diagnostic/Mutation/RemoveEdge.php` |
| Doctor value objects (Finding, DoctorReport, RemedyOption/Plan/Selecti | dto | supporting | `modules/flowdrop_workflow/src/Diagnostic/Finding.php` |
| WorkflowDuplicatedEvent | event | supporting | `modules/flowdrop_workflow/src/Event/WorkflowDuplicatedEvent.php` |
| FlowDropWorkflowDuplicateForm | form | supporting | `modules/flowdrop_workflow/src/Form/FlowDropWorkflowDuplicateForm.php` |
| FlowDropWorkflowForm (entity add/edit) | form | supporting | `modules/flowdrop_workflow/src/Form/FlowDropWorkflowForm.php` |
| MigrateNodeIdentityForm | form | supporting | `modules/flowdrop_workflow/src/Form/MigrateNodeIdentityForm.php` |
| WorkflowDoctorForm | form | supporting | `modules/flowdrop_workflow/src/Form/WorkflowDoctorForm.php` |
| WorkflowFilterForm | form | supporting | `modules/flowdrop_workflow/src/Form/WorkflowFilterForm.php` |
| Doctor mutations (RemoveNode, RemoveEdge, RemoveNodeConfigKey, Replace | other | supporting | `modules/flowdrop_workflow/src/Diagnostic/Mutation/WorkflowMutationInterface.php` |
| FlowDropWorkflowListBuilder | other | supporting | `modules/flowdrop_workflow/src/FlowDropWorkflowListBuilder.php` |
| NavbarMenuBuilder | service | supporting | `modules/flowdrop_workflow/src/Service/NavbarMenuBuilder.php` |
| ValidatorDiagnostic (tagged diagnostic) | service | supporting | `modules/flowdrop_workflow/src/Diagnostic/ValidatorDiagnostic.php` |
| WorkflowDoctor (+ interface) | service | supporting | `modules/flowdrop_workflow/src/Service/WorkflowDoctor.php` |
| WorkflowDriftDetector (+ interface) | service | supporting | `modules/flowdrop_workflow/src/Service/WorkflowDriftDetector.php` |
| WorkflowMutator (+ interface) | service | supporting | `modules/flowdrop_workflow/src/Service/WorkflowMutator.php` |

## flowdrop_trigger

Event-driven workflow triggering for FlowDrop. It defines a `flowdrop_trigger_config` config entity (one per trigger node per workflow, ID `{workflow_id}__{node_id}`) that binds a Drupal event (entity insert/update/delete/presave, form submit/validate, user login/logout, cron schedule) to a workflow execution. A FlowDropEventType plugin system (attribute-discovered) describes each event type; attribute-based Hook classes catch the Drupal events at runtime and hand them to TriggerManager, which filters via per-category settings config, matches cron schedules (with overlap-policy and jitter hand

| Unit | Kind | Tier | File |
|---|---|---|---|
| config schema | config | essential | `modules/flowdrop_trigger/config/schema/flowdrop_trigger.schema.yml` |
| flowdrop_trigger.settings.{entity,form,user,cron}.yml defaults | config | essential | `modules/flowdrop_trigger/config/install/flowdrop_trigger.settings.entity.yml` |
| info.yml | config | essential | `modules/flowdrop_trigger/flowdrop_trigger.info.yml` |
| permissions.yml | config | essential | `modules/flowdrop_trigger/flowdrop_trigger.permissions.yml` |
| routing.yml | config | essential | `modules/flowdrop_trigger/flowdrop_trigger.routing.yml` |
| services.yml | config | essential | `modules/flowdrop_trigger/flowdrop_trigger.services.yml` |
| trigger node type install config | config | essential | `modules/flowdrop_trigger/config/install/flowdrop_node_type.flowdrop_node_type.trigger.yml` |
| trigger settings install configs (settings, .entity, .form, .user, .cr | config | essential | `modules/flowdrop_trigger/config/install/flowdrop_trigger.settings.yml` |
| TriggerConfigApiController | controller | essential | `modules/flowdrop_trigger/src/Controller/TriggerConfigApiController.php` |
| FlowDropTriggerConfig config entity | entity | essential | `modules/flowdrop_trigger/src/Entity/FlowDropTriggerConfig.php` |
| FlowDropTriggerConfigInterface | entity | essential | `modules/flowdrop_trigger/src/FlowDropTriggerConfigInterface.php` |
| TriggerPostExecuteEvent | event | essential | `modules/flowdrop_trigger/src/Event/TriggerPostExecuteEvent.php` |
| TriggerPreExecuteEvent | event | essential | `modules/flowdrop_trigger/src/Event/TriggerPreExecuteEvent.php` |
| WorkflowDuplicateSubscriber | event | essential | `modules/flowdrop_trigger/src/EventSubscriber/WorkflowDuplicateSubscriber.php` |
| CronHooks (hook_cron) | hook | essential | `modules/flowdrop_trigger/src/Hook/CronHooks.php` |
| EntityHooks (entity_load/create/presave/insert/update/delete/revision/ | hook | essential | `modules/flowdrop_trigger/src/Hook/EntityHooks.php` |
| FormHooks (form_alter) | hook | essential | `modules/flowdrop_trigger/src/Hook/FormHooks.php` |
| UserHooks (user_login/logout/cancel) | hook | essential | `modules/flowdrop_trigger/src/Hook/UserHooks.php` |
| WorkflowHooks (flowdrop_workflow presave/update/predelete) | hook | essential | `modules/flowdrop_trigger/src/Hook/WorkflowHooks.php` |
| EventCategory enum | other | essential | `modules/flowdrop_trigger/src/Enum/EventCategory.php` |
| OverlapPolicy enum | other | essential | `modules/flowdrop_trigger/src/Enum/OverlapPolicy.php` |
| TriggerExecutionMode enum | other | essential | `modules/flowdrop_trigger/src/Enum/TriggerExecutionMode.php` |
| AbstractTrigger node processor base | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropNodeProcessor/AbstractTrigger.php` |
| CronRun event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/CronRun.php` |
| EntityDelete event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/EntityDelete.php` |
| EntityInsert event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/EntityInsert.php` |
| EntityPresave event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/EntityPresave.php` |
| EntityUpdate event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/EntityUpdate.php` |
| FlowDropEventType attribute | plugin | essential | `modules/flowdrop_trigger/src/Attribute/FlowDropEventType.php` |
| FlowDropEventTypeBase | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventTypeBase.php` |
| FlowDropEventTypeInterface | plugin | essential | `modules/flowdrop_trigger/src/FlowDropEventTypeInterface.php` |
| FormSubmit event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/FormSubmit.php` |
| FormValidate event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/FormValidate.php` |
| Trigger node processor | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropNodeProcessor/Trigger.php` |
| UniqueWorkflowNodeCombinationConstraint + Validator | plugin | essential | `modules/flowdrop_trigger/src/Plugin/Validation/Constraint/UniqueWorkflowNodeCombinationConstraint.php` |
| UserLogin event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/UserLogin.php` |
| UserLogout event type | plugin | essential | `modules/flowdrop_trigger/src/Plugin/FlowDropEventType/UserLogout.php` |
| flowdrop_trigger.routing.yml (admin + API routes) | route | essential | `modules/flowdrop_trigger/flowdrop_trigger.routing.yml` |
| CronScheduleMatcher | service | essential | `modules/flowdrop_trigger/src/Service/CronScheduleMatcher.php` |
| CronTriggerStateService | service | essential | `modules/flowdrop_trigger/src/Service/CronTriggerStateService.php` |
| EventFilterService | service | essential | `modules/flowdrop_trigger/src/Service/EventFilterService.php` |
| EventTypePluginManager | service | essential | `modules/flowdrop_trigger/src/Service/EventTypePluginManager.php` |
| JitterHandler | service | essential | `modules/flowdrop_trigger/src/Service/JitterHandler.php` |
| OrchestrationRequestBuilder | service | essential | `modules/flowdrop_trigger/src/Service/OrchestrationRequestBuilder.php` |
| OverlapPolicyHandler | service | essential | `modules/flowdrop_trigger/src/Service/OverlapPolicyHandler.php` |
| TriggerConfigSchemaBuilder | service | essential | `modules/flowdrop_trigger/src/Service/TriggerConfigSchemaBuilder.php` |
| TriggerExecutor | service | essential | `modules/flowdrop_trigger/src/Service/TriggerExecutor.php` |
| TriggerManager | service | essential | `modules/flowdrop_trigger/src/Service/TriggerManager.php` |
| TriggerManagerInterface | service | essential | `modules/flowdrop_trigger/src/Service/TriggerManagerInterface.php` |
| TriggerTestCommands (flowdrop:trigger:test, :test-cron, :list, :test-c | command | supporting | `modules/flowdrop_trigger/src/Drush/Commands/TriggerTestCommands.php` |
| flowdrop_trigger.links.action.yml | config | supporting | `modules/flowdrop_trigger/flowdrop_trigger.links.action.yml` |
| flowdrop_trigger.links.task.yml | config | supporting | `modules/flowdrop_trigger/flowdrop_trigger.links.task.yml` |
| flowdrop_trigger.settings.integration.yml default | config | supporting | `modules/flowdrop_trigger/config/install/flowdrop_trigger.settings.integration.yml` |
| menu/task/action links | config | supporting | `modules/flowdrop_trigger/flowdrop_trigger.links.menu.yml` |
| TriggerConfigListBuilder | controller | supporting | `modules/flowdrop_trigger/src/Controller/TriggerConfigListBuilder.php` |
| TriggerConfigViewController | controller | supporting | `modules/flowdrop_trigger/src/Controller/TriggerConfigViewController.php` |
| TriggerConditionsFormTrait | form | supporting | `modules/flowdrop_trigger/src/Form/Trait/TriggerConditionsFormTrait.php` |
| TriggerConfigFilterForm | form | supporting | `modules/flowdrop_trigger/src/Form/TriggerConfigFilterForm.php` |
| TriggerConfigForm (entity add/edit form) | form | supporting | `modules/flowdrop_trigger/src/Form/TriggerConfigForm.php` |
| TriggerFormOptionsTrait | form | supporting | `modules/flowdrop_trigger/src/Form/Trait/TriggerFormOptionsTrait.php` |
| TriggerRestrictionWarningsTrait | form | supporting | `modules/flowdrop_trigger/src/Form/Trait/TriggerRestrictionWarningsTrait.php` |
| TriggerSettingsCategoryFormBase | form | supporting | `modules/flowdrop_trigger/src/Form/TriggerSettingsCategoryFormBase.php` |
| TriggerSettingsCronForm | form | supporting | `modules/flowdrop_trigger/src/Form/TriggerSettingsCronForm.php` |
| TriggerSettingsEntityForm | form | supporting | `modules/flowdrop_trigger/src/Form/TriggerSettingsEntityForm.php` |
| TriggerSettingsFormEventsForm | form | supporting | `modules/flowdrop_trigger/src/Form/TriggerSettingsFormEventsForm.php` |
| TriggerSettingsGeneralForm | form | supporting | `modules/flowdrop_trigger/src/Form/TriggerSettingsGeneralForm.php` |
| TriggerSettingsUserForm | form | supporting | `modules/flowdrop_trigger/src/Form/TriggerSettingsUserForm.php` |
| hook_uninstall | hook | supporting | `modules/flowdrop_trigger/flowdrop_trigger.install` |
| Permissions constants | other | supporting | `modules/flowdrop_trigger/src/Constants/Permissions.php` |
| PipelineMode enum | other | supporting | `modules/flowdrop_trigger/src/Enum/PipelineMode.php` |
| TriggerPriority enum | other | supporting | `modules/flowdrop_trigger/src/Enum/TriggerPriority.php` |
| UniqueWorkflowNodeCombinationConstraintValidator | plugin | supporting | `modules/flowdrop_trigger/src/Plugin/Validation/Constraint/UniqueWorkflowNodeCombinationConstraintValidator.php` |

## flowdrop_stategraph

Stateful graph-execution orchestrator for FlowDrop workflows, modeled on LangGraph: it provides the "stategraph" Orchestrator plugin (the default orchestrator SessionExecutionService and the trigger request builder select via OrchestratorHelperInterface::STATEGRAPH = "flowdrop_stategraph:stategraph"), a typed GraphState with attribute-driven reducers (append/merge/replace), checkpoint persistence (in-memory or via the state_checkpoint content entity) enabling pause/resume and human-in-the-loop, loop-iteration support (the "foreach" node type with loopback edges and an injected __iterator__ sta

| Unit | Kind | Tier | File |
|---|---|---|---|
| Node type 'foreach' install config | config | essential | `modules/flowdrop_stategraph/config/install/flowdrop_node_type.flowdrop_node_type.foreach.yml` |
| flowdrop_stategraph.info.yml + services.yml (module definition and DI  | config | essential | `modules/flowdrop_stategraph/flowdrop_stategraph.info.yml` |
| flowdrop_stategraph.permissions.yml | config | essential | `modules/flowdrop_stategraph/flowdrop_stategraph.permissions.yml` |
| flowdrop_stategraph.settings (+ schema) | config | essential | `modules/flowdrop_stategraph/config/install/flowdrop_stategraph.settings.yml` |
| services.yml service definitions | config | essential | `modules/flowdrop_stategraph/flowdrop_stategraph.services.yml` |
| Checkpoint | dto | essential | `modules/flowdrop_stategraph/src/DTO/Checkpoint.php` |
| ExecutionConfig | dto | essential | `modules/flowdrop_stategraph/src/DTO/ExecutionConfig.php` |
| GraphState | dto | essential | `modules/flowdrop_stategraph/src/DTO/GraphState.php` |
| StateUpdate | dto | essential | `modules/flowdrop_stategraph/src/DTO/StateUpdate.php` |
| state_checkpoint content entity (FlowDropStateCheckpoint) | entity | essential | `modules/flowdrop_stategraph/src/Entity/FlowDropStateCheckpoint.php` |
| hook_install / hook_uninstall | hook | essential | `modules/flowdrop_stategraph/flowdrop_stategraph.install` |
| AppendReducer | other | essential | `modules/flowdrop_stategraph/src/Reducer/AppendReducer.php` |
| CheckpointerInterface | other | essential | `modules/flowdrop_stategraph/src/Checkpointer/CheckpointerInterface.php` |
| FlowDropStateCheckpointAccessControlHandler | other | essential | `modules/flowdrop_stategraph/src/Access/FlowDropStateCheckpointAccessControlHandler.php` |
| FlowDropStateCheckpointInterface | other | essential | `modules/flowdrop_stategraph/src/Entity/FlowDropStateCheckpointInterface.php` |
| MaxIterationsException | other | essential | `modules/flowdrop_stategraph/src/Exception/MaxIterationsException.php` |
| MergeReducer | other | essential | `modules/flowdrop_stategraph/src/Reducer/MergeReducer.php` |
| ReducerInterface | other | essential | `modules/flowdrop_stategraph/src/Reducer/ReducerInterface.php` |
| ReplaceReducer | other | essential | `modules/flowdrop_stategraph/src/Reducer/ReplaceReducer.php` |
| StateAwareProcessorInterface | other | essential | `modules/flowdrop_stategraph/src/Plugin/FlowDropNodeProcessor/StateAwareProcessorInterface.php` |
| StateAwareProcessorTrait | other | essential | `modules/flowdrop_stategraph/src/Plugin/FlowDropNodeProcessor/StateAwareProcessorTrait.php` |
| StateField attribute | other | essential | `modules/flowdrop_stategraph/src/Attribute/StateField.php` |
| StateManagerInterface | other | essential | `modules/flowdrop_stategraph/src/Service/StateManagerInterface.php` |
| StateValidationException | other | essential | `modules/flowdrop_stategraph/src/Exception/StateValidationException.php` |
| ForEachNode processor (id foreach) | plugin | essential | `modules/flowdrop_stategraph/src/Plugin/FlowDropNodeProcessor/ForEachNode.php` |
| Orchestrator plugin 'stategraph' (full ID flowdrop_stategraph:stategra | plugin | essential | `modules/flowdrop_stategraph/src/Plugin/Orchestrator/StateGraphOrchestratorPlugin.php` |
| flowdrop_stategraph.checkpointer_factory (CheckpointerFactory) | service | essential | `modules/flowdrop_stategraph/src/Service/CheckpointerFactory.php` |
| flowdrop_stategraph.entity_checkpointer (EntityCheckpointer) | service | essential | `modules/flowdrop_stategraph/src/Checkpointer/EntityCheckpointer.php` |
| flowdrop_stategraph.orchestrator (StateGraphOrchestrator) | service | essential | `modules/flowdrop_stategraph/src/Service/StateGraphOrchestrator.php` |
| flowdrop_stategraph.state_manager (StateManager) | service | essential | `modules/flowdrop_stategraph/src/Service/StateManager.php` |
| Node category 'stategraph' install config | config | supporting | `modules/flowdrop_stategraph/config/install/flowdrop_node_category.flowdrop_node_category.stategraph.yml` |
| flowdrop_stategraph.links.menu.yml | config | supporting | `modules/flowdrop_stategraph/flowdrop_stategraph.links.menu.yml` |
| flowdrop_stategraph.schema.yml (config schema) | config | supporting | `modules/flowdrop_stategraph/config/schema/flowdrop_stategraph.schema.yml` |
| CheckpointController (routes flowdrop_stategraph.checkpoints / .checkp | controller | supporting | `modules/flowdrop_stategraph/src/Controller/CheckpointController.php` |
| StateGraphTestForm (route flowdrop_stategraph.test) **[demo]** — manual try-out page for the StateGraph orchestrator; duplicates the Execute console and Playground run paths | form | supporting | `modules/flowdrop_stategraph/src/Form/StateGraphTestForm.php` |
| CheckpointException | other | supporting | `modules/flowdrop_stategraph/src/Exception/CheckpointException.php` |
| Permissions constants | other | supporting | `modules/flowdrop_stategraph/src/Constants/Permissions.php` |
| routing.yml + links.menu.yml wiring | route | supporting | `modules/flowdrop_stategraph/flowdrop_stategraph.routing.yml` |
| flowdrop_stategraph.memory_checkpointer (MemoryCheckpointer) | service | supporting | `modules/flowdrop_stategraph/src/Checkpointer/MemoryCheckpointer.php` |
| StateStorageNode processor (id state_storage) | plugin | questionable | `modules/flowdrop_stategraph/src/Plugin/FlowDropNodeProcessor/StateStorageNode.php` |

## `flowdrop_node_processor`

Provides the built-in library of FlowDropNodeProcessor plugins — the executable logic behind FlowDrop's core workflow node types (I/O, data transformation, logic gateways, iteration, entity CRUD, HTTP, markdown/JSON conversion, and AI/agent steps like reason/toolbox/tool_invoke). Each plugin is discovered by the FlowDropNodeProcessor plugin manager (defined in flowdrop_node_type) via PHP attributes and is executed at workflow runtime through node-type config entities whose executor_plugin is 'flowdrop_node_processor:<id>'. The module ships 40 flowdrop_node_type config entities in config/instal

| Unit | Kind | Tier | File |
|---|---|---|---|
| Module metadata and service wiring (info.yml, services.yml) | config | essential | `modules/flowdrop_node_processor/flowdrop_node_processor.info.yml` |
| Shipped node-type config entities (40 files, config/install/flowdrop_n | config | essential | `modules/flowdrop_node_processor/config/install/flowdrop_node_type.flowdrop_node_type.calculator.yml` |
| ExpressionEvaluatorAwareTrait | other | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/ExpressionEvaluatorAwareTrait.php` |
| EntityContext | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/EntityContext.php` |
| boolean_gateway (BooleanGateway) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/BooleanGateway.php` |
| calculator (Calculator) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Calculator.php` |
| chat_input (ChatInput) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/ChatInput.php` |
| chat_output (ChatOutput) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/ChatOutput.php` |
| data_extractor (DataExtractor) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/DataExtractor.php` |
| data_mapper (DataMapper) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/DataMapper.php` |
| data_operations (DataOperations) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/DataOperations.php` |
| data_shaper (DataShaper) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/DataShaper.php` |
| data_to_dataframe (DataToDataframe) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/DataToDataframe.php` |
| data_to_json (DataToJson) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/DataToJson.php` |
| dataframe_operations (DataframeOperations) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/DataframeOperations.php` |
| date_time (DateTime) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/DateTime.php` |
| entity_query (EntityQuery) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/EntityQuery.php` |
| entity_save (EntitySave) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/EntitySave.php` |
| get_workflow_data (GetWorkflowData) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/GetWorkflowData.php` |
| html_to_markdown (HtmlToMarkdown) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/HtmlToMarkdown.php` |
| http_request (HttpRequest) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/HttpRequest.php` |
| if_else (IfElse) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/IfElse.php` |
| json_to_data (JsonToData) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/JsonToData.php` |
| logger (Logger) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Logger.php` |
| markdown_extractor (MarkdownExtractor) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/MarkdownExtractor.php` |
| markdown_to_html (MarkdownToHtml) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/MarkdownToHtml.php` |
| merge (MergeNode) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/MergeNode.php` |
| message_to_data (MessageToData) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/MessageToData.php` |
| messenger (Messenger) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Messenger.php` |
| prompt_template (PromptTemplate) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/PromptTemplate.php` |
| range (Range) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Range.php` |
| reason (Reason) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Reason.php` |
| repeat (Repeat) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Repeat.php` |
| split_text (SplitText) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/SplitText.php` |
| stop (Stop) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Stop.php` |
| switch_gateway (SwitchGateway) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/SwitchGateway.php` |
| text_input (TextInput) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/TextInput.php` |
| text_output (TextOutput) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/TextOutput.php` |
| text_processor (TextProcessor) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/TextProcessor.php` |
| tool_invoke (ToolInvoke) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/ToolInvoke.php` |
| toolbox (ToolBox) | plugin | essential | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/ToolBox.php` |
| flowdrop_node_processor.data_mapper (DataMapperService) | service | essential | `modules/flowdrop_node_processor/src/Service/DataMapperService.php` |
| flowdrop_node_processor.json_schema_validator (JsonSchemaValidator) | service | essential | `modules/flowdrop_node_processor/src/Service/JsonSchemaValidator.php` |
| a_or_b (AorB) **[demo]** — random 50/50 branch node with no configurable ratio; illustrates branch routing, overlaps BooleanGateway/IfElse/SwitchGateway | plugin | supporting | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/AorB.php` |
| idea (Idea) | plugin | supporting | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Idea.php` |
| nop (Nop) | plugin | supporting | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Nop.php` |
| note (Note) | plugin | supporting | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/Note.php` |
| tool_caller (ToolCaller) | plugin | supporting | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/ToolCaller.php` |
| regex_extractor (RegexExtractor) | plugin | questionable | `modules/flowdrop_node_processor/src/Plugin/FlowDropNodeProcessor/RegexExtractor.php` |

## flowdrop_memory

Scoped, pluggable key-value memory storage for FlowDrop workflows and AI agents. It provides a central MemoryManager service that resolves swappable storage backends (static in-request, Drupal-cache-backed, and persistent content-entity-backed) discovered via a MemoryBackend plugin attribute, plus seven FlowDropNodeProcessor plugins (memory_read/write/delete, their *_raw variants, and conversation_buffer) that expose memory operations as workflow nodes. Persistent records live in a flowdrop_memory_record content entity with a composite (scope, scope_id, memory_key) unique index; expired record

| Unit | Kind | Tier | File |
|---|---|---|---|
| Shipped flowdrop_node_type configs (7 files) | config | essential | `modules/flowdrop_memory/config/install/flowdrop_node_type.flowdrop_node_type.memory_read.yml` |
| flowdrop_memory.info.yml | config | essential | `modules/flowdrop_memory/flowdrop_memory.info.yml` |
| flowdrop_memory.services.yml (logger channel + service wiring) | config | essential | `modules/flowdrop_memory/flowdrop_memory.services.yml` |
| MemoryRecordInterface | entity | essential | `modules/flowdrop_memory/src/Entity/MemoryRecordInterface.php` |
| flowdrop_memory_record (MemoryRecord + MemoryRecordInterface) | entity | essential | `modules/flowdrop_memory/src/Entity/MemoryRecord.php` |
| MemoryBackend attribute (plugin discovery) | other | essential | `modules/flowdrop_memory/src/Attribute/MemoryBackend.php` |
| MemoryRecordStorageSchema | other | essential | `modules/flowdrop_memory/src/MemoryRecordStorageSchema.php` |
| ScopeResolutionTrait | other | essential | `modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/ScopeResolutionTrait.php` |
| AbstractMemoryBackend + MemoryBackendInterface | plugin | essential | `modules/flowdrop_memory/src/Plugin/MemoryBackend/AbstractMemoryBackend.php` |
| CachedMemoryBackend (id: cached) | plugin | essential | `modules/flowdrop_memory/src/Plugin/MemoryBackend/CachedMemoryBackend.php` |
| ConversationBuffer processor (id: conversation_buffer) | plugin | essential | `modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/ConversationBuffer.php` |
| EntityMemoryBackend (id: entity) | plugin | essential | `modules/flowdrop_memory/src/Plugin/MemoryBackend/EntityMemoryBackend.php` |
| MemoryBackend attribute | plugin | essential | `modules/flowdrop_memory/src/Attribute/MemoryBackend.php` |
| MemoryBackendInterface | plugin | essential | `modules/flowdrop_memory/src/Plugin/MemoryBackend/MemoryBackendInterface.php` |
| MemoryDelete processor (id: memory_delete) | plugin | essential | `modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/MemoryDelete.php` |
| MemoryDeleteRaw processor (id: memory_delete_raw) | plugin | essential | `modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/MemoryDeleteRaw.php` |
| MemoryRead processor (id: memory_read) | plugin | essential | `modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/MemoryRead.php` |
| MemoryReadRaw processor (id: memory_read_raw) | plugin | essential | `modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/MemoryReadRaw.php` |
| MemoryWrite processor (id: memory_write) | plugin | essential | `modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/MemoryWrite.php` |
| MemoryWriteRaw processor (id: memory_write_raw) | plugin | essential | `modules/flowdrop_memory/src/Plugin/FlowDropNodeProcessor/MemoryWriteRaw.php` |
| StaticMemoryBackend (id: static) | plugin | essential | `modules/flowdrop_memory/src/Plugin/MemoryBackend/StaticMemoryBackend.php` |
| flowdrop_memory.backend_plugin_manager (MemoryBackendPluginManager) | service | essential | `modules/flowdrop_memory/src/Service/MemoryBackendPluginManager.php` |
| flowdrop_memory.manager (MemoryManager) | service | essential | `modules/flowdrop_memory/src/Service/MemoryManager.php` |
| flowdrop_memory config schema | config | supporting | `modules/flowdrop_memory/config/schema/flowdrop_memory.schema.yml` |
| flowdrop_memory.settings default config + schema | config | supporting | `modules/flowdrop_memory/config/install/flowdrop_memory.settings.yml` |
| MemorySettingsForm | form | supporting | `modules/flowdrop_memory/src/Form/MemorySettingsForm.php` |
| CronHooks (hook_cron via #[Hook]) | hook | supporting | `modules/flowdrop_memory/src/Hook/CronHooks.php` |
| flowdrop_memory_uninstall() | hook | supporting | `modules/flowdrop_memory/flowdrop_memory.install` |
| MemoryBackendException | other | supporting | `modules/flowdrop_memory/src/Exception/MemoryBackendException.php` |
| flowdrop_memory.settings + MemorySettingsForm | route | supporting | `modules/flowdrop_memory/src/Form/MemorySettingsForm.php` |
| flowdrop_memory.settings route | route | supporting | `modules/flowdrop_memory/flowdrop_memory.routing.yml` |
| MemoryKeyNotFoundException | other | questionable | `modules/flowdrop_memory/src/Exception/MemoryKeyNotFoundException.php` |

## flowdrop_session

Session and message management for interactive FlowDrop workflow execution ("chat with a workflow"). Provides two content entities (flowdrop_session, flowdrop_session_message) with owner-scoped access control, a service stack that posts messages and executes the session's workflow on them (sync via a post-response deferred processor, or async via a cron queue worker), a "turn" verb (post user message + schedule execution) exposed both as its own HTTP API route and as the backend consumed by flowdrop_playground's API controller, event subscribers that fold job/pipeline lifecycle events back int

| Unit | Kind | Tier | File |
|---|---|---|---|
| MessageRole constants | config | essential | `modules/flowdrop_session/src/Constants/MessageRole.php` |
| MessageStatus constants | config | essential | `modules/flowdrop_session/src/Constants/MessageStatus.php` |
| Permissions constants | config | essential | `modules/flowdrop_session/src/Constants/Permissions.php` |
| SessionStatus constants | config | essential | `modules/flowdrop_session/src/Constants/SessionStatus.php` |
| flowdrop_session.info.yml / services.yml / routing.yml (module wiring) | config | essential | `modules/flowdrop_session/flowdrop_session.info.yml` |
| flowdrop_session.services.yml + routing.yml + info.yml wiring | config | essential | `modules/flowdrop_session/flowdrop_session.services.yml` |
| permissions.yml (12 permissions incl. execute session workflow) | config | essential | `modules/flowdrop_session/flowdrop_session.permissions.yml` |
| TurnOptions | dto | essential | `modules/flowdrop_session/src/DTO/TurnOptions.php` |
| TurnResult | dto | essential | `modules/flowdrop_session/src/DTO/TurnResult.php` |
| FlowDropSession content entity | entity | essential | `modules/flowdrop_session/src/Entity/FlowDropSession.php` |
| FlowDropSessionInterface | entity | essential | `modules/flowdrop_session/src/Entity/FlowDropSessionInterface.php` |
| FlowDropSessionMessage content entity | entity | essential | `modules/flowdrop_session/src/Entity/FlowDropSessionMessage.php` |
| FlowDropSessionMessageInterface | entity | essential | `modules/flowdrop_session/src/Entity/FlowDropSessionMessageInterface.php` |
| SessionTurnCompletedEvent | event | essential | `modules/flowdrop_session/src/Event/SessionTurnCompletedEvent.php` |
| SessionTurnRealTimeSubscriber | event | essential | `modules/flowdrop_session/src/EventSubscriber/SessionTurnRealTimeSubscriber.php` |
| SessionTurnStartedEvent | event | essential | `modules/flowdrop_session/src/Event/SessionTurnStartedEvent.php` |
| SessionTurnResultsEvent | event | essential | `modules/flowdrop_session/src/Event/SessionTurnResultsEvent.php` |
| SessionStoppedEvent, SessionResetEvent, SessionTurnFailedEvent | event | supporting | `modules/flowdrop_session/src/Event/SessionResetEvent.php` |
| CronHooks (hook_cron via #[Hook] class) | hook | essential | `modules/flowdrop_session/src/Hook/CronHooks.php` |
| flowdrop_session_entity_base_field_info() — session_id on flowdrop_pip | hook | essential | `modules/flowdrop_session/flowdrop_session.module` |
| install/uninstall/update_10001 (playground-table migration) | hook | essential | `modules/flowdrop_session/flowdrop_session.install` |
| post_update_clean_linked_interrupt_request_messages | hook | essential | `modules/flowdrop_session/flowdrop_session.post_update.php` |
| ConcurrentTurnException | other | essential | `modules/flowdrop_session/src/Exception/ConcurrentTurnException.php` |
| Constants: Permissions / SessionStatus / MessageStatus / MessageRole / | other | essential | `modules/flowdrop_session/src/Constants/Permissions.php` |
| FlowDropSessionAccessControlHandler | other | essential | `modules/flowdrop_session/src/Access/FlowDropSessionAccessControlHandler.php` |
| FlowDropSessionMessageAccessControlHandler | other | essential | `modules/flowdrop_session/src/Access/FlowDropSessionMessageAccessControlHandler.php` |
| SessionMessageWorker (QueueWorker flowdrop_session_message) | plugin | essential | `modules/flowdrop_session/src/Plugin/QueueWorker/SessionMessageWorker.php` |
| DeferredMessageProcessor (flowdrop_session.deferred_message_processor) | service | essential | `modules/flowdrop_session/src/Service/DeferredMessageProcessor.php` |
| DeferredSchedulerInterface | service | essential | `modules/flowdrop_session/src/Service/DeferredSchedulerInterface.php` |
| MessageProcessorInterface | service | essential | `modules/flowdrop_session/src/Service/MessageProcessorInterface.php` |
| SessionExecutionService (flowdrop_session.execution_service) | service | essential | `modules/flowdrop_session/src/Service/SessionExecutionService.php` |
| SessionService (flowdrop_session.service, deprecated facade) | service | supporting | `modules/flowdrop_session/src/Service/SessionService.php` |
| SessionServiceInterface (deprecated) | service | supporting | `modules/flowdrop_session/src/Service/SessionServiceInterface.php` |
| RoomRepository (flowdrop_session.room_repository, RoomRepositoryInterface) | service | essential | `modules/flowdrop_session/src/Room/RoomRepository.php` |
| RoomWriter (flowdrop_session.room_writer, RoomWriterInterface) | service | essential | `modules/flowdrop_session/src/Room/RoomWriter.php` |
| RoomReader (flowdrop_session.room_reader, RoomReaderInterface) | service | essential | `modules/flowdrop_session/src/Room/RoomReader.php` |
| SessionRunControl (flowdrop_session.run_control) | service | essential | `modules/flowdrop_session/src/Service/SessionRunControl.php` |
| ToolArtifactParking (flowdrop_session.tool_artifact_parking) | service | essential | `modules/flowdrop_session/src/Service/ToolArtifactParking.php` |
| SessionApiNormalizer (flowdrop_session.api_normalizer) | service | essential | `modules/flowdrop_session/src/Serializer/SessionApiNormalizer.php` |
| SessionTurnService (flowdrop_session.turn_service) | service | essential | `modules/flowdrop_session/src/Service/SessionTurnService.php` |
| SessionTurnServiceInterface (aliased service) | service | essential | `modules/flowdrop_session/src/Service/SessionTurnServiceInterface.php` |
| MessageAnnotation constants | config | supporting | `modules/flowdrop_session/src/Constants/MessageAnnotation.php` |
| flowdrop.sessions menu link | config | supporting | `modules/flowdrop_session/flowdrop_session.links.menu.yml` |
| FlowDropSessionForm | form | supporting | `modules/flowdrop_session/src/Form/FlowDropSessionForm.php` |
| SessionFilterForm | form | supporting | `modules/flowdrop_session/src/Form/SessionFilterForm.php` |
| FlowDropSessionListBuilder | other | supporting | `modules/flowdrop_session/src/FlowDropSessionListBuilder.php` |
| logger.channel.flowdrop_session | service | supporting | `modules/flowdrop_session/flowdrop_session.services.yml` |
| SessionTurnApiController + route flowdrop_session.api.session.turn | controller | questionable | `modules/flowdrop_session/src/Controller/SessionTurnApiController.php` |
| flowdrop_session.api.session.turn (POST /api/flowdrop/session/{id}/tur | route | questionable | `modules/flowdrop_session/src/Controller/SessionTurnApiController.php` |

## flowdrop_node_type

Defines the `flowdrop_node_type` config entity — the catalog of available workflow node types (label, category, executor plugin, ports, config schema, visual type, exposure flags). It is the single source of truth for what nodes exist and how they look/configure: it serves the Svelte editor's node-catalog API (/api/flowdrop/nodes, /nodes/{id}/metadata, /port-config), resolves authoritative node metadata (NodeMetadataResolver + UiSchemaGenerator) consumed by flowdrop_workflow/runtime/pipeline/stategraph/trigger/chat, mints node types from imported workflow bundles (NodeTypeGenerator), and provi

| Unit | Kind | Tier | File |
|---|---|---|---|
| Config schema | config | essential | `modules/flowdrop_node_type/config/schema/flowdrop_node_type.schema.yml` |
| Permissions definitions | config | essential | `modules/flowdrop_node_type/flowdrop_node_type.permissions.yml` |
| flowdrop_node_type.info.yml | config | essential | `modules/flowdrop_node_type/flowdrop_node_type.info.yml` |
| flowdrop_node_type.settings default config (visual_types) | config | essential | `modules/flowdrop_node_type/config/install/flowdrop_node_type.settings.yml` |
| routing.yml (admin entity routes + API routes) | config | essential | `modules/flowdrop_node_type/flowdrop_node_type.routing.yml` |
| NodesController (node catalog API) | controller | essential | `modules/flowdrop_node_type/src/Controller/Api/NodesController.php` |
| NodeTypeGenerationResult | dto | essential | `modules/flowdrop_node_type/src/Service/NodeTypeGenerationResult.php` |
| FlowDropNodeType config entity | entity | essential | `modules/flowdrop_node_type/src/Entity/FlowDropNodeType.php` |
| FlowDropNodeTypeInterface | entity | essential | `modules/flowdrop_node_type/src/FlowDropNodeTypeInterface.php` |
| flowdrop_node_type_update_10001–10005 (update hooks) | hook | essential | `modules/flowdrop_node_type/flowdrop_node_type.install` |
| FlowDropNodeTypeManagerInterface (service alias) | service | essential | `modules/flowdrop_node_type/src/Service/FlowDropNodeTypeManagerInterface.php` |
| NodeTypeGeneratorInterface | service | essential | `modules/flowdrop_node_type/src/Service/NodeTypeGeneratorInterface.php` |
| flowdrop_node_type.generator (NodeTypeGenerator) | service | essential | `modules/flowdrop_node_type/src/Service/NodeTypeGenerator.php` |
| flowdrop_node_type.manager (FlowDropNodeTypeManager) | service | essential | `modules/flowdrop_node_type/src/Service/FlowDropNodeTypeManager.php` |
| flowdrop_node_type.metadata_resolver (NodeMetadataResolver) | service | essential | `modules/flowdrop_node_type/src/Service/NodeMetadataResolver.php` |
| flowdrop_node_type.uischema_generator (UiSchemaGenerator) | service | essential | `modules/flowdrop_node_type/src/Service/UiSchemaGenerator.php` |
| Libraries (admin, gateway_visual_type, plugin_selection_autosubmit) | config | supporting | `modules/flowdrop_node_type/flowdrop_node_type.libraries.yml` |
| Menu/action/task links | config | supporting | `modules/flowdrop_node_type/flowdrop_node_type.links.menu.yml` |
| FlowDropNodeTypeForm (entity add/edit form) | form | supporting | `modules/flowdrop_node_type/src/Form/FlowDropNodeTypeForm.php` |
| NodeTypeFilterForm | form | supporting | `modules/flowdrop_node_type/src/Form/NodeTypeFilterForm.php` |
| NodeTypeFormSectionsTrait + NodeTypePluginHelperTrait | form | supporting | `modules/flowdrop_node_type/src/Form/Trait/NodeTypeFormSectionsTrait.php` |
| VisualTypesSettingsForm | form | supporting | `modules/flowdrop_node_type/src/Form/VisualTypesSettingsForm.php` |
| admin.css (admin theme) | js | supporting | `modules/flowdrop_node_type/css/admin.css` |
| gateway-visual-type.js | js | supporting | `modules/flowdrop_node_type/js/gateway-visual-type.js` |
| plugin-selection-autosubmit.js | js | supporting | `modules/flowdrop_node_type/js/plugin-selection-autosubmit.js` |
| FlowDropNodeTypeListBuilder | other | supporting | `modules/flowdrop_node_type/src/FlowDropNodeTypeListBuilder.php` |
| NodeTypeFormSectionsTrait | other | supporting | `modules/flowdrop_node_type/src/Form/Trait/NodeTypeFormSectionsTrait.php` |
| NodeTypePluginHelperTrait | other | supporting | `modules/flowdrop_node_type/src/Form/Trait/NodeTypePluginHelperTrait.php` |
| css/admin.css (admin theme styles) | other | supporting | `modules/flowdrop_node_type/css/admin.css` |
| Admin entity routes (list/add/edit/delete/visual) | route | supporting | `modules/flowdrop_node_type/flowdrop_node_type.routing.yml` |
| flowdrop_node_type.api.nodes.validate_config (POST /api/flowdrop/nodes | route | questionable | `modules/flowdrop_node_type/src/Controller/Api/NodesController.php` |

## flowdrop_workflow_executor

Enables running FlowDrop workflows from other workflows and programmatically: it ships three node-processor plugins (generic WorkflowExecutor, typed per-workflow WorkflowNode derivatives, and WorkflowResultsRetriever for async results), a shared WorkflowExecutionService supporting sync (job), async (job_async, via interrupts + pipeline-completion sentinel cascade), and fire-and-forget (queue worker) execution modes, plus a public WorkflowLauncher service and a POST /api/flowdrop/workflow/{id}/run API endpoint that launch a workflow run with schema-resolved inputs (deferring sync-orchestrator p

| Unit | Kind | Tier | File |
|---|---|---|---|
| Module info / dependency declaration | config | essential | `modules/flowdrop_workflow_executor/flowdrop_workflow_executor.info.yml` |
| Node type: workflow_executor (config/install) | config | essential | `modules/flowdrop_workflow_executor/config/install/flowdrop_node_type.flowdrop_node_type.workflow_executor.yml` |
| Node type: workflow_results_retriever (config/install) | config | essential | `modules/flowdrop_workflow_executor/config/install/flowdrop_node_type.flowdrop_node_type.workflow_results_retriever.yml` |
| flowdrop_workflow_executor.services.yml (service wiring incl. logger c | config | essential | `modules/flowdrop_workflow_executor/flowdrop_workflow_executor.services.yml` |
| WorkflowLaunchApiController | controller | essential | `modules/flowdrop_workflow_executor/src/Controller/WorkflowLaunchApiController.php` |
| LaunchOptions | dto | essential | `modules/flowdrop_workflow_executor/src/DTO/LaunchOptions.php` |
| LaunchResult | dto | essential | `modules/flowdrop_workflow_executor/src/DTO/LaunchResult.php` |
| PipelineCompletionSentinelMessage | dto | essential | `modules/flowdrop_workflow_executor/src/Message/PipelineCompletionSentinelMessage.php` |
| WorkflowExecutionMode enum | dto | essential | `modules/flowdrop_workflow_executor/src/Enum/WorkflowExecutionMode.php` |
| WorkflowExecutionResult | dto | essential | `modules/flowdrop_workflow_executor/src/DTO/WorkflowExecutionResult.php` |
| WorkflowExecutionStatus enum | dto | essential | `modules/flowdrop_workflow_executor/src/Enum/WorkflowExecutionStatus.php` |
| PipelineCompletionSubscriber | event | essential | `modules/flowdrop_workflow_executor/src/EventSubscriber/PipelineCompletionSubscriber.php` |
| InvalidLaunchInputException | other | essential | `modules/flowdrop_workflow_executor/src/Exception/InvalidLaunchInputException.php` |
| WorkflowExecutionServiceInterface | other | essential | `modules/flowdrop_workflow_executor/src/Service/WorkflowExecutionServiceInterface.php` |
| WorkflowLaunchException (base) | other | essential | `modules/flowdrop_workflow_executor/src/Exception/WorkflowLaunchException.php` |
| WorkflowLaunchValidationException | other | essential | `modules/flowdrop_workflow_executor/src/Exception/WorkflowLaunchValidationException.php` |
| WorkflowLauncherInterface | other | essential | `modules/flowdrop_workflow_executor/src/Service/WorkflowLauncherInterface.php` |
| WorkflowExecutionHandler interrupt handler (id: workflow_execution) | plugin | essential | `modules/flowdrop_workflow_executor/src/Plugin/InterruptHandler/WorkflowExecutionHandler.php` |
| WorkflowExecutionQueueWorker (id: workflow_executor_queue) | plugin | essential | `modules/flowdrop_workflow_executor/src/Plugin/QueueWorker/WorkflowExecutionQueueWorker.php` |
| WorkflowExecutor node processor (id: workflow_executor) | plugin | essential | `modules/flowdrop_workflow_executor/src/Plugin/FlowDropNodeProcessor/WorkflowExecutor.php` |
| WorkflowNode derivative processor (id: flowdrop_workflow:<id>) | plugin | essential | `modules/flowdrop_workflow_executor/src/Plugin/FlowDropNodeProcessor/WorkflowNode.php` |
| WorkflowNodeDeriver | plugin | essential | `modules/flowdrop_workflow_executor/src/Plugin/Deriver/WorkflowNodeDeriver.php` |
| WorkflowResultsRetriever node processor (id: workflow_results_retrieve | plugin | essential | `modules/flowdrop_workflow_executor/src/Plugin/FlowDropNodeProcessor/WorkflowResultsRetriever.php` |
| flowdrop_workflow_executor.api.workflow.run | route | essential | `modules/flowdrop_workflow_executor/flowdrop_workflow_executor.routing.yml` |
| PipelineCompletionSentinelMessageHandler | service | essential | `modules/flowdrop_workflow_executor/src/Handler/PipelineCompletionSentinelMessageHandler.php` |
| flowdrop_workflow_executor.deferred_pipeline_processor | service | essential | `modules/flowdrop_workflow_executor/src/Service/DeferredPipelineProcessor.php` |
| flowdrop_workflow_executor.launcher (WorkflowLauncher) | service | essential | `modules/flowdrop_workflow_executor/src/Service/WorkflowLauncher.php` |
| flowdrop_workflow_executor.service (WorkflowExecutionService) | service | essential | `modules/flowdrop_workflow_executor/src/Service/WorkflowExecutionService.php` |

## flowdrop_pipeline

Provides the FlowDropPipeline content entity (plus a FlowDropPipelineType bundle config entity) that tracks the execution state of a complete workflow run and groups its constituent flowdrop_job entities. It owns pipeline lifecycle state (status, paused-reason, pending interrupts, lineage parent/root ids, execution context), the JobGenerationService that expands a workflow DTO into per-node job entities (dispatching JobCreatedEvent/PipelineJobsGeneratedEvent), a lineage resolver used by flowdrop_session, admin UI (pipeline list/detail pages, filter form, type management), a read-only JSON API 

| Unit | Kind | Tier | File |
|---|---|---|---|
| default pipeline type install config | config | essential | `modules/flowdrop_pipeline/config/install/flowdrop_pipeline.flowdrop_pipeline_type.default.yml` |
| flowdrop_pipeline.entity_type.schema.yml config schema | config | essential | `modules/flowdrop_pipeline/config/schema/flowdrop_pipeline.entity_type.schema.yml` |
| flowdrop_pipeline.permissions.yml | config | essential | `modules/flowdrop_pipeline/flowdrop_pipeline.permissions.yml` |
| flowdrop_pipeline.routing.yml (13 routes) | config | essential | `modules/flowdrop_pipeline/flowdrop_pipeline.routing.yml` |
| flowdrop_pipeline.services.yml | config | essential | `modules/flowdrop_pipeline/flowdrop_pipeline.services.yml` |
| module metadata (info.yml, services.yml, README.md) | config | essential | `modules/flowdrop_pipeline/flowdrop_pipeline.info.yml` |
| PipelineApiController (GET pipeline / status / logs / workflow pipelin | controller | essential | `modules/flowdrop_pipeline/src/Controller/PipelineApiController.php` |
| FlowDropPipeline content entity | entity | essential | `modules/flowdrop_pipeline/src/Entity/FlowDropPipeline.php` |
| FlowDropPipelineInterface | entity | essential | `modules/flowdrop_pipeline/src/Entity/FlowDropPipelineInterface.php` |
| FlowDropPipelineRuntimeInterface | entity | essential | `modules/flowdrop_pipeline/src/Entity/FlowDropPipelineRuntimeInterface.php` |
| FlowDropPipelineType bundle config entity | entity | essential | `modules/flowdrop_pipeline/src/Entity/FlowDropPipelineType.php` |
| flowdrop_pipeline.install (hook_uninstall + update_10001-10003) | hook | essential | `modules/flowdrop_pipeline/flowdrop_pipeline.install` |
| flowdrop_pipeline.post_update.php (backfill_session_and_pending_interr | hook | essential | `modules/flowdrop_pipeline/flowdrop_pipeline.post_update.php` |
| FlowDropPipelineAccessControlHandler | other | essential | `modules/flowdrop_pipeline/src/FlowDropPipelineAccessControlHandler.php` |
| PausedReason constants | other | essential | `modules/flowdrop_pipeline/src/Constants/PausedReason.php` |
| Permissions constants | other | essential | `modules/flowdrop_pipeline/src/Constants/Permissions.php` |
| PipelineStatus constants | other | essential | `modules/flowdrop_pipeline/src/Constants/PipelineStatus.php` |
| flowdrop_pipeline.routing.yml (entity list/view, type CRUD, admin ops, | route | essential | `modules/flowdrop_pipeline/flowdrop_pipeline.routing.yml` |
| PipelineLineageResolver | service | essential | `modules/flowdrop_pipeline/src/Service/PipelineLineageResolver.php` |
| flowdrop_pipeline.job_generation (JobGenerationService) | service | essential | `modules/flowdrop_pipeline/src/Service/JobGenerationService.php` |
| flowdrop:pipeline:trace drush command | command | supporting | `modules/flowdrop_pipeline/src/Drush/Commands/PipelineTraceCommands.php` |
| admin links (menu, task, action, contextual) | config | supporting | `modules/flowdrop_pipeline/flowdrop_pipeline.links.menu.yml` |
| config/install: system.action delete/save actions | config | supporting | `modules/flowdrop_pipeline/config/install/system.action.flowdrop_pipeline_delete_action.yml` |
| flowdrop_pipeline.links.action.yml | config | supporting | `modules/flowdrop_pipeline/flowdrop_pipeline.links.action.yml` |
| flowdrop_pipeline.links.contextual.yml | config | supporting | `modules/flowdrop_pipeline/flowdrop_pipeline.links.contextual.yml` |
| flowdrop_pipeline.links.task.yml | config | supporting | `modules/flowdrop_pipeline/flowdrop_pipeline.links.task.yml` |
| pipeline_detail library + CSS | config | supporting | `modules/flowdrop_pipeline/flowdrop_pipeline.libraries.yml` |
| system.action save/delete pipeline actions | config | supporting | `modules/flowdrop_pipeline/config/install/system.action.flowdrop_pipeline_save_action.yml` |
| PipelineController (admin: listJobs, generateJobs, clearJobs, rerunPip | controller | supporting | `modules/flowdrop_pipeline/src/Controller/PipelineController.php` |
| JobCreatedEvent | event | supporting | `modules/flowdrop_pipeline/src/Event/JobCreatedEvent.php` |
| PipelineJobsGeneratedEvent | event | supporting | `modules/flowdrop_pipeline/src/Event/PipelineJobsGeneratedEvent.php` |
| FlowDropPipelineForm (entity add/edit) | form | supporting | `modules/flowdrop_pipeline/src/Form/FlowDropPipelineForm.php` |
| FlowDropPipelineTypeForm | form | supporting | `modules/flowdrop_pipeline/src/Form/FlowDropPipelineTypeForm.php` |
| PipelineFilterForm | form | supporting | `modules/flowdrop_pipeline/src/Form/PipelineFilterForm.php` |
| UserHooks (user_cancel / user_predelete cleanup) | hook | supporting | `modules/flowdrop_pipeline/src/Hook/UserHooks.php` |
| flowdrop_pipeline.module (hook_theme + template_preprocess_flowdrop_pi | hook | supporting | `modules/flowdrop_pipeline/flowdrop_pipeline.module` |
| FlowDropPipelineListBuilder | other | supporting | `modules/flowdrop_pipeline/src/FlowDropPipelineListBuilder.php` |
| FlowDropPipelineTypeListBuilder | other | supporting | `modules/flowdrop_pipeline/src/FlowDropPipelineTypeListBuilder.php` |
| css/flowdrop-pipeline-detail.css | other | supporting | `modules/flowdrop_pipeline/css/flowdrop-pipeline-detail.css` |
| flowdrop-pipeline.html.twig detail template | other | supporting | `modules/flowdrop_pipeline/templates/flowdrop-pipeline.html.twig` |

## flowdrop_orchestration

Base-layer contracts module for FlowDrop workflow execution (per module layering, it is one of the three foundation packages with no intra-package deps). It defines the orchestrator plugin system (attribute, plugin base/interface, plugin manager with flowdrop_orchestrator_info alter hook), the OrchestratorHelper service that resolves/validates orchestrator instances (sync, async, pipeline, stategraph types implemented in downstream modules), the OrchestrationRequest/Response DTOs, the immutable snapshot DTOs (WorkflowSnapshot, NodeSnapshot, IteratorState, Message) used for checkpointing/resume

| Unit | Kind | Tier | File |
|---|---|---|---|
| Module definition (info.yml) | config | essential | `modules/flowdrop_orchestration/flowdrop_orchestration.info.yml` |
| flowdrop_orchestration.services.yml | config | essential | `modules/flowdrop_orchestration/flowdrop_orchestration.services.yml` |
| IteratorState | dto | essential | `modules/flowdrop_orchestration/src/DTO/Snapshot/IteratorState.php` |
| Message (chat message DTO) | dto | essential | `modules/flowdrop_orchestration/src/DTO/Snapshot/Message.php` |
| NodeSnapshot | dto | essential | `modules/flowdrop_orchestration/src/DTO/Snapshot/NodeSnapshot.php` |
| OrchestrationRequest | dto | essential | `modules/flowdrop_orchestration/src/DTO/Orchestrator/OrchestrationRequest.php` |
| OrchestrationResponse | dto | essential | `modules/flowdrop_orchestration/src/DTO/Orchestrator/OrchestrationResponse.php` |
| PersistedInterruptInterface | dto | essential | `modules/flowdrop_orchestration/src/DTO/PersistedInterruptInterface.php` |
| ResolvedInterruptInterface | dto | essential | `modules/flowdrop_orchestration/src/DTO/ResolvedInterruptInterface.php` |
| WorkflowSnapshot | dto | essential | `modules/flowdrop_orchestration/src/DTO/Snapshot/WorkflowSnapshot.php` |
| FlowDropInterruptException | other | essential | `modules/flowdrop_orchestration/src/Exception/FlowDropInterruptException.php` |
| InterruptEntityCarrierInterface | other | essential | `modules/flowdrop_orchestration/src/Exception/InterruptEntityCarrierInterface.php` |
| InterruptExceptionInterface | other | essential | `modules/flowdrop_orchestration/src/Exception/InterruptExceptionInterface.php` |
| Orchestrator attribute | plugin | essential | `modules/flowdrop_orchestration/src/Attribute/Orchestrator.php` |
| OrchestratorPluginBase | plugin | essential | `modules/flowdrop_orchestration/src/Plugin/Orchestrator/OrchestratorPluginBase.php` |
| OrchestratorPluginInterface | plugin | essential | `modules/flowdrop_orchestration/src/Plugin/Orchestrator/OrchestratorPluginInterface.php` |
| OrchestratorHelperInterface | service | essential | `modules/flowdrop_orchestration/src/Service/Orchestrator/OrchestratorHelperInterface.php` |
| OrchestratorInterface | service | essential | `modules/flowdrop_orchestration/src/Service/Orchestrator/OrchestratorInterface.php` |
| flowdrop_orchestration.helper (OrchestratorHelper) | service | essential | `modules/flowdrop_orchestration/src/Service/Orchestrator/OrchestratorHelper.php` |
| flowdrop_orchestration.plugin_manager (OrchestratorPluginManager) | service | essential | `modules/flowdrop_orchestration/src/Service/Orchestrator/OrchestratorPluginManager.php` |
| logger.channel.flowdrop_orchestration | service | supporting | `modules/flowdrop_orchestration/flowdrop_orchestration.services.yml` |

## flowdrop_job

Defines the FlowDrop Job content entity — one record per workflow-node execution unit — tracking status (idle/pending/running/completed/failed/cancelled/skipped/interrupted), input/output payloads, dependencies (depends_on), timing, and ownership. It is the persistence layer consumed by flowdrop_runtime (DrupalJobStorage, orchestrators) and flowdrop_pipeline. The module also ships a bundle config entity (flowdrop_job_type), admin UI (list/filter/forms/detail page with dependency navigator), per-job permissions with an ownership-aware access handler, a small read-only JSON API

| Unit | Kind | Tier | File |
|---|---|---|---|
| Default job type install config | config | essential | `modules/flowdrop_job/config/install/flowdrop_job.flowdrop_job_type.default.yml` |
| Module info / dependencies | config | essential | `modules/flowdrop_job/flowdrop_job.info.yml` |
| Permissions definitions | config | essential | `modules/flowdrop_job/flowdrop_job.permissions.yml` |
| FlowDropJob content entity | entity | essential | `modules/flowdrop_job/src/Entity/FlowDropJob.php` |
| FlowDropJobInterface | entity | essential | `modules/flowdrop_job/src/FlowDropJobInterface.php` |
| FlowDropJobType bundle config entity | entity | essential | `modules/flowdrop_job/src/Entity/FlowDropJobType.php` |
| FlowDropJobAccessControlHandler | other | essential | `modules/flowdrop_job/src/FlowDropJobAccessControlHandler.php` |
| JobStatus constants | other | essential | `modules/flowdrop_job/src/Constants/JobStatus.php` |
| Permissions constants | other | essential | `modules/flowdrop_job/src/Constants/Permissions.php` |
| Admin link definitions (menu/task/action/contextual) | config | supporting | `modules/flowdrop_job/flowdrop_job.links.menu.yml` |
| Bulk-action configs (save/delete flowdrop_job) | config | supporting | `modules/flowdrop_job/config/install/system.action.flowdrop_job_delete_action.yml` |
| Config schema for flowdrop_job_type | config | supporting | `modules/flowdrop_job/config/schema/flowdrop_job.entity_type.schema.yml` |
| UserHooks service registration | config | supporting | `modules/flowdrop_job/flowdrop_job.services.yml` |
| job_detail library + CSS | config | supporting | `modules/flowdrop_job/flowdrop_job.libraries.yml` |
| FlowDropJobForm (add/edit) | form | supporting | `modules/flowdrop_job/src/Form/FlowDropJobForm.php` |
| FlowDropJobTypeForm (add/edit) | form | supporting | `modules/flowdrop_job/src/Form/FlowDropJobTypeForm.php` |
| JobFilterForm | form | supporting | `modules/flowdrop_job/src/Form/JobFilterForm.php` |
| UserHooks (user_cancel / user cleanup) | hook | supporting | `modules/flowdrop_job/src/Hook/UserHooks.php` |
| flowdrop_job.install: hook_uninstall job purge | hook | supporting | `modules/flowdrop_job/flowdrop_job.install` |
| flowdrop_job.module: hook_theme + template_preprocess_flowdrop_job + d | hook | supporting | `modules/flowdrop_job/flowdrop_job.module` |
| job_detail library + CSS + twig template | js | supporting | `modules/flowdrop_job/flowdrop_job.libraries.yml` |
| FlowDropJobListBuilder | other | supporting | `modules/flowdrop_job/src/FlowDropJobListBuilder.php` |
| FlowDropJobTypeListBuilder | other | supporting | `modules/flowdrop_job/src/FlowDropJobTypeListBuilder.php` |
| flowdrop-job.html.twig template | other | supporting | `modules/flowdrop_job/templates/flowdrop-job.html.twig` |
| Admin routes: jobs list, job view, job-type CRUD | route | supporting | `modules/flowdrop_job/flowdrop_job.routing.yml` |
| JobApiController (GET pipeline jobs / job-status / single job) | controller | questionable | `modules/flowdrop_job/src/Controller/JobApiController.php` |

## flowdrop_chat

Provides the LLM chat backend for AI-assisted workflow building in the FlowDrop editor. Exposes a CSRF-protected, flood-limited REST API (send message / get history / clear history per workflow) backed by ChatService, which builds a node-type-aware system prompt (SystemPromptBuilder), calls the configured LLM via the ai module provider abstraction (ChatLlmClient), and persists chat history through flowdrop_memory under the 'chat' scope. Supports two processing modes selectable in the admin settings form: a builtin PHP pipeline (default) and a workflow mode that routes chat through shipped Flow

| Unit | Kind | Tier | File |
|---|---|---|---|
| Default settings config (flowdrop_chat.settings) | config | essential | `modules/flowdrop_chat/config/install/flowdrop_chat.settings.yml` |
| Module manifest (flowdrop_chat.info.yml) | config | essential | `modules/flowdrop_chat/flowdrop_chat.info.yml` |
| flowdrop_chat.permissions.yml (use / administer flowdrop_chat) | config | essential | `modules/flowdrop_chat/flowdrop_chat.permissions.yml` |
| flowdrop_chat.services.yml (service wiring incl. logger channel) | config | essential | `modules/flowdrop_chat/flowdrop_chat.services.yml` |
| flowdrop_node_type build_system_prompt (shipped node type) | config | essential | `modules/flowdrop_chat/config/install/flowdrop_node_type.flowdrop_node_type.build_system_prompt.yml` |
| flowdrop_node_type get_node_types (shipped node type) | config | essential | `modules/flowdrop_chat/config/install/flowdrop_node_type.flowdrop_node_type.get_node_types.yml` |
| ChatApiController | controller | essential | `modules/flowdrop_chat/src/Controller/ChatApiController.php` |
| BuildSystemPrompt (FlowDropNodeProcessor id: build_system_prompt) | plugin | essential | `modules/flowdrop_chat/src/Plugin/FlowDropNodeProcessor/BuildSystemPrompt.php` |
| GetNodeTypes (FlowDropNodeProcessor id: get_node_types) | plugin | essential | `modules/flowdrop_chat/src/Plugin/FlowDropNodeProcessor/GetNodeTypes.php` |
| flowdrop_chat.api.send_message (POST /api/flowdrop/workflows/{workflow | route | essential | `modules/flowdrop_chat/flowdrop_chat.routing.yml` |
| flowdrop_chat.chat_service (ChatService + ChatServiceInterface) | service | essential | `modules/flowdrop_chat/src/Service/ChatService.php` |
| flowdrop_chat.llm_client (ChatLlmClient + interface) | service | essential | `modules/flowdrop_chat/src/Service/ChatLlmClient.php` |
| flowdrop_chat.system_prompt_builder (SystemPromptBuilder + interface) | service | essential | `modules/flowdrop_chat/src/Service/SystemPromptBuilder.php` |
| Config schema (flowdrop_chat.schema.yml) | config | supporting | `modules/flowdrop_chat/config/schema/flowdrop_chat.schema.yml` |
| Workflow config: flowdrop_chat_processor **[demo]** — shipped sample chat-builder workflow (superseded by v2); nothing in code references it, and it depends on node types from the external flowdrop_ai_provider module | config | supporting | `modules/flowdrop_chat/config/install/flowdrop_workflow.flowdrop_workflow.flowdrop_chat_processor.yml` |
| Workflow config: flowdrop_chat_processor_v2 **[demo]** — shipped sample chat-builder workflow; ChatService only loads a configured workflow ID (default empty), and it depends on node types from the external flowdrop_ai_provider module | config | supporting | `modules/flowdrop_chat/config/install/flowdrop_workflow.flowdrop_workflow.flowdrop_chat_processor_v2.yml` |
| ChatSettingsForm | form | supporting | `modules/flowdrop_chat/src/Form/ChatSettingsForm.php` |
| flowdrop_chat_uninstall() | hook | supporting | `modules/flowdrop_chat/flowdrop_chat.install` |
| logger.channel.flowdrop_chat | service | supporting | `modules/flowdrop_chat/flowdrop_chat.services.yml` |

## flowdrop_node_category

Defines the `flowdrop_node_category` config entity — a lightweight taxonomy (id, label, description, icon, color, enabled) used to group workflow node types into logical sections of the editor palette. It ships 14 default categories as install config (ai, agents, inputs, outputs, logic, data, processing, models, prompts, tools, memories, embeddings, vector_stores, bundles, helpers), provides a standard Drupal admin CRUD UI (list builder with sorting/paging, add/edit form with icon picker, auto-generated AdminHtmlRouteProvider routes under /admin/flowdrop/config/categories), and exposes one rea

| Unit | Kind | Tier | File |
|---|---|---|---|
| Config schema for flowdrop_node_category.flowdrop_node_category.* | config | essential | `modules/flowdrop_node_category/config/schema/flowdrop_node_category.schema.yml` |
| Default category config entities (14 files: agents, ai, bundles, data, | config | essential | `modules/flowdrop_node_category/config/install/flowdrop_node_category.flowdrop_node_category.*.yml` |
| Default category configs (15 files: agents, ai, bundles, data, embeddi | config | essential | `modules/flowdrop_node_category/config/install/` |
| Module info (flowdrop_node_category.info.yml) | config | essential | `modules/flowdrop_node_category/flowdrop_node_category.info.yml` |
| Permissions definitions (administer / view flowdrop_node_category) | config | essential | `modules/flowdrop_node_category/flowdrop_node_category.permissions.yml` |
| CategoriesController::getCategories | controller | essential | `modules/flowdrop_node_category/src/Controller/Api/CategoriesController.php` |
| FlowDropNodeCategory config entity type | entity | essential | `modules/flowdrop_node_category/src/Entity/FlowDropNodeCategory.php` |
| FlowDropNodeCategoryInterface | other | essential | `modules/flowdrop_node_category/src/FlowDropNodeCategoryInterface.php` |
| GET /api/flowdrop/categories (flowdrop_node_category.api.categories) | route | essential | `modules/flowdrop_node_category/flowdrop_node_category.routing.yml` |
| Action link (Add category on collection) | config | supporting | `modules/flowdrop_node_category/flowdrop_node_category.links.action.yml` |
| Admin menu link (Categories under flowdrop.config) | config | supporting | `modules/flowdrop_node_category/flowdrop_node_category.links.menu.yml` |
| FlowDropNodeCategoryForm (add/edit) | form | supporting | `modules/flowdrop_node_category/src/Form/FlowDropNodeCategoryForm.php` |
| FlowDropNodeCategoryListBuilder | other | supporting | `modules/flowdrop_node_category/src/FlowDropNodeCategoryListBuilder.php` |
| Permissions constants (ADMINISTER, VIEW) | other | supporting | `modules/flowdrop_node_category/src/Constants/Permissions.php` |

## flowdrop_orchestration_connector

Bridges FlowDrop workflows to external automation platforms (e.g. Activepieces) via the contrib drupal/orchestration module. It registers a tagged orchestration services provider that exposes every workflow containing an "Orchestration Trigger" node as a discoverable/executable service on the Orchestration API (/orchestration/services, /orchestration/service/execute), an InvokeTriggerService that translates external invocations into FlowDrop's standard orchestrator/pipeline execution, an event-type plugin (orchestration.invoke) and trigger node processor plus its installed node-type config so 

!!! note "Corrected after generation"
    `PipelineEventSubscriber` (webhook dispatch) was deleted in the 2026-08 connector
    realignment — it listened on an event no entity-backed orchestrator emits, so it
    could never have fired. Its row is removed and the unit count adjusted; the rest of
    this section is as generated on 2026-07-27.

| Unit | Kind | Tier | File |
|---|---|---|---|
| flowdrop_node_type.orchestration_trigger install config | config | essential | `modules/flowdrop_orchestration_connector/config/install/flowdrop_node_type.flowdrop_node_type.orchestration_trigger.yml` |
| flowdrop_orchestration_connector.info.yml | config | essential | `modules/flowdrop_orchestration_connector/flowdrop_orchestration_connector.info.yml` |
| flowdrop_orchestration_connector.services.yml (incl. logger.channel.fl | config | essential | `modules/flowdrop_orchestration_connector/flowdrop_orchestration_connector.services.yml` |
| PollEventSubscriber (orchestration poll feed 'flowdrop_pipelines') | event | essential | `modules/flowdrop_orchestration_connector/src/EventSubscriber/PollEventSubscriber.php` |
| OrchestrationInvoke event type (orchestration.invoke) | plugin | essential | `modules/flowdrop_orchestration_connector/src/Plugin/FlowDropEventType/OrchestrationInvoke.php` |
| OrchestrationTrigger node processor (orchestration_trigger) | plugin | essential | `modules/flowdrop_orchestration_connector/src/Plugin/FlowDropNodeProcessor/OrchestrationTrigger.php` |
| flowdrop_orchestration_connector.invoke_trigger_service (InvokeTrigger | service | essential | `modules/flowdrop_orchestration_connector/src/Service/InvokeTriggerService.php` |
| flowdrop_orchestration_connector.services_provider (ServicesProvider) | service | essential | `modules/flowdrop_orchestration_connector/src/ServicesProvider.php` |
| logger.channel.flowdrop_orchestration_connector | service | supporting | `modules/flowdrop_orchestration_connector/flowdrop_orchestration_connector.services.yml` |

## flowdrop_playground

Interactive playground for manually testing and running FlowDrop workflows through a chat-based interface. Provides (1) a JSON API under /api/flowdrop/.../playground/* that the Svelte playground app (fdnpm) uses to list/create/delete sessions, exchange messages (which drives workflow execution via flowdrop_session's turn service), poll message status, and stop/reset execution; and (2) admin UI pages: a per-workflow sessions list, a session-add form, a bare-page single-session playground rendering the flowdrop_ui_components:playground SDC component, plus a settings form (auto-run, timeouts, ret

| Unit | Kind | Tier | File |
|---|---|---|---|
| flowdrop_playground.info.yml | config | essential | `modules/flowdrop_playground/flowdrop_playground.info.yml` |
| flowdrop_playground.settings default config + schema | config | essential | `modules/flowdrop_playground/config/install/flowdrop_playground.settings.yml` |
| permissions.yml (administer flowdrop_playground) | config | essential | `modules/flowdrop_playground/flowdrop_playground.permissions.yml` |
| PlaygroundApiController | controller | essential | `modules/flowdrop_playground/src/Controller/PlaygroundApiController.php` |
| PlaygroundController | controller | essential | `modules/flowdrop_playground/src/Controller/PlaygroundController.php` |
| Playground API routes (10) | route | essential | `modules/flowdrop_playground/flowdrop_playground.routing.yml` |
| Menu/task/action links | config | supporting | `modules/flowdrop_playground/flowdrop_playground.links.task.yml` |
| libraries.yml — 'playground' library (css/playground.css + ui_componen | config | supporting | `modules/flowdrop_playground/flowdrop_playground.libraries.yml` |
| links.action.yml — New Playground Session / Back to Playground Session | config | supporting | `modules/flowdrop_playground/flowdrop_playground.links.action.yml` |
| links.menu.yml — Playground settings menu link under flowdrop.config | config | supporting | `modules/flowdrop_playground/flowdrop_playground.links.menu.yml` |
| services.yml (logger.channel.flowdrop_playground + skip_procedural_hoo | config | supporting | `modules/flowdrop_playground/flowdrop_playground.services.yml` |
| JobLogObserver | event | essential | `modules/flowdrop_playground/src/EventSubscriber/JobLogObserver.php` |
| RunOutcomeObserver | event | essential | `modules/flowdrop_playground/src/EventSubscriber/RunOutcomeObserver.php` |
| SessionNoticeObserver | event | essential | `modules/flowdrop_playground/src/EventSubscriber/SessionNoticeObserver.php` |
| TurnFailureObserver | event | essential | `modules/flowdrop_playground/src/EventSubscriber/TurnFailureObserver.php` |
| PlaygroundSettingsForm | form | supporting | `modules/flowdrop_playground/src/Form/PlaygroundSettingsForm.php` |
| WorkflowSessionAddForm | form | supporting | `modules/flowdrop_playground/src/Form/WorkflowSessionAddForm.php` |
| flowdrop_playground_uninstall | hook | supporting | `modules/flowdrop_playground/flowdrop_playground.install` |
| playground library (css/playground.css) | js | supporting | `modules/flowdrop_playground/flowdrop_playground.libraries.yml` |
| playground.css theme stylesheet | js | supporting | `modules/flowdrop_playground/css/playground.css` |
| Permissions constants | other | supporting | `modules/flowdrop_playground/src/Constants/Permissions.php` |

## flowdrop_ui_components

Foundational, dependency-free UI module for FlowDrop. It ships (1) a design system of Single Directory Components (SDC) plus CSS token/layout libraries used by the FlowDrop dashboard and per-entity admin pages, (2) the vendored @flowdrop/flowdrop Svelte bundle (flowdrop.es.js/flowdrop.css) that powers the workflow editor, playground and schema-form mounts, and (3) small PHP services other modules use to render those mounts: an endpoint/CSRF config generator for the editor's API calls, a bare-page renderer for fullscreen editor pages, a UI-config builder that merges site defaults into the edito

| Unit | Kind | Tier | File |
|---|---|---|---|
| CSS libraries: design-tokens, base, theme-layer, dashboard-layout, ful | config | essential | `modules/flowdrop_ui_components/flowdrop_ui_components.libraries.yml` |
| flowdrop_ui_components.settings default config | config | essential | `modules/flowdrop_ui_components/config/install/flowdrop_ui_components.settings.yml` |
| install/update hooks (update_10001..10004) | hook | essential | `modules/flowdrop_ui_components/flowdrop_ui_components.install` |
| flowdrop library (vendored @flowdrop/flowdrop 2.0.0-beta.10 bundle) | js | essential | `modules/flowdrop_ui_components/flowdrop_ui_components.libraries.yml` |
| SDC editor component | other | essential | `modules/flowdrop_ui_components/components/editor/editor.twig` |
| SDC playground component | other | essential | `modules/flowdrop_ui_components/components/playground/playground.twig` |
| UiConfigBuilder helper | other | essential | `modules/flowdrop_ui_components/src/Helper/UiConfigBuilder.php` |
| flowdrop_ui_components.bare_page_renderer (BarePageRenderer) | service | essential | `modules/flowdrop_ui_components/src/Render/BarePageRenderer.php` |
| flowdrop_ui_components.endpoint_config (FlowDropEndpointConfigService) | service | essential | `modules/flowdrop_ui_components/src/Service/FlowDropEndpointConfigService.php` |
| config schema flowdrop_ui_components.settings | config | supporting | `modules/flowdrop_ui_components/config/schema/flowdrop_ui_components.schema.yml` |
| UiSettingsForm + route flowdrop_ui_components.settings + menu link | form | supporting | `modules/flowdrop_ui_components/src/Form/UiSettingsForm.php` |
| LibraryDefaultSettings constants | other | supporting | `modules/flowdrop_ui_components/src/Constants/LibraryDefaultSettings.php` |
| SDC action-link component | other | supporting | `modules/flowdrop_ui_components/components/action-link/action-link.twig` |
| SDC data-viewer component | other | supporting | `modules/flowdrop_ui_components/components/data-viewer/data-viewer.twig` |
| SDC dependency-navigator component | other | supporting | `modules/flowdrop_ui_components/components/dependency-navigator/dependency-navigator.twig` |
| SDC detail-grid component | other | supporting | `modules/flowdrop_ui_components/components/detail-grid/detail-grid.twig` |
| SDC detail-section component | other | supporting | `modules/flowdrop_ui_components/components/detail-section/detail-section.twig` |
| SDC grid component | other | supporting | `modules/flowdrop_ui_components/components/grid/grid.twig` |
| SDC job-list component | other | supporting | `modules/flowdrop_ui_components/components/job-list/job-list.twig` |
| SDC job-timeline component | other | supporting | `modules/flowdrop_ui_components/components/job-timeline/job-timeline.twig` |
| SDC page-header component (+ assets/flowdrop-logo.svg) | other | supporting | `modules/flowdrop_ui_components/components/page-header/page-header.twig` |
| SDC pill component | other | supporting | `modules/flowdrop_ui_components/components/pill/pill.twig` |
| SDC plugin-selector component | other | supporting | `modules/flowdrop_ui_components/components/plugin-selector/plugin-selector.twig` |
| SDC progress-bar component | other | supporting | `modules/flowdrop_ui_components/components/progress-bar/progress-bar.twig` |
| SDC stat-card component | other | supporting | `modules/flowdrop_ui_components/components/stat-card/stat-card.twig` |
| SDC status-badge component | other | supporting | `modules/flowdrop_ui_components/components/status-badge/status-badge.twig` |
| assets/flowdrop-logo.svg | other | supporting | `modules/flowdrop_ui_components/assets/flowdrop-logo.svg` |
| lib/flowdrop vendoring toolchain (src wrapper, mocks, vite config, pac | other | supporting | `modules/flowdrop_ui_components/lib/flowdrop/vite.config.ts` |
| flowdrop_ui_components.settings route + menu link | route | supporting | `modules/flowdrop_ui_components/flowdrop_ui_components.routing.yml` |
