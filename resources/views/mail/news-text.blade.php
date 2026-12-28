{!! $title !!}

@foreach ($items as $item)
{!! $item['line'] !!}@if (! empty($item['where'])) ({!! $item['where'] !!})@endif

@if (! empty($item['quote']))
{!! preg_replace('/^/m', '> ', $item['quote']) !!}

@endif
@endforeach

{!! $button !!}: {!! $url !!}

--
You asked to hear of this: "{!! $why !!}".
Choose what Hub writes to you about: {!! $settings !!}
