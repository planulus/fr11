<script lang="ts">
  const REFERENCE_PREFIX = "ai_prompt:";

  /**
   * Module-level prompt cache shared across all instances.
   * Avoids duplicate /api/flowdrop/ai-prompts fetches when the bridge
   * remounts (deferred value fix) or when multiple prompt fields exist.
   * Cache lives for the duration of the editor session (page lifetime).
   */
  let promptCache: { data: PromptData[]; promise: Promise<PromptData[]> | null } = {
    data: [],
    promise: null,
  };

  interface PromptResult {
    value: string;
    label: string;
    type: string;
  }

  interface PromptData {
    id: string;
    label: string;
    type: string;
    prompt: string;
    edit_url: string;
  }

  interface PromptType {
    id: string;
    label: string;
  }

  let {
    id = "",
    value = "",
    onChange = (_v: unknown) => {},
    placeholder = "",
    required = false,
    ariaDescribedBy = undefined,
  }: {
    id?: string;
    value?: string;
    onChange?: (v: unknown) => void;
    placeholder?: string;
    required?: boolean;
    ariaDescribedBy?: string;
  } = $props();

  // Determine initial mode from value.
  const isRef = typeof value === "string" && value.startsWith(REFERENCE_PREFIX);
  const initialRefId = isRef ? value.slice(REFERENCE_PREFIX.length) : "";
  let mode: "direct" | "reference" = $state(isRef ? "reference" : "direct");

  // Direct mode state.
  let directText = $state(isRef ? "" : (value as string) ?? "");

  // Reference mode state.
  let selectedRefId = $state(initialRefId);
  let selectedRefLabel = $state("");
  let searchQuery = $state("");
  let searchResults: PromptResult[] = $state([]);
  let isSearching = $state(false);
  let showDropdown = $state(false);
  let highlightIndex = $state(-1);
  let debounceTimer: ReturnType<typeof setTimeout> | undefined;

  // Derived current value — always reflects the latest state.
  // Used by the hidden input so ConfigForm.handleSave() can read it from DOM.
  let currentValue = $derived(
    mode === "direct"
      ? directText
      : selectedRefId
        ? REFERENCE_PREFIX + selectedRefId
        : "",
  );

  // Prompt cache — used for preview and label resolution.
  let prompts: PromptData[] = $state([]);
  let selectedPrompt = $derived(prompts.find((p) => p.id === selectedRefId));

  // Fetch all prompts on mount for preview cache.
  fetchPrompts();

  async function fetchPrompts() {
    // Return cached data immediately if available.
    if (promptCache.data.length > 0) {
      prompts = promptCache.data;
      resolveSelectedLabel();
      return;
    }
    // Deduplicate in-flight requests.
    if (!promptCache.promise) {
      promptCache.promise = fetch("/api/flowdrop/ai-prompts")
        .then((res) => {
          if (!res.ok) return [];
          return res.json().then((json) => json.data ?? json);
        })
        .catch(() => [] as PromptData[])
        .finally(() => { promptCache.promise = null; });
    }
    const data = await promptCache.promise;
    promptCache.data = data;
    prompts = data;
    resolveSelectedLabel();
  }

  function resolveSelectedLabel() {
    if (selectedRefId && !selectedRefLabel) {
      const match = prompts.find((p) => p.id === selectedRefId);
      if (match) selectedRefLabel = match.label;
    }
  }

  // Create prompt form state.
  let showCreateForm = $state(false);
  let newLabel = $state("");
  let newPromptText = $state("");
  let newType = $state("");
  let promptTypes: PromptType[] = $state([]);
  let isCreating = $state(false);
  let createError = $state("");

  function switchMode(newMode: "direct" | "reference") {
    if (mode === newMode) return;
    mode = newMode;
    if (newMode === "direct") {
      onChange(directText);
    } else {
      onChange(selectedRefId ? REFERENCE_PREFIX + selectedRefId : "");
    }
  }

  function handleDirectInput(e: Event) {
    const target = e.target as HTMLTextAreaElement;
    directText = target.value;
    onChange(directText);
  }

  function showAllPrompts() {
    searchResults = prompts.map((p) => ({
      value: p.id,
      label: p.label,
      type: p.type,
    }));
    showDropdown = searchResults.length > 0;
  }

  async function handleFocus() {
    if (searchQuery.trim()) {
      if (searchResults.length) showDropdown = true;
      return;
    }
    showAllPrompts();
  }

  async function handleSearch(q: string) {
    searchQuery = q;
    highlightIndex = -1;

    if (debounceTimer) clearTimeout(debounceTimer);

    if (!q.trim()) {
      showAllPrompts();
      return;
    }

    debounceTimer = setTimeout(async () => {
      isSearching = true;
      try {
        const res = await fetch(
          `/api/flowdrop/ai-prompts/autocomplete?q=${encodeURIComponent(q.trim())}`,
        );
        if (!res.ok) throw new Error("Search failed");
        const json = await res.json();
        searchResults = json.results ?? json;
        showDropdown = searchResults.length > 0;
      } catch {
        searchResults = [];
        showDropdown = false;
      } finally {
        isSearching = false;
      }
    }, 250);
  }

  function selectPrompt(prompt: PromptResult) {
    selectedRefId = prompt.value;
    selectedRefLabel = prompt.label;
    searchQuery = "";
    searchResults = [];
    showDropdown = false;
    onChange(REFERENCE_PREFIX + prompt.value);
  }

  function clearSelection() {
    selectedRefId = "";
    selectedRefLabel = "";
    onChange("");
  }

  function handleSearchKeydown(e: KeyboardEvent) {
    if (!showDropdown) return;

    if (e.key === "ArrowDown") {
      e.preventDefault();
      highlightIndex = Math.min(highlightIndex + 1, searchResults.length - 1);
    } else if (e.key === "ArrowUp") {
      e.preventDefault();
      highlightIndex = Math.max(highlightIndex - 1, 0);
    } else if (e.key === "Enter" && highlightIndex >= 0) {
      e.preventDefault();
      selectPrompt(searchResults[highlightIndex]);
    } else if (e.key === "Escape") {
      showDropdown = false;
    }
  }

  function handleClickAway(e: MouseEvent) {
    const target = e.target as HTMLElement;
    // If Svelte already removed the target from DOM (e.g. the create button
    // was inside a conditional block that toggled), skip the check.
    if (!target.isConnected) return;
    if (!target.closest(".fd-ai-prompt")) {
      showDropdown = false;
      showCreateForm = false;
    }
  }

  async function openCreateForm() {
    showCreateForm = true;
    showDropdown = false;
    createError = "";
    newLabel = "";
    newPromptText = "";
    newType = "";

    if (promptTypes.length === 0) {
      try {
        const res = await fetch("/api/flowdrop/ai-prompt-types");
        if (res.ok) {
          const data = await res.json();
          promptTypes = data.data ?? data;
          if (promptTypes.length > 0) {
            newType = promptTypes[0].id;
          }
        }
      } catch {
        // Ignore — types will be empty.
      }
    } else if (!newType && promptTypes.length > 0) {
      newType = promptTypes[0].id;
    }
  }

  async function handleCreatePrompt() {
    if (!newLabel.trim() || !newPromptText.trim()) {
      createError = "Label and prompt text are required.";
      return;
    }

    isCreating = true;
    createError = "";

    try {
      const res = await fetch("/api/flowdrop/ai-prompts", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          label: newLabel.trim(),
          prompt: newPromptText.trim(),
          type: newType || undefined,
        }),
      });

      if (!res.ok) {
        const err = await res.json().catch(() => ({}));
        createError = err.message || "Failed to create prompt.";
        return;
      }

      const data = await res.json();
      const created = data.data ?? data;

      // Add to local + module cache so preview works immediately.
      const newEntry = {
        id: created.id,
        label: created.label,
        type: created.type ?? "",
        prompt: created.prompt ?? newPromptText.trim(),
        edit_url: created.edit_url ?? "",
      };
      prompts = [...prompts, newEntry];
      promptCache.data = prompts;
      selectedRefId = created.id;
      selectedRefLabel = created.label;
      showCreateForm = false;
      onChange(REFERENCE_PREFIX + created.id);
    } catch {
      createError = "Network error. Please try again.";
    } finally {
      isCreating = false;
    }
  }

