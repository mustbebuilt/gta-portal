<!doctype html>
<html lang="en-GB">
<head><meta charset="utf-8"><title>{{ $delivery->subject }}</title></head>
<body style="font-family: system-ui, -apple-system, sans-serif; color: #13334b; background: #f4f7f9; margin: 0; padding: 24px;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #d7e1e8; border-radius: 8px;">
    <tr><td style="background: #12344d; color: #ffffff; padding: 16px 24px; font-weight: 700; font-size: 18px;">GTA Apprentice Portal</td></tr>
    <tr><td style="padding: 24px;">
        <p style="margin-top: 0;">Hi {{ $recipientFirstName }},</p>
        @foreach($bodyLines as $line)
            @if(filled($line))<p>{{ $line }}</p>@endif
        @endforeach
        @if(filled($actionUrl))
            <p style="margin: 24px 0;">
                <a href="{{ $actionUrl }}" style="display: inline-block; background: #00675d; color: #ffffff; text-decoration: none; font-weight: 700; padding: 12px 20px; border-radius: 6px;">{{ $actionLabel }}</a>
            </p>
            <p style="font-size: 13px; color: #415e70;">If the button does not open, copy this link: {{ $actionUrl }}</p>
        @endif
        @if(filled($secondaryNote))
            <p style="font-size: 13px; color: #415e70;">{{ $secondaryNote }}</p>
        @endif
        <hr style="border: 0; border-top: 1px solid #d7e1e8; margin: 20px 0;">
        <p style="font-size: 13px; color: #415e70; margin-bottom: 4px;">Need help? Call GTA on <strong>{{ $helpPhone }}</strong>.</p>
        <p style="font-size: 13px; color: #415e70; margin-top: 0;"><a href="{{ $privacyUrl }}">{{ $privacyLabel }}</a></p>
    </td></tr>
</table>
</body>
</html>
