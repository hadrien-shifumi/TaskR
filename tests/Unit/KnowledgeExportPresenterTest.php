<?php

namespace Tests\Unit;

use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use App\Presenters\Knowledge\KnowledgeExportPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The list item contract of the knowledge exports, consumed by the
 * exports panel: raw status values (the frontend translates), ISO 8601
 * request dates, nullable metrics, a download link only for a ready
 * export, and a collection ordered from the most recent.
 */
class KnowledgeExportPresenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_item_shape_matches_the_ui_contract(): void
    {
        $export = KnowledgeExport::factory()->ready()->create([
            'page_ids' => ['01HPAGE1', '01HPAGE2'],
            'sections_total' => 2,
            'sections_done' => 2,
            'page_count' => 7,
            'file_size' => 4096,
        ]);
        $export->created_at = Carbon::parse('2026-03-05 14:30:00');
        $export->save();

        $item = KnowledgeExportPresenter::item($export);

        $this->assertSame([
            'id' => $export->id,
            'status' => 'ready',
            'sectionsDone' => 2,
            'sectionsTotal' => 2,
            'pageCount' => 7,
            'fileSize' => 4096,
            'requestedAt' => $export->created_at->toISOString(),
            'downloadUrl' => route('knowledge.export.download', ['export' => $export->id]),
            'error' => null,
        ], $item);
    }

    public function test_the_download_url_stays_hidden_until_the_export_is_ready(): void
    {
        $pending = KnowledgeExport::factory()->create([
            'page_ids' => ['01HPAGE1'],
            'sections_total' => 1,
        ]);

        $item = KnowledgeExportPresenter::item($pending);

        $this->assertSame('pending', $item['status']);
        $this->assertNull($item['downloadUrl']);
        $this->assertNull($item['error']);
        $this->assertNull($item['pageCount']);
        $this->assertNull($item['fileSize']);
        $this->assertSame(0, $item['sectionsDone']);

        $failed = KnowledgeExport::factory()->failed('Section 2 : boom.')->create([
            'sections_total' => 2,
        ]);

        $item = KnowledgeExportPresenter::item($failed);

        $this->assertSame(KnowledgeExportStatus::Failed->value, $item['status']);
        $this->assertNull($item['downloadUrl']);
        $this->assertSame('Section 2 : boom.', $item['error']);
    }

    public function test_the_collection_is_sorted_from_the_most_recent_export(): void
    {
        $oldest = KnowledgeExport::factory()->create();
        $newest = KnowledgeExport::factory()->create();
        $middle = KnowledgeExport::factory()->create();

        $oldest->created_at = Carbon::parse('2026-03-01 09:00:00');
        $oldest->save();
        $newest->created_at = Carbon::parse('2026-03-03 09:00:00');
        $newest->save();
        $middle->created_at = Carbon::parse('2026-03-02 09:00:00');
        $middle->save();

        $items = KnowledgeExportPresenter::collection(
            KnowledgeExport::withoutWorkspaceScope()->whereKey([$oldest->id, $newest->id, $middle->id])->get()
        );

        $this->assertSame([$newest->id, $middle->id, $oldest->id], array_column($items, 'id'));
    }
}
