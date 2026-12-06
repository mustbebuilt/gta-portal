@php
    $uploadedFiles = $p['evidence_files'][$field] ?? [];
@endphp
<div class="setup68-evidence-upload" data-evidence-field="{{ $field }}" style="margin-top:6px;margin-bottom:12px;">
    <label class="button" for="evidence-upload-{{ $field }}">Upload documents</label>
    <input id="evidence-upload-{{ $field }}" type="file" name="evidence_files[{{ $field }}][]" multiple accept=".pdf,.docx,.png,.jpg,.jpeg,.txt" style="margin-left:8px;">
    <small class="muted">Accepted: PDF, DOCX, PNG, JPG, TXT (up to 20 MB per file). You can save a reference only, documents only, or both.</small>
    @if($errors->has('evidence_files.'.$field))
        <div role="alert" class="warn" data-evidence-error="{{ $field }}" style="margin-top:6px;">
            <ul>
                @foreach($errors->get('evidence_files.'.$field) as $errorMessage)
                    <li>{{ $errorMessage }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if(!empty($uploadedFiles))
        <ul data-evidence-list="{{ $field }}" style="margin-top:6px;">
            @foreach($uploadedFiles as $file)
                <li>
                    <a href="{{ route('setup68.evidence.download', [$draft, $field, $file['id']]) }}">{{ $file['name'] }}</a>
                    <small class="muted">({{ number_format(($file['bytes'] ?? 0) / 1024, 1) }} KB)</small>
                </li>
            @endforeach
        </ul>
    @endif
</div>
