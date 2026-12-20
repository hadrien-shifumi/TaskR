<!DOCTYPE html>
{{-- One section of the asynchronous knowledge export, rendered alone.
     The shared stylesheet keeps the sheet geometry of the synchronous
     document — the reserved footer space above all — but the body carries
     no running header nor footer: the global numbering is stamped later,
     on the merged file. --}}
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $section['title'] }}</title>
    @include('pdf.partials.knowledge-export-styles')
    {{-- The chunk carries one section, alone: the shared stylesheet opens
         every .kb-page with a page break (each page starts its own sheet
         in the full document) — here that break would leave a blank first
         sheet, so the first section never forces it. --}}
    <style>
        body > .kb-page { page-break-before: auto; }
    </style>
</head>
<body>
    <section class="kb-page{{ $isGlossary ? ' kb-glossary' : '' }}" id="page-{{ $section['id'] }}">
        @if ($isGlossary)
            <p class="kb-kicker">{{ $glossaryLabel }}</p>
        @endif
        <p class="kb-breadcrumb">{{ $section['breadcrumb'] }}</p>
        <h1 class="kb-title">{{ $section['title'] }}</h1>
        <div class="kb-content">{!! $section['html'] !!}</div>
    </section>
</body>
</html>
