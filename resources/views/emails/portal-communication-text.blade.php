Hi {{ $recipientFirstName }},

@foreach($bodyLines as $line)
@if(filled($line)){{ $line }}

@endif
@endforeach
@if(filled($actionUrl))
{{ $actionLabel }}: {{ $actionUrl }}

@endif
@if(filled($secondaryNote))
{{ $secondaryNote }}

@endif
Need help? Call GTA on {{ $helpPhone }}.
{{ $privacyLabel }}: {{ $privacyUrl }}
