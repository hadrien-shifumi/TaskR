<!DOCTYPE html>
{{-- The PDF export of a project's knowledge base. Everything this template
     prints is escaped here, except the page bodies: they reach it as HTML
     already neutralized by SafeMarkdown. The sheet is laid out with the
     block-and-table means the rendering engine supports — no flexbox, no
     grid — on the fonts the engine embeds. --}}
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @include('pdf.partials.knowledge-export-styles')
</head>
<body>
    <div class="running-header">{{ $header }}</div>
    <div class="running-footer">
        {{ $labels['page'] }} <span class="page-current"></span>@if ($totalPages !== null) {{ $labels['pageOf'] }}@endif
    </div>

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

    @if ($glossary !== null)
        <section class="kb-page kb-glossary" id="page-{{ $glossary['id'] }}">
            <p class="kb-kicker">{{ $labels['glossary'] }}</p>
            <p class="kb-breadcrumb">{{ $glossary['breadcrumb'] }}</p>
            <h1 class="kb-title">{{ $glossary['title'] }}</h1>
            <div class="kb-content">{!! $glossary['html'] !!}</div>
        </section>
    @endif

    <section class="toc">
        <h1 class="toc-heading">{{ $labels['contents'] }}</h1>
        <table class="toc-table">
            <tbody>
                @foreach ($toc as $entry)
                    <tr class="toc-entry">
                        <td class="toc-title" style="padding-left: {{ $entry['depth'] * $tocIndentPt }}pt">
                            <a href="#page-{{ $entry['id'] }}">{{ $entry['title'] }}</a>
                        </td>
                        <td class="toc-page">{{ $entry['number'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>

    @foreach ($pages as $page)
        <section class="kb-page" id="page-{{ $page['id'] }}">
            <p class="kb-breadcrumb">{{ $page['breadcrumb'] }}</p>
            <h1 class="kb-title">{{ $page['title'] }}</h1>
            <div class="kb-content">{!! $page['html'] !!}</div>
        </section>
    @endforeach
</body>
</html>