</script>

<svelte:window onclick={handleClickAway} />

<div
  class="fd-ai-prompt"
  aria-describedby={ariaDescribedBy}
>
  <!-- Tab switcher -->
  <div class="fd-ai-prompt__tabs" role="tablist">
    <button
      type="button"
      role="tab"
      class="fd-ai-prompt__tab"
      class:fd-ai-prompt__tab--active={mode === "direct"}
      aria-selected={mode === "direct"}
      onclick={() => switchMode("direct")}
    >
      Direct
    </button>
    <button
      type="button"
      role="tab"
      class="fd-ai-prompt__tab"
      class:fd-ai-prompt__tab--active={mode === "reference"}
      aria-selected={mode === "reference"}
      onclick={() => switchMode("reference")}
    >
      Reference
    </button>
  </div>

  <!-- Direct mode -->
  {#if mode === "direct"}
    <div class="fd-ai-prompt__panel" role="tabpanel">
      <textarea
        class="fd-ai-prompt__textarea"
        value={directText}
        {placeholder}
        {required}
        rows="4"
        oninput={handleDirectInput}
      ></textarea>
    </div>
  {/if}

  <!-- Reference mode -->
  {#if mode === "reference"}
    <div class="fd-ai-prompt__panel" role="tabpanel">
      {#if selectedRefId && !showCreateForm}
        <div class="fd-ai-prompt__selected">
          <span class="fd-ai-prompt__selected-label">
            {selectedRefLabel || selectedRefId}
          </span>
          <button
            type="button"
            class="fd-ai-prompt__clear-btn"
            onclick={clearSelection}
            aria-label="Clear selection"
          >
            &times;
          </button>
        </div>

        {#if selectedPrompt}
          <div class="fd-ai-prompt__preview">
            <div class="fd-ai-prompt__preview-header">
              <span class="fd-ai-prompt__preview-label">Preview</span>
              {#if selectedPrompt.type}
                <span class="fd-ai-prompt__preview-type">{selectedPrompt.type}</span>
              {/if}
              {#if selectedPrompt.edit_url}
                <a
                  href={selectedPrompt.edit_url}
                  target="_blank"
                  rel="noopener noreferrer"
                  class="fd-ai-prompt__edit-link"
                  title="Edit {selectedPrompt.label}"
                >Edit</a>
              {/if}
            </div>
            <pre class="fd-ai-prompt__preview-text">{selectedPrompt.prompt}</pre>
          </div>
        {/if}
      {:else if !showCreateForm}
        <div class="fd-ai-prompt__search-wrap">
          <input
            type="text"
            class="fd-ai-prompt__search"
            placeholder="Search prompts..."
            value={searchQuery}
            oninput={(e) => handleSearch((e.target as HTMLInputElement).value)}
            onkeydown={handleSearchKeydown}
            onfocus={handleFocus}
          />
          {#if isSearching}
            <span class="fd-ai-prompt__spinner"></span>
          {/if}
        </div>

        {#if showDropdown}
          <ul class="fd-ai-prompt__dropdown" role="listbox">
            {#each searchResults as result, i}
              <li
                class="fd-ai-prompt__option"
                class:fd-ai-prompt__option--highlighted={i === highlightIndex}
                role="option"
                tabindex="0"
                aria-selected={i === highlightIndex}
                onclick={() => selectPrompt(result)}
                onkeydown={(e) => { if (e.key === "Enter") selectPrompt(result); }}
                onmouseenter={() => (highlightIndex = i)}
              >
                <span class="fd-ai-prompt__option-label">{result.label}</span>
                <span class="fd-ai-prompt__option-type">{result.type}</span>
              </li>
            {/each}
          </ul>
        {/if}

        <button
          type="button"
          class="fd-ai-prompt__create-btn"
          onclick={openCreateForm}
        >
          + Create new prompt
        </button>
      {/if}

      {#if showCreateForm}
        <div class="fd-ai-prompt__create-form">
          <div class="fd-ai-prompt__field">
            <label for="{id}-new-label">Label</label>
            <input
              id="{id}-new-label"
              type="text"
              bind:value={newLabel}
              placeholder="Prompt name"
            />
          </div>
          {#if promptTypes.length > 1}
            <div class="fd-ai-prompt__field">
              <label for="{id}-new-type">Type</label>
              <select id="{id}-new-type" bind:value={newType}>
                {#each promptTypes as pt}
                  <option value={pt.id}>{pt.label}</option>
                {/each}
              </select>
            </div>
          {/if}
          <div class="fd-ai-prompt__field">
            <label for="{id}-new-prompt">Prompt text</label>
            <textarea
              id="{id}-new-prompt"
              bind:value={newPromptText}
              rows="4"
              placeholder="Enter the prompt text..."
            ></textarea>
          </div>
          {#if createError}
            <div class="fd-ai-prompt__error">{createError}</div>
          {/if}
          <div class="fd-ai-prompt__form-actions">
            <button
              type="button"
              class="fd-ai-prompt__btn fd-ai-prompt__btn--primary"
              onclick={handleCreatePrompt}
              disabled={isCreating}
            >
              {isCreating ? "Creating..." : "Create"}
            </button>
            <button
              type="button"
              class="fd-ai-prompt__btn"
              onclick={() => (showCreateForm = false)}
              disabled={isCreating}
            >
              Cancel
            </button>
          </div>
        </div>
      {/if}
    </div>
  {/if}
</div>

<style>
  .fd-ai-prompt {
    font-family: inherit;
    font-size: 0.875rem;
    line-height: 1.4;
  }

  .fd-ai-prompt__tabs {
    display: flex;
    gap: 0;
    border-bottom: 1px solid var(--fd-border-color, #d0d5dd);
    margin-bottom: 0.5rem;
  }

  .fd-ai-prompt__tab {
    padding: 0.375rem 0.75rem;
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-bottom: none;
    background: var(--fd-bg-muted, #f9fafb);
    color: var(--fd-text-color, #344054);
    cursor: pointer;
    font-size: 0.8125rem;
    font-weight: 500;
    border-radius: 4px 4px 0 0;
    margin-right: -1px;
    position: relative;
  }

  .fd-ai-prompt__tab--active {
    background: var(--fd-bg-color, #fff);
    border-bottom-color: var(--fd-bg-color, #fff);
    color: var(--fd-primary-color, #2563eb);
    z-index: 1;
  }

  .fd-ai-prompt__panel {
    padding: 0.5rem 0 0;
  }

  .fd-ai-prompt__textarea,
  .fd-ai-prompt__search,
  .fd-ai-prompt__create-form input[type="text"],
  .fd-ai-prompt__create-form textarea,
  .fd-ai-prompt__create-form select {
    width: 100%;
    padding: 0.5rem;
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    background: var(--fd-bg-color, #fff);
    color: var(--fd-text-color, #344054);
    font-family: inherit;
    font-size: 0.8125rem;
    box-sizing: border-box;
    resize: vertical;
  }

  .fd-ai-prompt__textarea:focus,
  .fd-ai-prompt__search:focus,
  .fd-ai-prompt__create-form input:focus,
  .fd-ai-prompt__create-form textarea:focus,
  .fd-ai-prompt__create-form select:focus {
    outline: none;
    border-color: var(--fd-primary-color, #2563eb);
    box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.15);
  }

  .fd-ai-prompt__search-wrap {
    position: relative;
  }

  .fd-ai-prompt__spinner {
    position: absolute;
    right: 0.5rem;
    top: 50%;
    transform: translateY(-50%);
    width: 14px;
    height: 14px;
    border: 2px solid var(--fd-border-color, #d0d5dd);
    border-top-color: var(--fd-primary-color, #2563eb);
    border-radius: 50%;
    animation: fd-spin 0.6s linear infinite;
  }

  @keyframes fd-spin {
    to { transform: translateY(-50%) rotate(360deg); }
  }

  .fd-ai-prompt__dropdown {
    list-style: none;
    margin: 0.25rem 0 0;
    padding: 0.25rem 0;
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    background: var(--fd-bg-color, #fff);
    max-height: 160px;
    overflow-y: auto;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
  }

  .fd-ai-prompt__option {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0.375rem 0.5rem;
    cursor: pointer;
    font-size: 0.8125rem;
  }

  .fd-ai-prompt__option--highlighted {
    background: var(--fd-primary-color-light, #eff6ff);
  }

  .fd-ai-prompt__option-label {
    color: var(--fd-text-color, #344054);
  }

  .fd-ai-prompt__option-type {
    font-size: 0.6875rem;
    color: var(--fd-text-muted, #98a2b3);
    background: var(--fd-bg-muted, #f2f4f7);
    padding: 0.125rem 0.375rem;
    border-radius: 3px;
  }

  .fd-ai-prompt__selected {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0.5rem;
    border: 1px solid var(--fd-primary-color, #2563eb);
    border-radius: 4px;
    background: var(--fd-primary-color-light, #eff6ff);
  }

  .fd-ai-prompt__selected-label {
    font-weight: 500;
    color: var(--fd-primary-color, #2563eb);
    font-size: 0.8125rem;
  }

  .fd-ai-prompt__clear-btn {
    background: none;
    border: none;
    color: var(--fd-text-muted, #98a2b3);
    cursor: pointer;
    font-size: 1.125rem;
    padding: 0 0.25rem;
    line-height: 1;
  }

  .fd-ai-prompt__clear-btn:hover {
    color: var(--fd-text-color, #344054);
  }

  .fd-ai-prompt__preview {
    margin-top: 0.5rem;
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    overflow: hidden;
  }

  .fd-ai-prompt__preview-header {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.25rem 0.5rem;
    background: var(--fd-bg-muted, #f9fafb);
    border-bottom: 1px solid var(--fd-border-color, #d0d5dd);
  }

  .fd-ai-prompt__preview-label {
    font-size: 0.75rem;
    font-weight: 500;
    color: var(--fd-text-muted, #667085);
  }

  .fd-ai-prompt__edit-link {
    margin-left: auto;
    font-size: 0.6875rem;
    color: var(--fd-primary-color, #2563eb);
    text-decoration: none;
    font-weight: 500;
  }

  .fd-ai-prompt__edit-link:hover {
    text-decoration: underline;
  }

  .fd-ai-prompt__preview-type {
    font-size: 0.6875rem;
    color: var(--fd-primary-color, #2563eb);
    background: rgba(37, 99, 235, 0.08);
    padding: 0.0625rem 0.375rem;
    border-radius: 3px;
  }

  .fd-ai-prompt__preview-text {
    margin: 0;
    padding: 0.5rem;
    font-size: 0.8125rem;
    line-height: 1.5;
    white-space: pre-wrap;
    word-wrap: break-word;
    max-height: 10rem;
    overflow-y: auto;
    color: var(--fd-text-color, #344054);
    font-family: inherit;
  }

  .fd-ai-prompt__create-btn {
    display: block;
    width: 100%;
    margin-top: 0.5rem;
    padding: 0.375rem;
    background: none;
    border: 1px dashed var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    color: var(--fd-text-muted, #667085);
    cursor: pointer;
    font-size: 0.8125rem;
    text-align: center;
  }

  .fd-ai-prompt__create-btn:hover {
    border-color: var(--fd-primary-color, #2563eb);
    color: var(--fd-primary-color, #2563eb);
  }

  .fd-ai-prompt__create-form {
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    padding: 0.75rem;
    background: var(--fd-bg-muted, #f9fafb);
  }

  .fd-ai-prompt__field {
    margin-bottom: 0.5rem;
  }

  .fd-ai-prompt__field label {
    display: block;
    margin-bottom: 0.25rem;
    font-weight: 500;
    font-size: 0.8125rem;
    color: var(--fd-text-color, #344054);
  }

  .fd-ai-prompt__error {
    color: var(--fd-error-color, #d92d20);
    font-size: 0.75rem;
    margin-bottom: 0.5rem;
  }

  .fd-ai-prompt__form-actions {
    display: flex;
    gap: 0.5rem;
  }

  .fd-ai-prompt__btn {
    padding: 0.375rem 0.75rem;
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    background: var(--fd-bg-color, #fff);
    color: var(--fd-text-color, #344054);
    font-size: 0.8125rem;
    cursor: pointer;
    font-weight: 500;
  }

  .fd-ai-prompt__btn:hover {
    background: var(--fd-bg-muted, #f9fafb);
  }

  .fd-ai-prompt__btn--primary {
    background: var(--fd-primary-color, #2563eb);
    border-color: var(--fd-primary-color, #2563eb);
    color: #fff;
  }

  .fd-ai-prompt__btn--primary:hover {
    opacity: 0.9;
  }

  .fd-ai-prompt__btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }
</style>
