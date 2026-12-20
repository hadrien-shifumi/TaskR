<!DOCTYPE html>
{{-- The pagination overlay of an assembled knowledge export: as many
      empty sheets as the merged file counts, each carrying nothing but
      the running header and the footer with the engine's page counter.
      It shares the stylesheet of the document rendered in one piece —
      same font, size and margins — and the merge lays each of its sheets
      over the sheet of the merged file that carries the same rank. --}}
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @include('pdf.partials.knowledge-export-styles')
    {{-- Every sheet after the first opens with a forced break: the empty
          blocks below give the document exactly the sheet count asked. --}}
    <style>
        .stamp-sheet + .stamp-sheet { page-break-before: always; }
    </style>
</head>
<body>
    <div class="running-header">{{ $header }}</div>
    <div class="running-footer">
        {{ $labels['page'] }} <span class="page-current"></span> {{ $labels['pageOf'] }}
    </div>

    @for ($sheet = 0; $sheet < $sheetCount; $sheet++)
        <div class="stamp-sheet"></div>
    @endfor
</body>
</html>
