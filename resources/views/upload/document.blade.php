@extends('layouts.app')
@section('title', 'Upload documents')
@section('content')
<h4>Upload Documents</h4>
<form method="post" action="{{ route('upload.store') }}" enctype="multipart/form-data" class="card shadow-sm" style="max-width:720px"><div class="card-body">
    @csrf
    <label class="form-label">Choose one or more files</label>
    <input type="file" id="files" name="files[]" class="form-control mb-2" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" multiple required>
    <div id="file-summary" class="small text-muted mb-2"></div>
    <ul id="file-list" class="list-group list-group-flush small mb-3" style="max-height:220px;overflow:auto"></ul>
    <div class="form-text mb-3">Hold Ctrl (or Shift) to select many files. Supported: PDF, JPG, JPEG, PNG, TIFF, TIF. OCR runs in the background; you don't have to wait.</div>
    <button class="btn btn-primary" id="upload-btn"><i class="bi bi-upload"></i> Upload</button>
</div></form>

@if (session('upload_results'))
<div class="card shadow-sm mt-3" style="max-width:720px">
    <div class="card-header fw-semibold">Upload results</div>
    <ul class="list-group list-group-flush">
        @foreach (session('upload_results') as $r)
            @php $color = ['imported' => 'success', 'duplicate' => 'warning', 'unsupported' => 'secondary'][$r['status']] ?? 'danger'; @endphp
            <li class="list-group-item d-flex justify-content-between align-items-start gap-2">
                <div style="min-width:0;word-break:break-word">
                    @if ($r['url'])<a href="{{ $r['url'] }}">{{ $r['name'] }}</a>@else{{ $r['name'] }}@endif
                    <div class="small text-muted">{{ $r['message'] }}</div>
                </div>
                <span class="badge text-bg-{{ $color }}">{{ ucfirst($r['status']) }}</span>
            </li>
        @endforeach
    </ul>
</div>
@endif
@endsection
@push('scripts')
<script>
(function () {
    const input = document.getElementById('files');
    const list = document.getElementById('file-list');
    const summary = document.getElementById('file-summary');
    const btn = document.getElementById('upload-btn');
    const fmt = b => b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';

    input.addEventListener('change', () => {
        list.innerHTML = '';
        const files = Array.from(input.files);
        summary.textContent = files.length ? files.length + ' file(s) selected' : '';
        files.forEach(f => {
            const li = document.createElement('li');
            li.className = 'list-group-item d-flex justify-content-between gap-2 px-0';
            li.style.wordBreak = 'break-word';
            const n = document.createElement('span'); n.textContent = f.name;
            const s = document.createElement('span'); s.className = 'text-muted text-nowrap'; s.textContent = fmt(f.size);
            li.append(n, s);
            list.appendChild(li);
        });
    });

    input.form.addEventListener('submit', () => {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Uploading…';
    });
})();
</script>
@endpush
