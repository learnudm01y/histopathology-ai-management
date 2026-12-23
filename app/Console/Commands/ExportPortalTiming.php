<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Local CLI pipe only. No paths, prompts, file names, tool arguments or patient data. */
final class ExportPortalTiming extends Command
{
    protected $signature = 'portal:export-timing {--all}';

    public function handle(): int
    {
        $runs = DB::table('v2_diagnoses')->where('origin','portal')->whereNotNull('external_ref');
        if (!$this->option('all')) {
            $runs->where(fn($q)=>$q->where('updated_at','>=',now()->subHours(2))->orWhereNotIn('status',['failed','completed']));
        }
        foreach ($runs->select(['id','external_ref','status','events','created_at','received_at','started_at','processing_started_at','finished_at','result_available_at'])->lazyById(100) as $run) {
            $spans=DB::table('portal_step_timings')->where('diagnosis_id',$run->id)->orderBy('id')->get(['id','step','state','started_at','finished_at','duration_ms','calls']);
            $events=json_decode($run->events??'[]',true)?:[];
            $legacy=[];
            foreach ($events as $i=>$event) {
                $next=$events[$i+1]??null;
                $step=match($event['status']??''){
                    'waiting_quota'=>'quota_wait','waiting_slide'=>'slide_wait',
                    'tiling'=>'legacy_tiling','preparing'=>'legacy_prepare',
                    'analysing'=>'legacy_model','finalising'=>'legacy_finalize',default=>null,
                };
                if (!$step || !$next || ($spans->isNotEmpty() && str_starts_with($step,'legacy_'))) continue;
                $legacy[]=['id'=>$i,'step'=>$step,'started_at'=>$event['at']??null,'finished_at'=>$next['at']??null,
                    'state'=>($next['status']??'')==='failed'?'failed':'completed'];
            }
            $start=$run->processing_started_at??$run->started_at;
            $legacy[]=['id'=>'q','step'=>'engine_queue','started_at'=>$run->received_at??$run->created_at,'finished_at'=>$start,'state'=>'completed'];
            $legacy[]=['id'=>'total','step'=>'engine_total','started_at'=>$start,'finished_at'=>$run->result_available_at??$run->finished_at,
                'state'=>$run->status==='failed'?'failed':'completed'];
            foreach($spans as $span) {
                if($span->state==='running' && in_array($run->status,['failed','completed'],true)){
                    $span->state='interrupted';
                }
            }
            $this->line(json_encode(['ref'=>$run->external_ref,'run'=>$run->id,'engine'=>$spans,'history'=>$legacy],JSON_THROW_ON_ERROR));
        }
        return self::SUCCESS;
    }
}
