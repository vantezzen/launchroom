{{-- The invitation e-mail, HTML part (U28). Inline styles only: mail clients drop stylesheets. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $subject ?? 'Invitation' }}</title>
</head>
<body style="margin:0;padding:0;background:#fafafa;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif;color:#171717;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;">
    <tr>
        <td align="center" style="padding:40px 16px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;background:#ffffff;border:1px solid #ebebeb;border-radius:14px;">
                <tr>
                    <td style="padding:32px 32px 8px;">
                        <p style="margin:0 0 24px;font-size:14px;font-weight:600;letter-spacing:-0.01em;">launchroom</p>
                        <h1 style="margin:0 0 16px;font-size:22px;line-height:28px;font-weight:600;letter-spacing:-0.02em;">Join {{ $teamName }}</h1>
                        @foreach ($introLines as $line)
                            <p style="margin:0 0 12px;font-size:15px;line-height:22px;color:{{ $loop->last ? '#4d4d4d' : '#171717' }};">{{ $line }}</p>
                        @endforeach
                    </td>
                </tr>
                <tr>
                    <td style="padding:16px 32px 8px;">
                        <a href="{{ $actionUrl }}" style="display:inline-block;background:#171717;color:#ffffff;text-decoration:none;font-size:14px;font-weight:500;line-height:20px;padding:10px 18px;border-radius:8px;">{{ $actionText }}</a>
                    </td>
                </tr>
                <tr>
                    <td style="padding:16px 32px 32px;">
                        @foreach ($outroLines as $line)
                            <p style="margin:0 0 8px;font-size:13px;line-height:18px;color:#4d4d4d;">{{ $line }}</p>
                        @endforeach
                        <p style="margin:16px 0 0;font-size:12px;line-height:16px;color:#8f8f8f;word-break:break-all;">{{ $actionUrl }}</p>
                    </td>
                </tr>
            </table>
            @if ($host !== '')
                <p style="margin:16px 0 0;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;color:#8f8f8f;">{{ $host }}</p>
            @endif
        </td>
    </tr>
</table>
</body>
</html>
