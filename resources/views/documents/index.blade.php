@extends('layouts.app')
@section('title', $routes === 'scans.' ? 'Scans' : 'Documents')
@section('page-title', $routes === 'scans.' ? 'Scans' : 'Documents')

@section('content')
@php
    use App\Http\Controllers\DocumentController;

    $isScans = $routes === 'scans.';

    $typeStyle = [
        'folder' => ['bi-folder-fill',              '#f0ad4e'],
        'word'   => ['bi-file-earmark-word-fill',   '#2b579a'],
        'excel'  => ['bi-file-earmark-excel-fill',  '#217346'],
        'pdf'    => ['bi-file-earmark-pdf-fill',    '#d9534f'],
        'image'  => ['bi-file-earmark-image-fill',  '#6f42c1'],
        'other'  => ['bi-file-earmark-fill',        '#8a94a6'],
    ];

    $icon = fn($item) => $typeStyle[$item['_type'] ?? 'other'] ?? $typeStyle['other'];

    // Word and Excel open in Office for the web; everything else just opens.
    $isOffice = fn($item) => in_array($item['_type'] ?? '', ['word', 'excel'], true);

    $keep = fn(array $extra) => array_filter(
        array_merge(['folder' => $folder, 'q' => $search ?: null, 'type' => $type], $extra),
        fn($v) => $v !== null && $v !== ''
    );
@endphp

@if($error)
<div class="alert alert-danger d-flex align-items-start">
    <i class="bi bi-exclamation-octagon me-2 mt-1"></i>
    <div>{{ $error }}</div>
</div>
@endif

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <nav style="font-size: 0.9rem;">
        @if(($search ?? '') !== '')
            <span class="fw-semibold">{{ $items->count() }} result{{ $items->count() === 1 ? '' : 's' }}</span>
            <span class="text-muted">for &ldquo;{{ $search }}&rdquo;</span>
        @else
        <a href="{{ route($routes . 'index') }}" class="text-decoration-none">
            <i class="bi bi-folder2-open me-1"></i> {{ $isScans ? 'Scans' : config('services.sharepoint.root_label', 'Documents') }}
        </a>
        @foreach($breadcrumb as $crumb)
            <span class="text-muted mx-1">/</span>
            @if($loop->last)
                <span class="fw-semibold">{{ $crumb['name'] }}</span>
            @else
                <a href="{{ route($routes . 'index', ['folder' => $crumb['id']]) }}" class="text-decoration-none">{{ $crumb['name'] }}</a>
            @endif
        @endforeach
        @endif
    </nav>

    <form method="GET" class="d-flex gap-2 position-relative" id="searchForm"
          style="flex: 1; max-width: 460px; margin: 0 16px;" autocomplete="off">
        <input type="hidden" name="folder" value="{{ $folder }}">
        <input type="hidden" name="type" value="{{ $type }}">
        <div class="position-relative flex-grow-1">
            <input type="search" name="q" id="searchInput" class="form-control form-control-sm"
                   value="{{ $search ?? '' }}" placeholder="Search files and folders…"
                   role="combobox" aria-expanded="false" aria-controls="suggestBox" aria-autocomplete="list">
            <div id="suggestBox" class="card shadow position-absolute w-100 d-none"
                 style="top: 100%; left: 0; z-index: 1050; margin-top: 4px; max-height: 380px; overflow-y: auto;"
                 role="listbox"></div>
        </div>
        <button class="btn btn-primary btn-sm"><i class="bi bi-search"></i></button>
        @if(($search ?? '') !== '')
            <a href="{{ route($routes . 'index') }}" class="btn btn-outline-primary btn-sm" title="Clear"><i class="bi bi-x-lg"></i></a>
        @endif
    </form>

    <div class="d-flex gap-2">
        @if(!empty($folderUrl))
            <a href="{{ $folderUrl }}" target="_blank" class="btn btn-outline-primary btn-sm"
               title="Open this folder in SharePoint">
                <i class="bi bi-box-arrow-up-right me-1"></i> Open in {{ $isScans ? 'OneDrive' : 'SharePoint' }}
            </a>
        @endif
        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#folderModal">
            <i class="bi bi-folder-plus me-1"></i> New folder
        </button>
        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#uploadModal">
            <i class="bi bi-upload me-1"></i> Upload
        </button>
        @unless($isScans)
        <button class="btn btn-accent btn-sm" onclick="newOffice('docx')">
            <i class="bi bi-file-earmark-word me-1"></i> New Word
        </button>
        <button class="btn btn-accent btn-sm" onclick="newOffice('xlsx')">
            <i class="bi bi-file-earmark-excel me-1"></i> New Excel
        </button>
        @endunless
    </div>
