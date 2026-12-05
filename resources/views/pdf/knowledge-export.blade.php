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
    <style>
        @page { size: A4; margin: 24mm 18mm 22mm 18mm; }

        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 10pt;
            line-height: 1.45;
            color: #1f2937;
            word-wrap: break-word;
        }

        a { color: #1d4ed8; text-decoration: none; }

        h1, h2, h3, h4, h5, h6 {
            font-family: "DejaVu Sans", sans-serif;
            color: #111827;
            font-weight: bold;
            page-break-after: avoid;
        }

        /* ── Running header and footer, repeated on every sheet ────────── */

        .running-header {
            position: fixed;
            top: -16mm;
            left: 0;
            right: 0;
            font-size: 8pt;
            color: #6b7280;
            border-bottom: 0.4pt solid #d1d5db;
            padding-bottom: 2pt;
        }

        .running-footer {
            position: fixed;
            bottom: -15mm;
            left: 0;
            right: 0;
            font-size: 8pt;
            color: #6b7280;
            text-align: center;
        }

        /* The current sheet number comes from the engine's page counter. */
        .page-current::after { content: counter(page); }

        /* ── Cover ──────────────────────────────────────────────────────── */

        /* Every section that follows the cover starts a sheet of its own:
           the cover must not force a break as well, or a blank sheet would
           come in between. */
        .cover { padding-top: 52mm; }

        .cover-kicker {
            margin: 0 0 5mm;
            font-size: 10pt;
            color: #6b7280;
            text-transform: uppercase;
        }

        .cover-title { font-size: 30pt; line-height: 1.15; margin: 0 0 5mm; }

        .cover-document { margin: 0 0 26mm; font-size: 15pt; color: #1d4ed8; }

        /* Auto layout: the label column keeps its width, the values follow.
           (The engine's fixed layout shares the width evenly between the
           columns, whatever widths are declared.) */
        .cover-meta { width: 165mm; border-collapse: collapse; margin: 0 0 8mm; }

        .cover-meta th {
            width: 46mm;
            padding: 3.5pt 0;
            text-align: left;
            vertical-align: top;
            font-weight: normal;
            color: #6b7280;
        }

        .cover-meta td { padding: 3.5pt 0; text-align: left; vertical-align: top; font-weight: bold; }

        /* ── A knowledge page: one section, its own first sheet ─────────── */

        .kb-page { page-break-before: always; }

        .kb-kicker {
            margin: 0 0 3pt;
            font-size: 8pt;
            color: #1d4ed8;
            text-transform: uppercase;
        }

        .kb-breadcrumb { margin: 0 0 4pt; font-size: 8.5pt; color: #6b7280; }

        .kb-title {
            font-size: 20pt;
            line-height: 1.2;
            margin: 0 0 10pt;
            padding-bottom: 6pt;
            border-bottom: 0.6pt solid #d1d5db;
        }

        /* ── The page body (rendered Markdown) ──────────────────────────── */

        .kb-content > *:first-child { margin-top: 0; }

        .kb-content p { margin: 0 0 6pt; }

        .kb-content h2 { font-size: 15pt; margin: 14pt 0 6pt; }
        .kb-content h3 { font-size: 12.5pt; margin: 12pt 0 4pt; }
        .kb-content h4, .kb-content h5, .kb-content h6 { font-size: 11pt; margin: 10pt 0 4pt; }

        .kb-content ul, .kb-content ol { margin: 0 0 6pt; padding-left: 16pt; }
        .kb-content li { margin: 0; }

        /* A task line opens with its ☐ / ☑ marker: no bullet on top. */
        .kb-content ul.task-list { list-style-type: none; padding-left: 12pt; }
        .task-marker { color: #1d4ed8; }

        .kb-content blockquote {
            margin: 0 0 6pt;
            padding: 1pt 0 1pt 8pt;
            border-left: 2pt solid #d1d5db;
            color: #4b5563;
        }

        .kb-content hr { border: none; border-top: 0.5pt solid #d1d5db; margin: 10pt 0; }

        .kb-content code {
            font-family: "DejaVu Sans Mono", monospace;
            font-size: 8.6pt;
            background-color: #f3f4f6;
            padding: 0 1.5pt;
        }

        .kb-content pre {
            margin: 0 0 8pt;
            padding: 6pt;
            border: 0.4pt solid #d1d5db;
            background-color: #f8fafc;
            white-space: pre-wrap;
        }

        .kb-content pre code { background-color: transparent; padding: 0; font-size: 8.4pt; line-height: 1.35; }

        .kb-content .md-unparsed { font-family: "DejaVu Sans Mono", monospace; font-size: 8.4pt; white-space: pre-wrap; }

        .md-image { color: #6b7280; font-style: italic; }

        /* The columns share the width of the sheet, a long table continues
           on the next sheet with its header row, a single row is never cut. */
        .kb-content table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin: 0 0 8pt;
            page-break-inside: auto;
        }

        .kb-content thead { display: table-header-group; }
        .kb-content tr { page-break-inside: avoid; }

        .kb-content th, .kb-content td {
            border: 0.4pt solid #d1d5db;
            padding: 3pt 4pt;
            text-align: left;
            vertical-align: top;
        }

        .kb-content th { background-color: #f3f4f6; font-weight: bold; }

        /* ── Summary ────────────────────────────────────────────────────── */

        .toc { page-break-before: always; }

        .toc-heading {
            font-size: 20pt;
            margin: 0 0 10pt;
            padding-bottom: 6pt;
            border-bottom: 0.6pt solid #d1d5db;
        }

        .toc-table { width: 100%; border-collapse: collapse; table-layout: fixed; }

        .toc-table td { border: none; padding: 2pt 0; vertical-align: bottom; }

        .toc-page { width: 14mm; text-align: right; color: #6b7280; }
    </style>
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
