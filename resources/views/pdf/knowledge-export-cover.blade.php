<!DOCTYPE html>
{{-- The cover of the assembled knowledge export, rendered alone: the
      cover of the document rendered in one piece, without the running
      header nor footer — the pagination overlay stamps them on every
      sheet of the merged file. --}}
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @include('pdf.partials.knowledge-export-styles')
</head>
<body>
    <section class="cover">
        <p class="cover-kicker">{{ $labels['document'] }}</p>
        <h1 class="cover-title">{{ $project }}</h1>
        <p class="cover-document">{{ $workspace }}</p>
        <table class="cover-meta">
            <tr>
                <th>{{ $labels['pageCount'] }}</th>
                <td>{{ $exportedPages }}</td>
            </tr>
            <tr>
                <th>{{ $extractedOnLabel }}</th>
                <td>{{ $extractedOn }}</td>
            </tr>
        </table>
    </section>
</body>
</html>