</div>

@if(!empty($typeCounts))
<div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
    <span class="text-muted" style="font-size: 0.8rem;">Show:</span>
    <a href="{{ route($routes . 'index', $keep(['type' => null])) }}"
       class="btn btn-sm btn-{{ $type ? 'outline-primary' : 'primary' }}">
        All <span class="opacity-75">{{ array_sum($typeCounts) }}</span>
    </a>
    @foreach(DocumentController::TYPES as $key => $label)
        @php [$ic, $colour] = $typeStyle[$key]; @endphp
        <a href="{{ route($routes . 'index', $keep(['type' => $key])) }}"
           class="btn btn-sm btn-{{ $type === $key ? 'primary' : 'outline-primary' }} {{ ($typeCounts[$key] ?? 0) === 0 ? 'disabled opacity-50' : '' }}">
            <i class="bi {{ $ic }} me-1" @if($type !== $key) style="color: {{ $colour }};" @endif></i>
            {{ $label }} <span class="opacity-75">{{ $typeCounts[$key] ?? 0 }}</span>
        </a>
    @endforeach
</div>
@endif

<div class="card">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Modified</th>
                    <th>By</th>
                    <th class="text-end">Size</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($items as $item)
                @php [$ic, $colour] = $icon($item); @endphp
                <tr>
                    <td>
                        <i class="bi {{ $ic }} me-2" style="color: {{ $colour }}; font-size: 1.1rem;"></i>
                        @if(isset($item['folder']))
                            <a href="{{ route($routes . 'index', ['folder' => $item['id']]) }}" class="text-decoration-none fw-semibold">
                                {{ $item['name'] }}
                            </a>
                            @isset($item['folder']['childCount'])
                                <span class="text-muted ms-1" style="font-size: 0.76rem;">
                                    {{ $item['folder']['childCount'] }} {{ $item['folder']['childCount'] === 1 ? 'item' : 'items' }}
                                </span>
                            @endisset
                        @else
                            @if($isScans && DocumentController::viewableAs($item['name']))
                                <a href="{{ route($routes . 'view', ['id' => $item['id']]) }}" class="text-decoration-none"
                                   onclick='return showScan(event, this.href, @json($item["name"]))'>{{ $item['name'] }}</a>
                            @else
                                <a href="{{ $item['webUrl'] }}" target="_blank" class="text-decoration-none">{{ $item['name'] }}</a>
                            @endif
                        @endif
                        @if(($search ?? '') !== '' && !empty($item['_path']))
                            <div style="font-size: 0.75rem;">
                                <a href="{{ route($routes . 'index', ['folder' => $item['parentReference']['id'] ?? null]) }}"
                                   class="text-muted text-decoration-none">
                                    <i class="bi bi-folder me-1"></i>{{ $item['_path'] }}
                                </a>
                            </div>
                        @endif
                    </td>
                    <td style="font-size: 0.82rem;">
                        {{ isset($item['lastModifiedDateTime']) ? \Illuminate\Support\Carbon::parse($item['lastModifiedDateTime'])->format('d M Y, H:i') : '—' }}
                    </td>
                    <td style="font-size: 0.82rem;">
                        {{ $item['lastModifiedBy']['user']['displayName'] ?? '—' }}
                    </td>
                    <td class="text-end" style="font-size: 0.82rem;">
                        {{ isset($item['folder']) ? '—' : number_format(($item['size'] ?? 0) / 1024, 0) . ' KB' }}
                    </td>
                    <td class="text-end text-nowrap">
                        @if(isset($item['folder']))
                            <a href="{{ $item['webUrl'] }}" target="_blank" class="btn btn-sm btn-outline-primary" title="Open this folder in SharePoint">
                                <i class="bi bi-box-arrow-up-right"></i>
                            </a>
                        @else
                            @if($isOffice($item))
                                <a href="{{ $item['webUrl'] }}" target="_blank" class="btn btn-sm btn-primary" title="Edit in Office for the web">
                                    <i class="bi bi-pencil-square"></i>
                                </a>
                            @else
                                <a href="{{ $item['webUrl'] }}" target="_blank" class="btn btn-sm btn-outline-primary" title="Open in SharePoint">
                                    <i class="bi bi-box-arrow-up-right"></i>
                                </a>
                            @endif
                            <a href="{{ route($routes . 'download', ['id' => $item['id'], 'name' => $item['name']]) }}"
                               class="btn btn-sm btn-outline-primary" title="Download"><i class="bi bi-download"></i></a>
                            @if(($item['_type'] ?? '') === 'pdf')
                                <button class="btn btn-sm btn-outline-primary" title="Remove the password"
                                        onclick='unlockDoc(@json($item["id"]), @json($item["name"]))'>
                                    <i class="bi bi-unlock"></i>
                                </button>
                            @endif
                        @endif
                        <button class="btn btn-sm btn-outline-primary" title="Move to…"
                                onclick='pickDestination("move", @json($item["id"]), @json($item["name"]))'><i class="bi bi-arrow-right-square"></i></button>
                        <button class="btn btn-sm btn-outline-primary" title="Copy to…"
                                onclick='pickDestination("copy", @json($item["id"]), @json($item["name"]))'><i class="bi bi-copy"></i></button>
                        <button class="btn btn-sm btn-outline-primary" title="Rename"
                                onclick='renameItem(@json($item["id"]), @json($item["name"]))'><i class="bi bi-input-cursor-text"></i></button>
                        <form method="POST" action="{{ route($routes . 'destroy') }}" class="d-inline"
                              onsubmit="return confirm('Delete {{ addslashes($item['name']) }} from {{ $isScans ? 'OneDrive' : 'SharePoint' }}?')">
                            @csrf
                            <input type="hidden" name="id" value="{{ $item['id'] }}">
                            <input type="hidden" name="folder" value="{{ $folder }}">
                            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                </tr>
                @empty
                <tr><td colspan="5" class="text-center text-muted py-5">
                    @if($error)
                        Could not read this folder.
                    @elseif(($search ?? '') !== '')
                        Nothing matched &ldquo;{{ $search }}&rdquo;@if($type) in {{ strtolower(DocumentController::TYPES[$type]) }}@endif.
                    @elseif($type)
                        No {{ strtolower(DocumentController::TYPES[$type]) }} in this folder.
                    @else
                        This folder is empty.
                    @endif
                </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<p class="text-muted mt-3" style="font-size: 0.82rem;">
    <i class="bi bi-info-circle me-1"></i>
    @if($isScans)
    Everything scanned with the printer's <strong>Scan to OneDrive</strong> buttons lands here within about a minute.
    <strong>Move</strong> files a scan in its client's folder.
    @else
    Files live in SharePoint. <strong>Edit</strong> opens Office for the web in a new tab under your own
    Microsoft sign-in, so edits are saved straight back and several people can work on the same file at once.
    @endif
