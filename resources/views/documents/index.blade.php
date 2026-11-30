@extends('layouts.app')
@section('title', 'Documents')
@section('content')
    @php $canExport = \Illuminate\Support\Facades\Gate::allows('export'); @endphp
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="mb-0">Documents</h4>
        @can('manage')
            <a href="{{ route('upload') }}" class="btn btn-primary btn-sm"><i class="bi bi-upload"></i> Upload</a>
        @endcan
    </div>
    <form class="row g-2 mb-3">
        <div class="col-md-3"><select name="category" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="">All categories</option>
                @foreach ($categories as $c)
                    <option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }}</option>
                @endforeach
            </select></div>
        <div class="col-md-3"><select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="">All OCR statuses</option>
                @foreach (\App\Models\Document::STATUS_LABELS as $k => $v)
                    <option value="{{ $k }}" @selected(request('status') === $k)>{{ $v }}</option>
                @endforeach
            </select></div>
        <div class="col-md-2"><input name="year" class="form-control form-control-sm" placeholder="Year"
                value="{{ request('year') }}"></div>
    </form>
    @if ($canExport)
        <form id="bulkForm" method="post" action="{{ route('documents.download-selected') }}">
            @csrf
            <input type="hidden" name="ids" id="bulkIds">
        </form>
        <div id="bulkBar" class="alert alert-primary d-none align-items-center justify-content-between py-2 mb-2 sticky-top"
            style="top:.5rem;z-index:5" data-max="{{ (int) config('archive.bulk_zip_max_files', 500) }}">
            <div><strong id="selCount">0</strong> selected</div>
            <div class="d-flex gap-2">
                <button type="button" id="bulkDownload" class="btn btn-sm btn-primary"><i class="bi bi-download"></i>
                    <span id="bulkLabel">Download</span></button>
                <button type="button" id="bulkClear" class="btn btn-sm btn-outline-secondary">Clear</button>
            </div>
        </div>
    @endif
    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        @if ($canExport)
                            <th style="width:36px"><input type="checkbox" class="form-check-input" id="selAll"
                                    title="Select all"></th>
                        @endif
                        <th>Filename</th>
                        <th>OCR</th>
                        <th>Year</th>
                        <th>Pages</th>
                        <th>Person/Party</th>
                        <th>Type</th>
                        <th>Category</th>
                        <th>Date</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                @forelse ($documents as $d)
                    <tr>
                        @if ($canExport)
                            <td><input type="checkbox" class="form-check-input row-check" value="{{ $d->id }}"></td>
                        @endif
                        <td
                            style="min-width:200px;max-width:320px;white-space:normal;overflow-wrap:anywhere;word-break:break-word">
                            <a href="{{ route('documents.show', $d) }}">{{ $d->original_filename }}</a>
                        </td>
                        <td><span class="badge text-bg-{{ $d->statusColor() }}">{{ $d->statusLabel() }}</span></td>
                        <td>{{ $d->year ?? '—' }}</td>
                        <td>{{ $d->page_count }}</td>
                        <td>{{ $d->party?->name ?? '—' }}</td>
                        <td>{{ $d->type?->name ?? '—' }}</td>
                        <td>{{ $d->category?->name ?? '—' }}</td>



                        <td class="text-nowrap">{{ $d->created_at->format('Y-m-d') }}</td>
                        <td class="text-end text-nowrap">
                            <a class="btn btn-sm btn-outline-primary" href="{{ route('documents.show', $d) }}">View</a>
                            @can('export')
                                <a class="btn btn-sm btn-outline-secondary"
                                    href="{{ route('documents.download', $d) }}">Download</a>
                                <a class="btn btn-sm btn-outline-secondary" target="_blank"
                                    href="{{ route('documents.print', $d) }}">Print</a>
                            @endcan
                            @can('manage')
                                <a class="btn btn-sm btn-outline-secondary" href="{{ route('documents.edit', $d) }}">Edit</a>
                                <form method="post" action="{{ route('documents.destroy', $d) }}" class="d-inline"
                                    onsubmit="return confirm('Delete this document? An administrator can still restore it.')">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-sm btn-outline-danger" title="Delete (can be restored)"><i
                                            class="bi bi-trash"></i></button>
                                </form>
                            @endcan

                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $canExport ? 10 : 9 }}" class="text-center text-muted py-4">No documents found.</td>
                    </tr>
                @endforelse
            </table>
        </div>
    </div>
    @if ($canExport)
        @push('scripts')
            <script>
                (function () {
                    const bar = document.getElementById('bulkBar');
                    const all = document.getElementById('selAll');
                    const count = document.getElementById('selCount');
                    const label = document.getElementById('bulkLabel');
                    const max = parseInt(bar.dataset.max, 10);
                    const boxes = () => Array.from(document.querySelectorAll('.row-check'));
                    let last = null;

                    function refresh() {
                        const b = boxes(), sel = b.filter(x => x.checked);
                        count.textContent = sel.length;
                        label.textContent = sel.length > 1 ? 'Download ' + sel.length + ' files as ZIP' : 'Download file';
                        bar.classList.toggle('d-none', sel.length === 0);
                        bar.classList.toggle('d-flex', sel.length > 0);
                        all.checked = sel.length > 0 && sel.length === b.length;
                        all.indeterminate = sel.length > 0 && sel.length < b.length;
                        b.forEach(x => x.closest('tr').classList.toggle('table-active', x.checked));
                    }

                    all.addEventListener('change', () => { boxes().forEach(x => x.checked = all.checked); refresh(); });

                    // click = toggle, shift+click = select the range from the last clicked box
                    document.addEventListener('click', e => {
                        const cb = e.target.closest('.row-check');
                        if (!cb) return;
                        if (e.shiftKey && last && last !== cb) {
                            const b = boxes(), i = b.indexOf(last), j = b.indexOf(cb);
                            b.slice(Math.min(i, j), Math.max(i, j) + 1).forEach(x => x.checked = cb.checked);
                        }
                        last = cb;
                        refresh();
                    });

                    document.getElementById('bulkClear').addEventListener('click', () => {
                        boxes().forEach(x => x.checked = false); refresh();
                    });

                    document.getElementById('bulkDownload').addEventListener('click', () => {
                        const ids = boxes().filter(x => x.checked).map(x => x.value);
                        if (!ids.length) return;
                        if (ids.length > max) {
                            alert('Please select at most ' + max + ' documents at a time (' + ids.length + ' selected).');
                            return;
                        }
                        document.getElementById('bulkIds').value = ids.join(',');
                        document.getElementById('bulkForm').submit();
                    });

                    refresh();
                })();
            </script>
        @endpush
    @endif
    {{-- <div class="mt-3">{{ $documents?->links() ?? "" }}</div> --}}
@endsection
