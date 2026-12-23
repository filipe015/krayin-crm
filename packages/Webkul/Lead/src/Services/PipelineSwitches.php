<?php

namespace Webkul\Lead\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Per-pipeline switches of what the CRM does on its own (today: the "new message" notice to the
 * team). Each switch has a default by pipeline type, so nothing needs configuring for the usual
 * case: on for commercial pipelines, off for post-sale and other. Saving the pipeline form stores
 * the choice in core_config ("pipeline.{id}.{switch}"), which then wins over the default.
 */
class PipelineSwitches
{
    public const NOTIFY_NEW_MESSAGES = 'notify_new_messages';

    public const SWITCHES = [self::NOTIFY_NEW_MESSAGES];

    public static function defaultFor(string $switch, ?string $type): bool
    {
        return ($type ?? 'commercial') === 'commercial';
    }

    /**
     * The switch for a pipeline. An unknown pipeline counts as commercial; it never throws.
     */
    public static function get(int $pipelineId, string $switch): bool
    {
        try {
            $saved = DB::table('core_config')->where('code', self::code($pipelineId, $switch))->value('value');

            if ($saved !== null) {
                return $saved === '1';
            }

            return self::defaultFor($switch, DB::table('lead_pipelines')->where('id', $pipelineId)->value('type'));
        } catch (\Throwable $exception) {
            Log::warning('Pipeline switch could not be read.', ['pipeline_id' => $pipelineId, 'switch' => $switch, 'error' => $exception->getMessage()]);

            return true;
        }
    }

    public static function set(int $pipelineId, string $switch, bool $on): void
    {
        DB::table('core_config')->updateOrInsert(
            ['code' => self::code($pipelineId, $switch)],
            ['value' => $on ? '1' : '0', 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public static function forget(int $pipelineId): void
    {
        DB::table('core_config')->where('code', 'like', 'pipeline.'.$pipelineId.'.%')->delete();
    }

    private static function code(int $pipelineId, string $switch): string
    {
        return 'pipeline.'.$pipelineId.'.'.$switch;
    }
}
