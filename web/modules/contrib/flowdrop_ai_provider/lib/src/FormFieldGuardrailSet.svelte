<script lang="ts">
  interface GuardrailRef {
    id: string;
    label: string;
    edit_url: string;
  }

  interface GuardrailSetDetail {
    id: string;
    label: string;
    description: string;
    stop_threshold: number;
    pre_generate_guardrails: GuardrailRef[];
    post_generate_guardrails: GuardrailRef[];
    edit_url: string;
  }

  interface AutocompleteResult {
    value: string;
    label: string;
  }

  let {
    value = "",
    onChange = (_v: unknown) => {},
  }: {
    value?: string;
    onChange?: (v: unknown) => void;
  } = $props();

  // State.
  let selectedId = $state(value || "");
  let selectedLabel = $state("");
  let searchQuery = $state("");
  let searchResults: AutocompleteResult[] = $state([]);
  let isSearching = $state(false);
  let showDropdown = $state(false);
  let highlightIndex = $state(-1);
  let debounceTimer: ReturnType<typeof setTimeout> | undefined;

  // All sets cache — fetched once, used for focus dropdown.
  let allSets: AutocompleteResult[] = $state([]);
  let allSetsPromise: Promise<AutocompleteResult[]> | null = null;

  // Add URL for creating new guardrail sets.
  let addUrl = $state("");

  // Preview state.
  let detail: GuardrailSetDetail | null = $state(null);
  let isLoadingDetail = $state(false);

  // On mount, resolve label and detail for a pre-selected set.
  if (selectedId) {
    loadDetail(selectedId);
  }

  // Fetch sets on mount so addUrl is available immediately.
  fetchAllSets();

  async function fetchAllSets(): Promise<AutocompleteResult[]> {
    if (allSets.length > 0) return allSets;
    if (!allSetsPromise) {
      allSetsPromise = fetch("/api/flowdrop/guardrail-sets/autocomplete?q=")
        .then((res) => (res.ok ? res.json() : { data: { results: [] } }))
        .then((json) => {
          const payload = json.data ?? json;
          if (payload.add_url) addUrl = payload.add_url;
          return payload.results ?? payload;
        })
        .catch(() => [] as AutocompleteResult[])
        .finally(() => {
          allSetsPromise = null;
        });
    }
    const data = await allSetsPromise;
    allSets = data;
    return data;
  }

  async function handleFocus() {
    if (searchQuery.trim()) {
      if (searchResults.length) showDropdown = true;
      return;
    }
    isSearching = true;
    const sets = await fetchAllSets();
    searchResults = sets;
    showDropdown = sets.length > 0;
    isSearching = false;
  }

  async function loadDetail(setId: string) {
    if (!setId) {
      detail = null;
      return;
    }
    isLoadingDetail = true;
    try {
      const res = await fetch(`/api/flowdrop/guardrail-sets/${encodeURIComponent(setId)}`);
      if (!res.ok) {
        detail = null;
        return;
      }
      const json = await res.json();
      detail = json.data ?? json;
      if (detail && !selectedLabel) {
        selectedLabel = detail.label;
      }
    } catch {
      detail = null;
    } finally {
      isLoadingDetail = false;
    }
  }

  async function handleSearch(q: string) {
    searchQuery = q;
    highlightIndex = -1;

    if (debounceTimer) clearTimeout(debounceTimer);

    if (!q.trim()) {
      const sets = await fetchAllSets();
      searchResults = sets;
      showDropdown = sets.length > 0;
      return;
    }

    debounceTimer = setTimeout(async () => {
      isSearching = true;
      try {
        const res = await fetch(
          `/api/flowdrop/guardrail-sets/autocomplete?q=${encodeURIComponent(q.trim())}`,
        );
        if (!res.ok) throw new Error("Search failed");
        const json = await res.json();
        const payload = json.data ?? json;
        searchResults = payload.results ?? payload;
        showDropdown = searchResults.length > 0;
      } catch {
        searchResults = [];
        showDropdown = false;
      } finally {
        isSearching = false;
      }
    }, 250);
  }

  function selectSet(result: AutocompleteResult) {
    selectedId = result.value;
    selectedLabel = result.label;
    searchQuery = "";
    searchResults = [];
    showDropdown = false;
    onChange(result.value);
    loadDetail(result.value);
  }

  function clearSelection() {
    selectedId = "";
    selectedLabel = "";
    detail = null;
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
      selectSet(searchResults[highlightIndex]);
    } else if (e.key === "Escape") {
      showDropdown = false;
    }
  }

  function handleClickAway(e: MouseEvent) {
    const target = e.target as HTMLElement;
    if (!target.isConnected) return;
    if (!target.closest(".fd-guardrail-set")) {
      showDropdown = false;
    }
  }
