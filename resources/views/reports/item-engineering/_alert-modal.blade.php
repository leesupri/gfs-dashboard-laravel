{{--
  Menu cost alert behaviour for the Menu Engineering table (Alpine component "gfsCostAlerts").
  Selection is kept per filter set for this browser tab (sessionStorage), so it survives paging.
  The modal fetches a server preview (one calculation, kept under a token), then saves or sends it.
--}}
@php
  $staffUser = $currentStaffUser ?? null;
  $cfg = [
    'pageIds'    => array_map('intval', $pageIds),
    'flaggedIds' => array_map('intval', $flaggedIds),
    'storageKey' => 'gfs-ie-alert-sel:' . md5(json_encode(collect(request()->except(['page']))->sortKeys()->all())),
    'previewUrl' => route('reports.menuCostAlerts.preview'),
    'storeUrl'   => route('reports.menuCostAlerts.store'),
    'csrf'       => csrf_token(),
    'query'      => collect(request()->query())->except(['page'])->filter(fn ($v) => is_scalar($v))->all(),
    'canSend'    => (bool) ($staffUser?->hasAccess('reports.menuCostAlerts.send')),
    'maxItems'   => \App\Services\MenuCost\MenuCostAlertService::MAX_ITEMS,
  ];
@endphp
<script>
  window.gfsCostAlertConfig = @js($cfg);
  window.gfsCostAlerts = window.gfsCostAlerts || function (cfg) {
    return {
      cfg,
      selected: [],
      modal: false,
      step: 'idle',          // loading | preview | confirm | sending | done | error
      error: '',
      preview: null,         // server response
      groups: [],            // chosen group ids
      notes: '',
      result: null,
      init() {
        try { this.selected = JSON.parse(sessionStorage.getItem(cfg.storageKey) || '[]').filter(Number.isInteger); } catch (e) { this.selected = []; }
        this.$watch('selected', v => { try { sessionStorage.setItem(cfg.storageKey, JSON.stringify(v)); } catch (e) {} });
      },
      isSelected(id) { return this.selected.includes(id); },
      toggle(id) { this.selected = this.isSelected(id) ? this.selected.filter(x => x !== id) : [...this.selected, id]; },
      pageAllSelected() { return cfg.pageIds.length > 0 && cfg.pageIds.every(id => this.selected.includes(id)); },
      selectPage() { this.selected = [...new Set([...this.selected, ...cfg.pageIds])]; },
      clearPage() { this.selected = this.selected.filter(id => !cfg.pageIds.includes(id)); },
      selectFlagged() { this.selected = [...new Set([...this.selected, ...cfg.flaggedIds])]; },
      clear() { this.selected = []; },
      get tooMany() { return this.selected.length > cfg.maxItems; },
      async openAlert(ids) {
        this.modal = true; this.step = 'loading'; this.error = ''; this.preview = null; this.groups = []; this.notes = ''; this.result = null;
        try {
          const res = await fetch(cfg.previewUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ ids, query: cfg.query }),
          });
          const data = await res.json().catch(() => ({}));
          if (!res.ok) { throw new Error(data.message || (res.status === 403 ? 'You do not have permission to create cost alerts.' : 'The preview could not be prepared.')); }
          this.preview = data; this.step = 'preview';
        } catch (e) { this.error = e.message; this.step = 'error'; }
      },
      chosenNames() { return (this.preview?.groups || []).filter(g => this.groups.includes(g.id)).map(g => g.name + ' (' + g.count + ')').join(', '); },
      // Final recipients: each address once, however many chosen groups contain it (the server does the same).
      chosenEmails() { return [...new Set((this.preview?.groups || []).filter(g => this.groups.includes(g.id)).flatMap(g => g.emails || []))].sort(); },
      chosenCount() { return this.chosenEmails().length; },
      duplicateCount() { return (this.preview?.groups || []).filter(g => this.groups.includes(g.id)).reduce((n, g) => n + (g.emails || []).length, 0) - this.chosenCount(); },
      busy: false,
      async submit(action) {
        if (this.busy) return;
        this.busy = true; this.error = '';
        if (action === 'send') { this.step = 'sending'; }
        try {
          const res = await fetch(cfg.storeUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ token: this.preview.token, action, groups: this.groups, notes: this.notes, confirm: action === 'send' }),
          });
          const data = await res.json().catch(() => ({}));
          if (!res.ok) { throw new Error(data.message || 'The alert could not be saved.'); }
          this.result = data; this.step = 'done'; this.clear();
        } catch (e) { this.error = e.message; this.step = this.preview ? 'preview' : 'error'; }
        finally { this.busy = false; }
      },
      close() { if (!this.busy) { this.modal = false; } },
    };
  };
</script>