</p>

@if($isScans)
{{-- A scan, shown without leaving the app --}}
<div class="modal fade" id="scanModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="scanTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <iframe id="scanFrame" title="Scan" style="width: 100%; height: 78vh; border: 0; display: block;"></iframe>
            </div>
        </div>
    </div>
</div>
<script>
function showScan(event, url, name) {
    // Ctrl/Cmd-click still opens a tab; phones do too, as they cannot show a PDF in a frame.
    if (event.ctrlKey || event.metaKey || event.shiftKey || window.innerWidth < 768) return true;
    document.getElementById('scanTitle').textContent = name;
    document.getElementById('scanFrame').src = url;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('scanModal')).show();
    return false;
}
document.getElementById('scanModal').addEventListener('hidden.bs.modal', function () {
    document.getElementById('scanFrame').src = 'about:blank';
});
</script>
@endif

{{-- New Office document --}}
<div class="modal fade" id="officeModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="{{ route($routes . 'create-office') }}">
            @csrf
            <input type="hidden" name="folder" value="{{ $folder }}">
            <input type="hidden" name="type" id="officeType">
            <div class="modal-header"><h5 class="modal-title" id="officeTitle">New document</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <label class="form-label">File name</label>
                <input type="text" name="name" id="officeName" class="form-control" required>
                <div class="form-text">Created here, then opened in Office for the web.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Create &amp; open</button>
            </div>
        </form>
    </div>
