@extends('emails.layout')

@section('title', $title)

@section('content')
    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        {{ $title }}
    </h1>

    @if (! empty($imageUrl))
        <div style="text-align: center; margin-bottom: 20px;">
            <img src="{{ $imageUrl }}" alt="" style="max-width: 100%; height: auto; border-radius: 12px;">
        </div>
    @endif

    <p style="color: #374151; margin-bottom: 16px; white-space: pre-line;">{{ $bodyText }}</p>

    @if (! empty($url))
        <div style="text-align: center; margin: 30px 0;">
            <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
                <tr>
                    <td align="center" bgcolor="#7C3AED" style="border-radius: 10px;">
                        <a href="{{ $url }}" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                            Открыть
                        </a>
                    </td>
                </tr>
            </table>
        </div>
    @endif
@endsection
