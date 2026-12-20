<?php

namespace App\Enums;

/**
 * Lifecycle of a knowledge base PDF export (knowledge_exports.status,
 * string(32)). A request starts Pending, turns Rendering while the queued
 * jobs work through the sections, then lands Ready with its stored file —
 * or Failed with the last error message kept for the requester.
 */
enum KnowledgeExportStatus: string
{
    case Pending = 'pending';
    case Rendering = 'rendering';
    case Ready = 'ready';
    case Failed = 'failed';
}