</div>

{{-- New folder --}}
<div class="modal fade" id="folderModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="{{ route($routes . 'create-folder') }}">
            @csrf
            <input type="hidden" name="folder" value="{{ $folder }}">
            <div class="modal-header"><h5 class="modal-title">New folder</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <label class="form-label">Folder name</label>
                <input type="text" name="name" class="form-control" required>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Create</button>
            </div>
        </form>
    </div>
</div>

{{-- Upload --}}
<div class="modal fade" id="uploadModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="{{ route($routes . 'upload') }}" enctype="multipart/form-data">
            @csrf
            <input type="hidden" name="folder" value="{{ $folder }}">
            <div class="modal-header"><h5 class="modal-title">Upload files</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                @php $lim = \App\Http\Controllers\DocumentController::uploadLimits(); @endphp
                <input type="file" name="files[]" id="uploadInput" class="form-control" multiple required
                       data-max-count="{{ $lim['count'] }}" data-max-kb="{{ $lim['per_file'] }}">
                <div class="form-text">
                    Pick several at once, or drop them on the box.
                    Up to {{ $lim['count'] }} files, each under {{ round($lim['per_file'] / 1024, 1) }} MB
                    and {{ round($lim['total'] / 1024, 1) }} MB in total.
                    Anything larger is best added in SharePoint directly.
                </div>
                <ul id="uploadList" class="mt-2 mb-0 ps-3" style="font-size: 0.8rem; color: var(--text-soft);"></ul>
                <div id="uploadWarn" class="alert alert-warning mt-2 d-none" style="font-size: 0.8rem;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="uploadGo">Upload</button>
            </div>
        </form>
    </div>
</div>

{{-- Rename --}}
<div class="modal fade" id="renameModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="{{ route($routes . 'rename') }}">
            @csrf
            <input type="hidden" name="id" id="renameId">
            <div class="modal-header"><h5 class="modal-title">Rename</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <input type="text" name="name" id="renameName" class="form-control" required>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Rename</button>
            </div>
        </form>
    </div>
</div>
@endsection


{{-- Unlocking happens here in the browser: the file is fetched, decrypted,
     rebuilt and put back, and its contents never reach the server unencrypted. --}}
<div class="modal fade" id="unlockModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title">Remove password</h5>
                    <p class="ws-sub mb-0" id="ulName" style="font-size: .78rem; color: var(--text-muted);"></p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="ulPassword">Password</label>
                    <input type="password" id="ulPassword" class="form-control form-control-sm"
                           placeholder="Leave blank if it opens without one" autocomplete="off">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="ulRes">Rebuild at</label>
                    <select id="ulRes" class="form-select form-select-sm">
                        <option value="2">144 dpi — readable</option>
                        <option value="3" selected>216 dpi — print</option>
                        <option value="4">288 dpi — archival</option>
                    </select>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="ulSave" checked>
                    <label class="form-check-label" for="ulSave">Save the unlocked copy back to this folder</label>
                </div>
                <p class="form-text mb-0">
                    The unlocked copy is rebuilt from the rendered pages, so its text is no longer
                    selectable. The original is left untouched; the new file is named with
                    <code>-unlocked</code>.
                </p>
                <div id="ulStatus" class="mt-3" style="font-size: .83rem;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-accent" id="ulGo">Unlock</button>
            </div>
        </div>
    </div>
