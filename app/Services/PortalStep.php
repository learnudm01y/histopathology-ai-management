<?php

namespace App\Services;

use App\Models\V2Diagnosis;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Portal run timings: one row per run and step. A step that runs again
 * (every image read, a second model pass) adds its time to the same row and
 * counts the run, so a slide never writes a row per image.
 */
final class PortalStep
{
    public static function measure(?V2Diagnosis $run, string $step, callable $operation): mixed
    {
        if (!$run || $run->origin !== 'portal') return $operation();
        $id = self::start($run,$step);
        $clock=hrtime(true);
        $ok=false;
        try {
            $value=$operation();
            $ok=!(is_array($value) && (($value['is_error']??false) || ($value['ok']??true)===false));
            return $value;
        } finally {
            self::finish($id,$clock,$ok);
        }
    }

    public static function start(V2Diagnosis $run,string $step): ?int
    {
        if ($run->origin !== 'portal') return null;
        try {
            DB::table('portal_step_timings')->insertOrIgnore(['diagnosis_id'=>$run->id,'step'=>$step,'started_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
                'state'=>'running','calls'=>0,'open_calls'=>0]);
            $id = DB::table('portal_step_timings')->where('diagnosis_id',$run->id)->where('step',$step)->value('id');
            DB::table('portal_step_timings')->where('id',$id)->update([
                'state'=>DB::raw("CASE WHEN state = 'failed' THEN 'failed' ELSE 'running' END"),
                'calls'=>DB::raw('calls + 1'),'open_calls'=>DB::raw('open_calls + 1')]);
            return $id;
        } catch (Throwable) {
            Log::warning('portal.timing_unavailable',['step'=>$step]);
            return null;
        }
    }

    public static function finish(?int $id,int $clock,bool $ok): void
    {
        if (!$id) return;
        $ms = (int) round((hrtime(true)-$clock)/1000000);
        try {
            // state is written before open_calls: MySQL applies SET left to right, others use the old values; both see the old count here.
            DB::table('portal_step_timings')->where('id',$id)->update([
                'state'=>DB::raw($ok ? "CASE WHEN state = 'failed' THEN 'failed' WHEN open_calls > 1 THEN 'running' ELSE 'completed' END" : "'failed'"),
                'open_calls'=>DB::raw('CASE WHEN open_calls > 0 THEN open_calls - 1 ELSE 0 END'),
                'finished_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
                'duration_ms'=>DB::raw('COALESCE(duration_ms, 0) + '.$ms)]);
        } catch (Throwable) {
            Log::warning('portal.timing_update_unavailable');
        }
    }
}
