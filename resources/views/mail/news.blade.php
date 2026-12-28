<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $title }}</title>
</head>
<body style="margin:0;padding:24px 12px;font:15px/1.55 -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
<div style="max-width:600px;margin:0 auto;">
    <p style="margin:0 0 4px;font-size:13px;opacity:.65;">{{ config('app.name') }}</p>
    <h1 style="margin:0 0 20px;font-size:20px;line-height:1.35;font-weight:600;">{{ $title }}</h1>
    @foreach ($items as $item)
        <div style="margin:0 0 18px;">
            <p style="margin:0;">{{ $item['line'] }}@if (! empty($item['where'])) <span style="font:13px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;opacity:.75;">{{ $item['where'] }}</span>@endif</p>
            @if (! empty($item['quote']))
                <blockquote style="margin:8px 0 0;padding:2px 0 2px 14px;border-left:3px solid #8888;">{!! nl2br(e($item['quote'])) !!}</blockquote>
            @endif
        </div>
    @endforeach
    <p style="margin:24px 0;"><a href="{{ $url }}" style="display:inline-block;padding:10px 18px;border-radius:8px;background:#18181b;color:#ffffff;text-decoration:none;font-weight:600;">{{ $button }}</a></p>
    <p style="margin:28px 0 0;padding-top:14px;border-top:1px solid #8884;font-size:13px;opacity:.65;">You asked to hear of this: “{{ $why }}”. <a href="{{ $settings }}" style="color:inherit;">Choose what Hub writes to you about</a>.</p>
</div>
</body>
</html>
