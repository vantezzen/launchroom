{{-- The invitation e-mail, plain-text part (U28). Unescaped: text/plain is never rendered as HTML. --}}
Join {!! $teamName !!}

@foreach ($introLines as $line)
{!! $line !!}

@endforeach
{!! $actionText !!}: {!! $actionUrl !!}

@foreach ($outroLines as $line)
{!! $line !!}
@endforeach
