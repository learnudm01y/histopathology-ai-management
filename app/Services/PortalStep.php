<?php

namespace App\Services;

use App\Models\V2Diagnosis;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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
            return DB::table('portal_step_timings')->insertGetId(['diagnosis_id'=>$run->id,'step'=>$step,
                'started_at'=>now('UTC')->format('Y-m-d H:i:s.u'),'state'=>'running']);
        } catch (Throwable) {
            Log::warning('portal.timing_unavailable',['step'=>$step]);
            return null;
        }
    }

    public static function finish(?int $id,int $clock,bool $ok): void
    {
        if (!$id) return;
        try {
            DB::table('portal_step_timings')->where('id',$id)->update([
                'finished_at'=>now('UTC')->format('Y-m-d H:i:s.u'),'duration_ms'=>(int)round((hrtime(true)-$clock)/1000000),
                'state'=>$ok?'completed':'failed']);
        } catch (Throwable) {
            Log::warning('portal.timing_update_unavailable');
        }
    }
}