</script>

<svelte:window onclick={handleClickAway} />

<div class="fd-guardrail-set">
  {#if selectedId}
    <!-- Selected state -->
    <div class="fd-guardrail-set__selected">
      <span class="fd-guardrail-set__selected-label">
        {selectedLabel || selectedId}
      </span>
      <button
        type="button"
        class="fd-guardrail-set__clear-btn"
        onclick={clearSelection}
        aria-label="Clear selection"
      >
        &times;
      </button>
    </div>

    <!-- Preview panel -->
    {#if isLoadingDetail}
      <div class="fd-guardrail-set__preview fd-guardrail-set__preview--loading">
        <span class="fd-guardrail-set__spinner"></span>
        <span>Loading guardrail set details...</span>
      </div>
    {:else if detail}
      <div class="fd-guardrail-set__preview">
        <div class="fd-guardrail-set__preview-header">
          <span class="fd-guardrail-set__preview-title">Guardrail Set Details</span>
          {#if detail.edit_url}
            <a
              href={detail.edit_url}
              class="fd-guardrail-set__edit-link"
              target="_blank"
              rel="noopener noreferrer"
            >
              Edit set
            </a>
          {/if}
        </div>

        {#if detail.description}
          <div class="fd-guardrail-set__preview-section">
            <div class="fd-guardrail-set__preview-section-title">Description</div>
            <p class="fd-guardrail-set__preview-text">{detail.description}</p>
          </div>
        {/if}

        <div class="fd-guardrail-set__preview-section">
          <div class="fd-guardrail-set__preview-section-title">Stop Threshold</div>
          <span class="fd-guardrail-set__threshold-value">{detail.stop_threshold}</span>
        </div>

        {#if detail.pre_generate_guardrails.length > 0}
          <div class="fd-guardrail-set__preview-section">
            <div class="fd-guardrail-set__preview-section-title">Pre-generate guardrails</div>
            <ul class="fd-guardrail-set__guardrail-list">
              {#each detail.pre_generate_guardrails as g}
                <li class="fd-guardrail-set__guardrail-item">
                  <div class="fd-guardrail-set__guardrail-info">
                    <span class="fd-guardrail-set__guardrail-badge fd-guardrail-set__guardrail-badge--pre">pre</span>
                    {g.label}
                  </div>
                  <a
                    href={g.edit_url}
                    target="_blank"
                    rel="noopener noreferrer"
                    class="fd-guardrail-set__guardrail-edit"
                    title="Edit {g.label}"
                  >Edit</a>
                </li>
              {/each}
            </ul>
          </div>
        {/if}

        {#if detail.post_generate_guardrails.length > 0}
          <div class="fd-guardrail-set__preview-section">
            <div class="fd-guardrail-set__preview-section-title">Post-generate guardrails</div>
            <ul class="fd-guardrail-set__guardrail-list">
              {#each detail.post_generate_guardrails as g}
                <li class="fd-guardrail-set__guardrail-item">
                  <div class="fd-guardrail-set__guardrail-info">
                    <span class="fd-guardrail-set__guardrail-badge fd-guardrail-set__guardrail-badge--post">post</span>
                    {g.label}
                  </div>
                  <a
                    href={g.edit_url}
                    target="_blank"
                    rel="noopener noreferrer"
                    class="fd-guardrail-set__guardrail-edit"
                    title="Edit {g.label}"
                  >Edit</a>
                </li>
              {/each}
            </ul>
          </div>
        {/if}

        {#if detail.pre_generate_guardrails.length === 0 && detail.post_generate_guardrails.length === 0}
          <div class="fd-guardrail-set__preview-section">
            <p class="fd-guardrail-set__empty">No guardrails configured in this set.</p>
          </div>
        {/if}
      </div>
    {/if}
  {:else}
    <!-- Search state -->
    <div class="fd-guardrail-set__search-wrap">
      <input
        type="text"
        class="fd-guardrail-set__search"
        placeholder="Search guardrail sets..."
        value={searchQuery}
        aria-label="Search guardrail sets"
        oninput={(e) => handleSearch((e.target as HTMLInputElement).value)}
        onkeydown={handleSearchKeydown}
        onfocus={handleFocus}
      />
      {#if isSearching}
        <span
          class="fd-guardrail-set__spinner fd-guardrail-set__spinner--inline"
          role="status"
          aria-live="polite"
          aria-label="Searching"
        ></span>
      {/if}
    </div>

    {#if showDropdown}
      <ul class="fd-guardrail-set__dropdown" role="listbox">
        {#each searchResults as result, i}
          <li
            class="fd-guardrail-set__option"
            class:fd-guardrail-set__option--highlighted={i === highlightIndex}
            role="option"
            tabindex="0"
            aria-selected={i === highlightIndex}
            onclick={() => selectSet(result)}
            onkeydown={(e) => { if (e.key === "Enter") selectSet(result); }}
            onmouseenter={() => (highlightIndex = i)}
          >
            <span class="fd-guardrail-set__option-label">{result.label}</span>
          </li>
        {/each}
      </ul>
    {/if}

    {#if addUrl}
      <a
        href={addUrl}
        target="_blank"
        rel="noopener noreferrer"
        class="fd-guardrail-set__create-link"
      >
        + Create new guardrail set
      </a>
    {/if}
  {/if}
</div>

<style>
  .fd-guardrail-set {
    font-family: inherit;
    font-size: 0.875rem;
    line-height: 1.4;
  }

  .fd-guardrail-set__search-wrap {
    position: relative;
  }

  .fd-guardrail-set__search {
    width: 100%;
    padding: 0.5rem;
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    background: var(--fd-bg-color, #fff);
    color: var(--fd-text-color, #344054);
    font-family: inherit;
    font-size: 0.8125rem;
    box-sizing: border-box;
  }

  .fd-guardrail-set__search:focus {
    outline: none;
    border-color: var(--fd-primary-color, #2563eb);
    box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.15);
  }

  .fd-guardrail-set__spinner {
    width: 14px;
    height: 14px;
    border: 2px solid var(--fd-border-color, #d0d5dd);
    border-top-color: var(--fd-primary-color, #2563eb);
    border-radius: 50%;
    animation: fd-guardrail-spin 0.6s linear infinite;
    display: inline-block;
  }

  .fd-guardrail-set__spinner--inline {
    position: absolute;
    right: 0.5rem;
    top: 50%;
    transform: translateY(-50%);
    animation-name: fd-guardrail-spin-inline;
  }

  @keyframes fd-guardrail-spin {
    to { transform: rotate(360deg); }
  }

  @keyframes fd-guardrail-spin-inline {
    to { transform: translateY(-50%) rotate(360deg); }
  }

  .fd-guardrail-set__dropdown {
    list-style: none;
    margin: 0.25rem 0 0;
    padding: 0.25rem 0;
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    background: var(--fd-bg-color, #fff);
    max-height: 200px;
    overflow-y: auto;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
  }

  .fd-guardrail-set__option {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0.375rem 0.5rem;
    cursor: pointer;
    font-size: 0.8125rem;
  }

  .fd-guardrail-set__option--highlighted {
    background: var(--fd-primary-color-light, #eff6ff);
  }

  .fd-guardrail-set__option-label {
    color: var(--fd-text-color, #344054);
  }

  .fd-guardrail-set__selected {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0.5rem;
    border: 1px solid var(--fd-primary-color, #2563eb);
    border-radius: 4px;
    background: var(--fd-primary-color-light, #eff6ff);
  }

  .fd-guardrail-set__selected-label {
    font-weight: 500;
    color: var(--fd-primary-color, #2563eb);
    font-size: 0.8125rem;
  }

  .fd-guardrail-set__clear-btn {
    background: none;
    border: none;
    color: var(--fd-text-muted, #98a2b3);
    cursor: pointer;
    font-size: 1.125rem;
    padding: 0 0.25rem;
    line-height: 1;
  }

  .fd-guardrail-set__clear-btn:hover {
    color: var(--fd-text-color, #344054);
  }

  .fd-guardrail-set__preview {
    margin-top: 0.5rem;
    border: 1px solid var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    overflow: hidden;
  }

  .fd-guardrail-set__preview--loading {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.75rem;
    color: var(--fd-text-muted, #667085);
    font-size: 0.8125rem;
  }

  .fd-guardrail-set__preview-header {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.375rem 0.5rem;
    background: var(--fd-bg-muted, #f9fafb);
    border-bottom: 1px solid var(--fd-border-color, #d0d5dd);
  }

  .fd-guardrail-set__preview-title {
    font-size: 0.75rem;
    font-weight: 500;
    color: var(--fd-text-muted, #667085);
  }

  .fd-guardrail-set__edit-link {
    margin-left: auto;
    font-size: 0.6875rem;
    color: var(--fd-primary-color, #2563eb);
    text-decoration: none;
    font-weight: 500;
  }

  .fd-guardrail-set__edit-link:hover {
    text-decoration: underline;
  }

  .fd-guardrail-set__preview-section {
    padding: 0.5rem;
    border-bottom: 1px solid var(--fd-border-color, #e4e7ec);
  }

  .fd-guardrail-set__preview-section:last-child {
    border-bottom: none;
  }

  .fd-guardrail-set__preview-section-title {
    font-size: 0.6875rem;
    font-weight: 600;
    color: var(--fd-text-muted, #667085);
    text-transform: uppercase;
    letter-spacing: 0.03em;
    margin-bottom: 0.25rem;
  }

  .fd-guardrail-set__preview-text {
    margin: 0;
    font-size: 0.8125rem;
    color: var(--fd-text-color, #344054);
    line-height: 1.5;
  }

  .fd-guardrail-set__threshold-value {
    font-size: 0.8125rem;
    font-weight: 600;
    color: var(--fd-text-color, #344054);
    font-variant-numeric: tabular-nums;
  }

  .fd-guardrail-set__guardrail-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
  }

  .fd-guardrail-set__guardrail-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.375rem;
    font-size: 0.8125rem;
    color: var(--fd-text-color, #344054);
  }

  .fd-guardrail-set__guardrail-info {
    display: flex;
    align-items: center;
    gap: 0.375rem;
    min-width: 0;
  }

  .fd-guardrail-set__guardrail-edit {
    font-size: 0.6875rem;
    font-weight: 500;
    color: var(--fd-primary-color, #2563eb);
    text-decoration: none;
    padding: 0.0625rem 0.25rem;
    border-radius: 3px;
    flex-shrink: 0;
    transition: background 0.15s;
  }

  .fd-guardrail-set__guardrail-edit:hover {
    background: rgba(37, 99, 235, 0.08);
    text-decoration: none;
  }

  .fd-guardrail-set__guardrail-badge {
    font-size: 0.625rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    padding: 0.0625rem 0.3125rem;
    border-radius: 3px;
    flex-shrink: 0;
  }

  .fd-guardrail-set__guardrail-badge--pre {
    color: #b54708;
    background: #fef0c7;
  }

  .fd-guardrail-set__guardrail-badge--post {
    color: #026aa2;
    background: #e0f2fe;
  }

  .fd-guardrail-set__create-link {
    display: block;
    width: 100%;
    margin-top: 0.5rem;
    padding: 0.375rem;
    border: 1px dashed var(--fd-border-color, #d0d5dd);
    border-radius: 4px;
    color: var(--fd-text-muted, #667085);
    font-size: 0.8125rem;
    text-align: center;
    text-decoration: none;
    box-sizing: border-box;
  }

  .fd-guardrail-set__create-link:hover {
    border-color: var(--fd-primary-color, #2563eb);
    color: var(--fd-primary-color, #2563eb);
    text-decoration: none;
  }

  .fd-guardrail-set__empty {
    margin: 0;
    font-size: 0.8125rem;
    color: var(--fd-text-muted, #98a2b3);
    font-style: italic;
  }
</style>
