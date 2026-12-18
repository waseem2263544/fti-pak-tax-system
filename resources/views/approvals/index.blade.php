@extends('layouts.app')
@section('title', 'Approvals')
@section('page-title', 'Approvals')

@section('styles')
<style>
    .ap-tabs { display: flex; gap: 6px; overflow-x: auto; padding-bottom: 4px; margin-bottom: 12px; -webkit-overflow-scrolling: touch; }
    .ap-tab {
        flex-shrink: 0; padding: 8px 14px; border-radius: 999px; border: 1px solid var(--border);
        background: var(--surface); color: var(--text-soft); font-size: 0.85rem; font-weight: 600; text-decoration: none;
    }
    .ap-tab.active { background: var(--primary); border-color: var(--primary); color: #fff; }
    .ap-tab .n { opacity: 0.75; margin-left: 4px; font-weight: 500; }

    .ap-filters { display: flex; gap: 8px; margin-bottom: 14px; }
    .ap-filters select { flex: 1; min-width: 0; min-height: 42px; font-size: 0.9rem; }

    .ap-list { display: flex; flex-direction: column; gap: 14px; max-width: 760px; }
    .ap-card { background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 16px; }
    .ap-head { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 8px; }
    .ap-head input[type=checkbox] { width: 22px; height: 22px; margin-top: 2px; flex-shrink: 0; }
    .ap-meta { font-size: 0.78rem; color: var(--text-muted); display: flex; flex-wrap: wrap; gap: 4px 10px; }
    .ap-kind { font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px; font-size: 0.7rem; padding: 2px 8px; border-radius: 6px; background: var(--n-100); color: var(--text-soft); }
    .ap-kind.whatsapp_message { background: #dcf8e7; color: #146c3a; }
    .ap-kind.email { background: var(--info-tint); color: var(--info-ink); }
    .ap-client { font-weight: 700; color: var(--text); font-size: 1rem; }
    .ap-title { font-weight: 600; margin: 2px 0 6px; font-size: 0.95rem; }
    .ap-context { font-size: 0.88rem; color: var(--text-soft); margin-bottom: 10px; }
    .ap-body {
        white-space: pre-wrap; word-wrap: break-word; font-size: 0.95rem; line-height: 1.5;
        background: var(--n-50); border: 1px solid var(--border); border-radius: 10px; padding: 12px; margin-bottom: 10px;
    }
    .ap-source { font-size: 0.8rem; color: var(--text-muted); margin-bottom: 12px; }
    .ap-source a { color: inherit; text-decoration: underline; }
    .ap-note { font-size: 0.85rem; border-radius: 10px; padding: 10px 12px; margin-bottom: 12px; }
    .ap-note.err { background: var(--danger-tint); color: var(--danger-ink); }
    .ap-note.info { background: var(--warn-tint); color: var(--warn-ink); }
    .ap-note.ok { background: var(--ok-tint); color: var(--ok-ink); }

    .ap-actions { display: grid; grid-template-columns: 1fr; gap: 8px; }
    @media (min-width: 576px) { .ap-actions { grid-template-columns: 2fr 1fr 1fr; } }
    .ap-btn {
        min-height: 50px; width: 100%; border-radius: 12px; font-weight: 700; font-size: 1rem;
        border: 1px solid var(--border); background: var(--surface); color: var(--text);
        display: flex; align-items: center; justify-content: center; gap: 6px; cursor: pointer; list-style: none;
    }
    .ap-btn::-webkit-details-marker { display: none; }
    .ap-btn.go { background: #198754; border-color: #198754; color: #fff; }
    .ap-btn.no { color: var(--danger-ink); }
    .ap-btn[aria-expanded=true] { background: var(--n-100); }
    .ap-panel { grid-column: 1 / -1; }
    .ap-panel textarea { width: 100%; min-height: 220px; font-size: 1rem; line-height: 1.5; border-radius: 10px; border: 1px solid var(--border-strong); padding: 10px; margin: 8px 0; }
    .ap-panel input[type=text] { width: 100%; min-height: 46px; font-size: 1rem; border-radius: 10px; border: 1px solid var(--border-strong); padding: 8px 10px; margin: 8px 0; }

    .ap-bulk {
        position: sticky; bottom: 0; z-index: 5; margin-top: 14px; max-width: 760px;
        background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 10px;
        box-shadow: 0 -4px 16px rgba(0,0,0,0.06); display: flex; gap: 8px; align-items: center;
    }
    .ap-bulk label { font-size: 0.85rem; display: flex; align-items: center; gap: 6px; white-space: nowrap; }
    .ap-bulk label input { width: 20px; height: 20px; }
    .ap-empty { color: var(--text-muted); padding: 40px 0; text-align: center; max-width: 760px; }
</style>
@endsection

@section('content')
<nav class="ap-tabs" aria-label="Status">
    @foreach($tabs as $key => $label)
        @php
            $n = match ($key) {
                'approved' => ($counts['approved'] ?? 0) + ($counts['edited_approved'] ?? 0),
                'all'      => $counts->sum(),
                default    => $counts[$key] ?? 0,
            };
        @endphp
        <a href="{{ route('approvals.index', array_filter(['status' => $key, 'kind' => $kind, 'client' => $clientId])) }}"
           class="ap-tab @if($tab === $key) active @endif" @if($tab === $key) aria-current="page" @endif>
            {{ $label }}<span class="n">{{ $n }}</span>
        </a>
    @endforeach
</nav>

<form method="GET" action="{{ route('approvals.index') }}" class="ap-filters">
    <input type="hidden" name="status" value="{{ $tab }}">
    <select name="kind" class="form-select" onchange="this.form.submit()" aria-label="Kind">
        <option value="">All kinds</option>
        @foreach(\App\Models\Approval::KIND_LABELS as $k => $label)
            <option value="{{ $k }}" @selected($kind === $k)>{{ $label }}</option>
        @endforeach
    </select>
    <select name="client" class="form-select" onchange="this.form.submit()" aria-label="Client">
        <option value="">All clients</option>
        @foreach($clients as $c)
            <option value="{{ $c->id }}" @selected($clientId === $c->id)>{{ $c->name }}</option>
        @endforeach
    </select>
    <noscript><button class="btn btn-sm btn-outline-secondary">Filter</button></noscript>
</form>

@if($tab === 'pending' && $approvals->count())
    <form id="bulk-form" method="POST" action="{{ route('approvals.bulk') }}"
          onsubmit="var n=document.querySelectorAll('.ap-pick:checked').length; if(!n){alert('Tick at least one item first.');return false;} return confirm('Approve and send ' + n + ' item' + (n===1?'':'s') + '?');">
        @csrf
    </form>
@endif

<div class="ap-list">
    @forelse($approvals as $a)
        <article class="ap-card" id="approval-{{ $a->id }}">
            <div class="ap-head">
                @if($a->status === 'pending')
                    <input type="checkbox" class="ap-pick" name="ids[]" value="{{ $a->id }}" form="bulk-form" aria-label="Select {{ $a->title }}">
                @endif
                <div style="min-width: 0; flex: 1;">
                    <div class="ap-meta">
                        <span class="ap-kind {{ $a->kind }}">{{ \App\Models\Approval::KIND_LABELS[$a->kind] ?? $a->kind }}</span>
                        <span title="{{ $a->created_at }}">{{ $a->created_at?->diffForHumans() }}</span>
                        @if($a->status !== 'pending')<span>· {{ str_replace('_', ' ', $a->status) }}</span>@endif
                    </div>
                    <div class="ap-client">{{ $a->client?->name ?? 'No client linked' }}</div>
                </div>
            </div>

            <div class="ap-title">{{ $a->title }}</div>
            @if($a->context)
                <div class="ap-context">{{ $a->context }}</div>
            @endif

            <div class="ap-body">{{ $a->body() }}</div>
            @if($a->final_body !== null)
                <div class="ap-source">Edited before sending. <details style="display:inline"><summary style="display:inline; cursor:pointer; text-decoration:underline;">Original draft</summary><div class="ap-body" style="margin-top:6px">{{ $a->draft_body }}</div></details></div>
            @endif

            <div class="ap-source">
                To: {{ $a->destination() }}
                @if($a->kind === 'email' && !empty($a->channel_ref['subject'])) · “{{ $a->channel_ref['subject'] }}”@endif
                @if($a->task) · Task: <a href="{{ route('tasks.show', $a->task) }}">{{ $a->task->title }}</a>@endif
                · by {{ $a->created_by }}
                @php $docs = $a->documents(); @endphp
                @if($docs->isNotEmpty())
                    <br>Attachments ({{ $a->kind === 'whatsapp_message' ? 'not sent automatically: send these by hand' : 'as on the draft' }}):
                    @foreach($docs as $d)
                        <a href="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('client-documents.download', now()->addHour(), ['clientFile' => $d->id]) }}" target="_blank" rel="noopener">{{ $d->original_name }}</a>@if(!$loop->last), @endif
                    @endforeach
                @endif
                @if($a->decider) <br>{{ $a->status === 'rejected' ? 'Rejected' : 'Approved' }} by {{ $a->decider->name }}, {{ $a->decided_at?->format('d M Y H:i') }}@endif
                @if($a->sent_at) · sent {{ $a->sent_at->format('d M Y H:i') }}@endif
            </div>

            @if($a->status === 'failed' && $a->error)
                <div class="ap-note err" role="alert"><strong>Not sent.</strong> {{ $a->error }}</div>
            @elseif($a->awaitingSend() && $a->error)
                <div class="ap-note info">{{ $a->error }}</div>
            @elseif($a->awaitingSend())
                <div class="ap-note info">Sending… refresh in a moment.</div>
            @endif

            @if($a->status === 'pending')
                <div class="ap-actions">
                    <form method="POST" action="{{ route('approvals.approve', $a) }}"
                          onsubmit="return confirm(@js($a->sendable() ? 'Send this to ' . $a->destination() . '?' : 'Approve this ' . strtolower(\App\Models\Approval::KIND_LABELS[$a->kind] ?? 'item') . '?'));">
                        @csrf
                        <button class="ap-btn go"><i class="bi bi-send-check"></i> {{ $a->sendable() ? 'Approve & send' : 'Approve' }}</button>
                    </form>
                    <button type="button" class="ap-btn" aria-expanded="false" aria-controls="edit-{{ $a->id }}" onclick="apToggle(this, 'edit-{{ $a->id }}')"><i class="bi bi-pencil"></i> Edit</button>
                    <button type="button" class="ap-btn no" aria-expanded="false" aria-controls="reject-{{ $a->id }}" onclick="apToggle(this, 'reject-{{ $a->id }}')"><i class="bi bi-x-circle"></i> Reject</button>
                    <form method="POST" action="{{ route('approvals.update', $a) }}" class="ap-panel" id="edit-{{ $a->id }}" hidden
                          onsubmit="return confirm(@js($a->sendable() ? 'Send the edited text to ' . $a->destination() . '?' : 'Approve the edited text?'));">
                        @csrf
                        <label class="visually-hidden" for="body-{{ $a->id }}">Edit the reply</label>
                        <textarea id="body-{{ $a->id }}" name="body" required>{{ $a->draft_body }}</textarea>
                        <button class="ap-btn go"><i class="bi bi-send-check"></i> {{ $a->sendable() ? 'Save & send' : 'Save & approve' }}</button>
                    </form>
                    <form method="POST" action="{{ route('approvals.reject', $a) }}" class="ap-panel" id="reject-{{ $a->id }}" hidden>
                        @csrf
                        <label class="visually-hidden" for="reason-{{ $a->id }}">Reason</label>
                        <input type="text" id="reason-{{ $a->id }}" name="reason" placeholder="Reason (optional)" maxlength="300">
                        <button class="ap-btn no"><i class="bi bi-x-circle"></i> Reject. Nothing is sent</button>
                    </form>
                </div>
            @elseif(!$a->sent_at && ($a->status === 'failed' || $a->awaitingSend()))
                <div class="ap-actions" style="grid-template-columns: 1fr 1fr;">
                    @if($a->sendable())
                        <form method="POST" action="{{ route('approvals.retry', $a) }}" onsubmit="return confirm(@js('Try sending to ' . $a->destination() . ' again?'));">
                            @csrf
                            <button class="ap-btn go"><i class="bi bi-arrow-clockwise"></i> Retry</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('approvals.mark-sent', $a) }}" onsubmit="return confirm('Mark this as sent by hand?');">
                        @csrf
                        <button class="ap-btn"><i class="bi bi-check2"></i> Mark sent</button>
                    </form>
                </div>
            @endif
        </article>
    @empty
        <div class="ap-empty">
            @if($tab === 'pending') Nothing waiting for approval. @else Nothing here. @endif
        </div>
    @endforelse
</div>

@if($tab === 'pending' && $approvals->count())
    <div class="ap-bulk">
        <label><input type="checkbox" onchange="document.querySelectorAll('.ap-pick').forEach(c => c.checked = this.checked)"> All</label>
        <button type="submit" form="bulk-form" class="ap-btn go" style="min-height: 46px;"><i class="bi bi-check2-all"></i> Approve selected</button>
    </div>
@endif

<div class="mt-3" style="max-width: 760px;">{{ $approvals->links() }}</div>

<script>
    function apToggle(btn, id) {
        var panel = document.getElementById(id);
        var open = panel.hidden;
        // One panel at a time per card.
        btn.closest('.ap-actions').querySelectorAll('.ap-panel').forEach(function (p) { p.hidden = true; });
        btn.closest('.ap-actions').querySelectorAll('[aria-expanded]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
        panel.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) { var f = panel.querySelector('textarea, input[type=text]'); if (f) f.focus(); }
    }
</script>
@endsection
