<?php

namespace App\Presenters\Knowledge;

use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use Illuminate\Database\Eloquent\Collection;

class KnowledgeExportPresenter
{
    /**
     * Row of the exports panel. The status stays a raw enum value — the
     * frontend translates it — and the download link only appears once
     * the file is actually stored.
     *
     * @return array{id: string, status: string, sectionsDone: int, sectionsTotal: int, pageCount: int|null, fileSize: int|null, requestedAt: string|null, downloadUrl: string|null, error: string|null}
     */
    public static function item(KnowledgeExport $export): array
    {
        return [
            'id' => $export->id,
            'status' => $export->status->value,
            'sectionsDone' => $export->sections_done,
            'sectionsTotal' => $export->sections_total,
            'pageCount' => $export->page_count,
            'fileSize' => $export->file_size,
            'requestedAt' => $export->created_at?->toISOString(),
            'downloadUrl' => $export->status === KnowledgeExportStatus::Ready
                ? route('knowledge.export.download', ['export' => $export->id])
                : null,
            'error' => $export->error,
        ];
    }

    /**
     * The whole panel list, from the most recent request first.
     *
     * @param  Collection<int, KnowledgeExport>  $exports
     * @return list<array<string, mixed>>
     */
    public static function collection(Collection $exports): array
    {
        return $exports
            ->sortByDesc('created_at')
            ->values()
            ->map(fn (KnowledgeExport $export): array => self::item($export))
            ->all();
    }
}
