<?php

namespace App\Modules\Commercial\Metering;

/** Metering points → action types (docs/commercial/DISCOVERY.md §2.2). */
final class ActionCatalog
{
    public const MAP = [
        'review' => 'application_review',            // M1–M4 (one event per review run; chunk/repair/failed calls are cost components)
        'document_extraction' => 'document_analysis', // M5
        'document_check' => 'document_analysis',     // AI check of one required document (is it what it says?)
        'ocr' => 'ocr_page',                          // M6
        'provider_probe' => 'provider_probe',         // M7 (system)
        'amari_chat' => 'knowledge_task',             // M8/M9 (system, Q-AMARI)
        'google_form_types' => 'import_mapping',      // M10 (Q-IMPORTAI: metered, non-billable)
        'import_ai_fix' => 'import_mapping',          // M11
    ];

    public static function actionFor(string $operation): string
    {
        return self::MAP[$operation] ?? 'knowledge_task';
    }
}