</div>

@section('scripts')
<script>
/*
 * Unlocking a document in place.
 *
 * The file is fetched into the browser, decrypted there, rebuilt and uploaded
 * back. The server never holds a decrypted copy and never learns the password,
 * which is the point: these are clients' bank statements and assessment orders.
 *
 * The libraries are only loaded when someone actually unlocks something -
 * around a megabyte of script has no business on every visit to the folder.
 */
(function () {
    let libsReady = null;
    let target = null;

    function loadLibs() {
        if (libsReady) { return libsReady; }

        libsReady = new Promise(function (resolve, reject) {
            const add = (src) => new Promise(function (ok, bad) {
                const t = document.createElement('script');
                t.src = src;
                t.onload = ok;
                t.onerror = () => bad(new Error('could not load ' + src));
                document.head.appendChild(t);
            });

            add('https://cdnjs.cloudflare.com/ajax/libs/pdf-lib/1.17.1/pdf-lib.min.js')
                .then(() => add('https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js'))
                .then(function () {
                    pdfjsLib.GlobalWorkerOptions.workerSrc =
                        'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
                    resolve();
                })
                .catch(reject);
        });

        return libsReady;
    }

    window.unlockDoc = function (id, name) {
        target = { id: id, name: name };
        document.getElementById('ulName').textContent = name;
        document.getElementById('ulPassword').value = '';
        document.getElementById('ulStatus').innerHTML = '';
        document.getElementById('ulGo').disabled = false;
        document.getElementById('ulGo').textContent = 'Unlock';
        new bootstrap.Modal(document.getElementById('unlockModal')).show();
    };

    const say = function (html, bad) {
        const box = document.getElementById('ulStatus');
        box.innerHTML = html;
        box.style.color = bad ? 'var(--danger-ink)' : 'var(--text-soft)';
    };

    document.getElementById('ulGo').addEventListener('click', async function () {
        if (!target) { return; }

        const go = this;
        const password = document.getElementById('ulPassword').value;
        const scale = +document.getElementById('ulRes').value;
        const saveBack = document.getElementById('ulSave').checked;

        go.disabled = true;
        go.textContent = 'Working…';

        try {
            say('Loading the tools…');
            await loadLibs();

            say('Fetching ' + target.name + '…');
            const res = await fetch('{{ route($routes . 'download') }}?id='
                + encodeURIComponent(target.id) + '&name=' + encodeURIComponent(target.name),
                { credentials: 'same-origin' });

            if (!res.ok) { throw new Error('could not fetch the file (' + res.status + ')'); }
            const bytes = new Uint8Array(await res.arrayBuffer());

            say('Opening it…');
            let doc;
            try {
                doc = await pdfjsLib.getDocument({ data: bytes, password: password || undefined }).promise;
            } catch (e) {
                if (e && e.name === 'PasswordException') {
                    throw new Error(password
                        ? 'that password was not accepted'
                        : 'this file needs a password — type it above');
                }
                throw e;
            }

            const out = await PDFLib.PDFDocument.create();

            for (let n = 1; n <= doc.numPages; n++) {
                say('Rebuilding page ' + n + ' of ' + doc.numPages + '…');
                const page = await doc.getPage(n);
                const vp = page.getViewport({ scale: scale });
                const c = document.createElement('canvas');
                c.width = vp.width;
                c.height = vp.height;
                const ctx = c.getContext('2d');
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, c.width, c.height);
                await page.render({ canvasContext: ctx, viewport: vp }).promise;

                const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', 0.92));
                const img = await out.embedJpg(new Uint8Array(await blob.arrayBuffer()));
                const pg = out.addPage([img.width, img.height]);
                pg.drawImage(img, { x: 0, y: 0, width: img.width, height: img.height });
            }

            const saved = await out.save();
            const outName = target.name.replace(/\.pdf$/i, '') + '-unlocked.pdf';
            const blob = new Blob([saved], { type: 'application/pdf' });

            if (!saveBack) {
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = outName;
                a.click();
                say('Unlocked and downloaded. The original is untouched.');
                go.textContent = 'Done';
                return;
            }

            say('Saving it back to SharePoint…');
            const form = new FormData();
            form.append('_token', '{{ csrf_token() }}');
            form.append('folder', @json($folder ?? ''));
            form.append('files[]', new File([blob], outName, { type: 'application/pdf' }));

            const up = await fetch('{{ route($routes . 'upload') }}', {
                method: 'POST',
                body: form,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });

            if (!up.ok) { throw new Error('the upload failed (' + up.status + ')'); }

            say('Saved as <strong>' + outName + '</strong>. Reloading the folder…');
            setTimeout(() => window.location.reload(), 1200);
        } catch (e) {
            say((e && e.message ? e.message : e) + '. Nothing was changed.', true);
            go.disabled = false;
            go.textContent = 'Try again';
        }
    });
})();
</script>
<script>
/*
 * PHP drops files past max_file_uploads without a word, and rejects an
 * oversized one after the whole batch has uploaded. Both are worth catching
 * here, where the user can still do something about it.
 */
