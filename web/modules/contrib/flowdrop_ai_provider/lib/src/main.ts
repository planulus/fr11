import { mount, unmount, type Component } from 'svelte';
import FormFieldAiPrompt from './FormFieldAiPrompt.svelte';
import FormFieldGuardrailSet from './FormFieldGuardrailSet.svelte';

/**
 * Module-level value store that survives bridge re-creation.
 *
 * FlowDrop's $.component() may destroy and re-create our bridge function
 * whenever props change (because it's a plain function, not a real Svelte
 * component). We persist the user's current value here so the new bridge
 * instance picks it up instead of reading the stale $$props.value.
 *
 * Entries are removed when the bridge's anchor disconnects (cleanup observer),
 * so the Map doesn't grow unboundedly across the session.
 */
const valueStore = new Map<string, string>();

/**
 * Mount a Svelte component and return the instance.
 */
function mountComponent(
  SvelteComponent: Component,
  container: HTMLDivElement,
  fieldId: string,
  value: string,
  $$props: Record<string, any>,
  onChange: (val: unknown) => void,
) {
  return mount(SvelteComponent, {
    target: container,
    props: {
      id: fieldId,
      value,
      placeholder: $$props.placeholder ?? '',
      required: $$props.required ?? false,
      ariaDescribedBy: $$props.ariaDescribedBy,
      onChange,
    },
  });
}

/**
 * Creates a bridge function for a Svelte field component.
 *
 * FlowDrop's runtime calls bridge functions with ($$anchor, $$props).
 * Each bridge creates a hidden <input> for DOM-based save, persists values
 * in the module-level valueStore, and handles deferred value loading.
 */
function createFieldBridge(SvelteComponent: Component) {
  return function fieldBridge($$anchor: Comment, $$props: Record<string, any>) {
    const fieldId = $$props.id ?? '';

    // Use persisted value from a previous bridge instance if available,
    // otherwise fall back to the prop (which may be stale after re-creation).
    let currentValue = valueStore.get(fieldId) ?? String($$props.value ?? '');

    // Create a hidden input that ConfigForm.handleSave() will find.
    const hiddenInput = document.createElement('input');
    hiddenInput.type = 'hidden';
    hiddenInput.id = fieldId;
    hiddenInput.value = currentValue;
    $$anchor.parentNode!.insertBefore(hiddenInput, $$anchor);

    const container = document.createElement('div');
    container.style.display = 'contents';
    $$anchor.parentNode!.insertBefore(container, $$anchor);

    const onChange = (val: unknown) => {
      const strVal = String(val ?? '');

      // 1) Persist across bridge re-creations.
      valueStore.set(fieldId, strVal);

      // 2) Keep the hidden input in sync for DOM-based save.
      hiddenInput.value = strVal;

      // 3) Update ConfigForm.configValues via the field callback.
      $$props.onChange(strVal);

      // 4) Dispatch focusout so handleFormBlur pushes configValues
      //    to the workflow store.
      container.dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
    };

    // Mutable reference so the cleanup observer always unmounts the current app.
    let app = mountComponent(
      SvelteComponent,
      container,
      fieldId,
      currentValue,
      $$props,
      onChange,
    );

    // ConfigForm's $effect populates configValues AFTER the first render.
    // Since $.component() doesn't re-call this bridge when only props change,
    // we re-read $$props.value after effects flush and remount if needed.
    if (!currentValue) {
      requestAnimationFrame(() => {
        if (!$$anchor.isConnected) return;
        const deferredValue = String($$props.value ?? '');
        if (deferredValue && deferredValue !== currentValue) {
          unmount(app);
          container.innerHTML = '';
          currentValue = deferredValue;
          valueStore.set(fieldId, deferredValue);
          hiddenInput.value = deferredValue;
          app = mountComponent(
            SvelteComponent,
            container,
            fieldId,
            deferredValue,
            $$props,
            onChange,
          );
        }
      });
    }

    // Cleanup when FlowDrop removes the anchor from the DOM.
    const observer = new MutationObserver(() => {
      if (!$$anchor.isConnected) {
        unmount(app);
        hiddenInput.remove();
        valueStore.delete(fieldId);
        observer.disconnect();
      }
    });
    if ($$anchor.parentNode) {
      observer.observe($$anchor.parentNode, { childList: true });
    }
  };
}

/**
 * Field components keyed by the schema `format` they render.
 */
const FIELD_COMPONENTS: Array<[string, string, Component]> = [
  [
    'flowdrop-ai-provider:ai-prompt',
    'ai_prompt',
    FormFieldAiPrompt as unknown as Component,
  ],
  [
    'flowdrop-ai-provider:guardrail-set',
    'guardrail_set',
    FormFieldGuardrailSet as unknown as Component,
  ],
];

/**
 * Register the custom field components with the FlowDrop field registry.
 *
 * FlowDrop 2.0 made the field registry instance-scoped — `fd.fields` on the
 * page-default instance — and dropped the `window.FlowDrop
 * .fieldComponentRegistry` singleton that 1.x exposed (the registry API itself
 * is unchanged). Reach it through the editor module, which is already loaded by
 * the time the editor dispatches its init event.
 */
async function registerFieldComponents(): Promise<void> {
  const FlowDrop = (window as any).FlowDrop;
  if (typeof FlowDrop?.getEditorModule !== 'function') {
    return;
  }

  const editor = await FlowDrop.getEditorModule();
  const registry = editor?.getDefaultInstance?.()?.fields;
  if (!registry) {
    return;
  }

  for (const [name, format, component] of FIELD_COMPONENTS) {
    registry.register(name, {
      matcher: (schema: Record<string, unknown>) => schema.format === format,
      component: createFieldBridge(component),
      priority: 100,
    });
  }
}

// The editor and the playground announce readiness with different events
// (flowdrop_ui_components/components/playground/playground.js dispatches the
// playground one), so listen for both — otherwise these widgets register on the
// editor only. Registration is guarded because a page may fire both.
let registered = false;

for (const event of ['flowdrop:editor:init', 'flowdrop:playground:init']) {
  document.addEventListener(event, () => {
    if (registered) {
      return;
    }
    registered = true;
    void registerFieldComponents();
  });
}
