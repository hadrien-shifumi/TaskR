<!DOCTYPE html>
{{-- The summary of the assembled knowledge export, rendered alone. Its
      entries are plain text: the links of the document rendered in one
      piece point at sections living in other files, they would not
      survive the merge. The numbers are the global sheets, computed from
      the measures the section jobs recorded. --}}
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @include('pdf.partials.knowledge-export-styles')
    {{-- The summary stands alone: the shared stylesheet opens it with a
          page break (it follows the glossary in the full document) — here
          that break would leave a blank first sheet. --}}
    <style>
        body > .toc { page-break-before: auto; }
    </style>
</head>
<body>
    <section class="toc">
        <h1 class="toc-heading">{{ $labels['contents'] }}</h1>
        <table class="toc-table">
            <tbody>
                @foreach ($toc as $entry)
                    <tr class="toc-entry">
                        <td class="toc-title" style="padding-left: {{ $entry['depth'] * $tocIndentPt }}pt">{{ $entry['title'] }}</td>
                        <td class="toc-page">{{ $entry['number'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
</body>
</html>