(function () {
    var input = document.getElementById('uploadInput');
    if (!input) { return; }

    var list = document.getElementById('uploadList');
    var warn = document.getElementById('uploadWarn');
    var go   = document.getElementById('uploadGo');

    input.addEventListener('change', function () {
        var files = Array.prototype.slice.call(input.files || []);
        var maxCount = parseInt(input.dataset.maxCount, 10);
        var maxKb    = parseInt(input.dataset.maxKb, 10);
        var problems = [];

        list.innerHTML = '';
        files.forEach(function (f) {
            var kb = Math.round(f.size / 1024);
            var li = document.createElement('li');
            li.textContent = f.name + ' — ' + (kb > 1024 ? (kb / 1024).toFixed(1) + ' MB' : kb + ' KB');
            if (kb > maxKb) {
                li.style.color = 'var(--danger-ink)';
                problems.push(f.name + ' is too large');
            }
            list.appendChild(li);
        });

        if (files.length > maxCount) {
            problems.push('Only ' + maxCount + ' files can go up at once; you picked ' + files.length + '.');
        }

        warn.classList.toggle('d-none', problems.length === 0);
        warn.textContent = problems.join(' ');
        go.disabled = problems.length > 0;
    });
})();
</script>


<script>
// ── Search suggestions ──────────────────────────────────────────────────────
(function () {
    const input = document.getElementById('searchInput');
    const box = document.getElementById('suggestBox');

    if (!input || !box) return;

    const ICONS = {
        folder: ['bi-folder-fill', '#f0ad4e'],
        word:   ['bi-file-earmark-word-fill', '#2b579a'],
        excel:  ['bi-file-earmark-excel-fill', '#217346'],
        pdf:    ['bi-file-earmark-pdf-fill', '#d9534f'],
        image:  ['bi-file-earmark-image-fill', '#6f42c1'],
        other:  ['bi-file-earmark-fill', '#8a94a6'],
    };

    let timer = null;
    let pending = null;
    let items = [];
    let active = -1;

    const escape = s => String(s ?? '').replace(/[&<>"']/g, c =>
        ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    // Show where the term matched, since Graph also searches file contents.
    function highlight(name, term) {
        const safe = escape(name);
        if (!term) return safe;
        const i = safe.toLowerCase().indexOf(term.toLowerCase());
        if (i < 0) return safe;
        return safe.slice(0, i) + '<strong>' + safe.slice(i, i + term.length) + '</strong>' + safe.slice(i + term.length);
    }

    function close() {
        box.classList.add('d-none');
        input.setAttribute('aria-expanded', 'false');
        active = -1;
    }

    function render(term) {
        if (!items.length) {
            box.innerHTML = '<div class="px-3 py-2 text-muted" style="font-size:0.84rem;">No matches</div>';
        } else {
            box.innerHTML = items.map((it, i) => {
                const [ic, colour] = ICONS[it.type] || ICONS.other;
                return `<a href="${escape(it.folder
                            ? '{{ route($routes . 'index') }}?folder=' + encodeURIComponent(it.id)
                            : it.url)}"
                           ${it.folder ? '' : 'target="_blank" rel="noopener"'}
                           class="d-block px-3 py-2 text-decoration-none suggest-item ${i === active ? 'bg-light' : ''}"
                           data-index="${i}" role="option">
                          <i class="bi ${ic} me-2" style="color:${colour};"></i>
                          <span style="font-size:0.88rem;">${highlight(it.name, term)}</span>
                          ${it.path ? `<div class="text-muted" style="font-size:0.73rem; padding-left:1.6rem;">
                              <i class="bi bi-folder me-1"></i>${escape(it.path)}</div>` : ''}
                        </a>`;
            }).join('');
        }

        box.classList.remove('d-none');
        input.setAttribute('aria-expanded', 'true');
    }

    function move(step) {
        if (box.classList.contains('d-none') || !items.length) return;
        active = (active + step + items.length) % items.length;
        render(input.value.trim());
        box.querySelector(`[data-index="${active}"]`)?.scrollIntoView({block: 'nearest'});
    }

    input.addEventListener('input', () => {
        const term = input.value.trim();
        clearTimeout(timer);

        if (term.length < 2) { close(); return; }

        // Debounced: this is a Graph round trip per call.
        timer = setTimeout(async () => {
            if (pending) pending.abort();
            pending = new AbortController();

            try {
                const res = await fetch('{{ route($routes . 'suggest') }}?q=' + encodeURIComponent(term),
                    {signal: pending.signal, headers: {'Accept': 'application/json'}});
                if (!res.ok) return;
                const data = await res.json();
                items = data.items || [];
                active = -1;
                render(term);
            } catch (e) {
                // aborted or offline — leave whatever is on screen
            }
        }, 300);
    });

    input.addEventListener('keydown', e => {
        if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
        else if (e.key === 'Escape') { close(); }
        else if (e.key === 'Enter' && active >= 0) {
            e.preventDefault();
            box.querySelector(`[data-index="${active}"]`)?.click();
        }
    });

    document.addEventListener('click', e => {
        if (!box.contains(e.target) && e.target !== input) close();
    });

    input.addEventListener('focus', () => { if (items.length) render(input.value.trim()); });
})();

const officeModal = new bootstrap.Modal(document.getElementById('officeModal'));
const renameModal = new bootstrap.Modal(document.getElementById('renameModal'));

function newOffice(type) {
    document.getElementById('officeType').value = type;
    document.getElementById('officeTitle').textContent = type === 'docx' ? 'New Word document' : 'New Excel workbook';
    document.getElementById('officeName').value = '';
    officeModal.show();
}

function renameItem(id, name) {
    document.getElementById('renameId').value = id;
    document.getElementById('renameName').value = name;
    renameModal.show();
}

// A document just created is opened straight away, so the user lands in Office.
@if(session('open_url'))
window.open(@json(session('open_url')), '_blank');
@endif
</script>

{{-- Move / copy destination picker. Browses folders only: files are never a
     destination, so showing them would just be noise to scroll past. --}}
<div class="modal fade" id="destModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="POST" id="destForm">
            @csrf
            <input type="hidden" name="id" id="destItemId">
            <input type="hidden" name="target" id="destTargetId">
            <div class="modal-header">
                <h5 class="modal-title" id="destTitle">Move to…</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2" style="font-size: 0.84rem;">
                    <span class="text-muted">Item:</span> <strong id="destItemName"></strong>
                </p>

                <nav id="destCrumbs" class="d-flex flex-wrap align-items-center gap-1 mb-2"
                     style="font-size: 0.8rem;" aria-label="Destination folder path"></nav>

                <div id="destList" class="border rounded" style="max-height: 300px; overflow-y: auto;"></div>

                <p class="form-text mt-2 mb-0">
                    Choosing <strong>Move here</strong> drops it into the folder shown above.
                    Click a folder name to go deeper.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="destSubmit">Move here</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var MOVE_URL = @json(route($routes . 'move'));
    var COPY_URL = @json(route($routes . 'copy'));
    var LIST_URL = @json(route('documents.folders'));

    var modalEl = document.getElementById('destModal');
    var modal   = new bootstrap.Modal(modalEl);
    var list    = document.getElementById('destList');
    var crumbs  = document.getElementById('destCrumbs');

    var mode = 'move';

    function label(n) {
        return n === 1 ? '1 item' : n + ' items';
    }

    function render(data) {
        document.getElementById('destTargetId').value = data.current || '';

        // Path back up to the root.
        crumbs.innerHTML = '';
        var trail = [{ id: '', name: @json(config('services.sharepoint.root_label', 'Clients')) }]
            .concat(data.breadcrumb || []);

        trail.forEach(function (c, i) {
            if (i) {
                var sep = document.createElement('span');
                sep.className = 'text-muted';
                sep.textContent = '/';
                crumbs.appendChild(sep);
            }
            var a = document.createElement('button');
            a.type = 'button';
            a.className = 'btn btn-sm btn-link p-0 text-decoration-none';
            a.style.fontSize = '0.8rem';
            a.textContent = c.name;
            a.addEventListener('click', function () { load(c.id); });
            crumbs.appendChild(a);
        });

        // Sub-folders.
        list.innerHTML = '';
        if (!(data.folders || []).length) {
            list.innerHTML = '<div class="p-3 text-muted" style="font-size:0.84rem;">No sub-folders here. '
                           + 'You can still drop the item into this folder.</div>';
            return;
        }
        data.folders.forEach(function (f) {
            var row = document.createElement('button');
            row.type = 'button';
            row.className = 'btn btn-link d-flex justify-content-between align-items-center w-100 '
                          + 'text-decoration-none text-start px-3 py-2 border-bottom';
            row.style.fontSize = '0.85rem';
            row.innerHTML = '<span><i class="bi bi-folder-fill me-2"></i></span>';
            row.firstChild.appendChild(document.createTextNode(f.name));
            var count = document.createElement('span');
            count.className = 'text-muted';
            count.style.fontSize = '0.76rem';
            count.textContent = label(f.children);
            row.appendChild(count);
            row.addEventListener('click', function () { load(f.id); });
            list.appendChild(row);
        });
    }

    function load(id) {
        list.innerHTML = '<div class="p-3 text-muted" style="font-size:0.84rem;">Loading…</div>';
        fetch(LIST_URL + (id ? ('?id=' + encodeURIComponent(id)) : ''))
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.error) {
                    list.innerHTML = '<div class="p-3" style="font-size:0.84rem;">' + d.error + '</div>';
                    return;
                }
                render(d);
            })
            .catch(function () {
                list.innerHTML = '<div class="p-3" style="font-size:0.84rem;">Could not reach SharePoint.</div>';
            });
    }

    window.pickDestination = function (which, id, name) {
        mode = which;
        document.getElementById('destItemId').value = id;
        document.getElementById('destItemName').textContent = name;
        document.getElementById('destTitle').textContent = which === 'copy' ? 'Copy to…' : 'Move to…';
        document.getElementById('destSubmit').textContent = which === 'copy' ? 'Copy here' : 'Move here';
        document.getElementById('destForm').action = which === 'copy' ? COPY_URL : MOVE_URL;
        modal.show();
        load(@json($isScans ? '' : ($folder ?? '')) || '');
    };
})();
</script>

@endsection
