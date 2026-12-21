@extends('admin.layouts.app')

@section('title', $dx['title'] . ' #' . $run->id)

@push('styles')
{{-- In <head>: full page detaches the page body, and styles kept there would go with it. --}}
<style>
  .v2-card{background:#fff;border:1px solid #e3e0ea;border-radius:8px;padding:1rem 1.2rem;margin-bottom:1rem}
  .v2-card h3{margin:0 0 .75rem;font-size:1rem;font-weight:600}
  .v2-top{display:grid;gap:1rem}
  @media(min-width:1100px){.v2-top{grid-template-columns:minmax(0,1fr) 24rem}}
  .v2-summary{white-space:pre-line;font-size:.95rem;line-height:1.6;background:#f5f3fa;border-radius:6px;padding:.8rem 1rem}
  .v2-dx{font-size:1.35rem;font-weight:700;margin:.1rem 0 .5rem}
  .v2-kv{display:flex;justify-content:space-between;padding:.28rem 0;font-size:.86rem;border-bottom:1px solid #f3f1f7}
  .v2-kv:last-child{border-bottom:0}
  .v2-kv b{font-variant-numeric:tabular-nums;text-align:right}
  .v2-ev{font-size:.82rem;color:#57516a;border-left:2px solid #e3e0ea;padding:.15rem 0 .15rem .6rem;margin-bottom:.2rem}
  .v2-ev time{color:#9a93ad;margin-right:.4rem}
  .v2-err{background:#fbe9f0;border:1px solid #f0c2d3;border-radius:6px;padding:.7rem .9rem;font-size:.87rem;margin-bottom:.8rem;white-space:pre-wrap}
  .v2-warn{background:#faf0da;border:1px solid #e8d19a;border-radius:6px;padding:.6rem .85rem;font-size:.85rem;margin-top:.7rem}
  .vw-wrap{display:grid;gap:0;grid-template-columns:minmax(0,1fr)}
  @media(min-width:1100px){.vw-wrap{grid-template-columns:minmax(0,1fr) 20rem}}
  .vw-bar{display:flex;gap:.9rem;align-items:center;flex-wrap:wrap;padding:.6rem .8rem;
          background:#faf9fc;border:1px solid #e6e2ef;border-radius:8px 8px 0 0}
  .vw-bar label{margin:0;font-size:.86rem;display:flex;align-items:center;gap:.35rem;font-weight:500}
  #osd{height:calc(100vh - 260px);min-height:30rem;background:#111;border:1px solid #e6e2ef;border-top:0;position:relative}
  .vw-side{border:1px solid #e6e2ef;border-left:0;height:calc(100vh - 260px + 2.9rem);min-height:32.9rem;overflow:auto;background:#fff}
  @media(max-width:1099px){.vw-side{border-left:1px solid #e6e2ef;height:auto;max-height:24rem}}
  .vw-side h4{font-size:.8rem;text-transform:uppercase;letter-spacing:.04em;color:#8a83a0;margin:.8rem .8rem .4rem}
  .vw-item{padding:.45rem .8rem;border-top:1px solid #f3f1f7;cursor:pointer;font-size:.84rem}
  .vw-item:hover,.vw-item.on{background:#f3f1fb}
  .vw-item small{color:#8a83a0;display:block}
  .vw-chip{width:12px;height:12px;border-radius:3px;display:inline-block;vertical-align:-1px;margin-right:.3rem}
  .vw-tip{position:absolute;pointer-events:none;background:rgba(20,16,32,.92);color:#fff;font-size:.8rem;
          padding:.35rem .55rem;border-radius:5px;max-width:18rem;z-index:10;display:none}
  .vw-legend{display:flex;align-items:center;gap:.4rem;font-size:.8rem;color:#57516a}
  .v2-sheets{display:grid;grid-template-columns:repeat(auto-fill,minmax(11rem,1fr));gap:.6rem}
  .v2-sheets img{width:100%;border-radius:4px;border:1px solid #e3e0ea}
  /* Zoomed out, thousands of nest borders would merge into one solid mass:
     below ~1 screen px per 30 um the mask is shown as a light fill only. */
  #osd svg g.lowzoom path{stroke-opacity:0;fill-opacity:.28}
  .vw-bar.vw-bar-fp{margin:10px;border-radius:8px;background:rgba(250,249,252,.94);
                     box-shadow:0 2px 10px rgba(0,0,0,.25);width:max-content;max-width:calc(100vw - 190px)}
  .vw-status{position:absolute;z-index:11;left:50%;top:14px;transform:translateX(-50%);padding:.45rem .9rem;
             border-radius:6px;background:rgba(20,16,32,.88);color:#fff;font-size:.85rem;pointer-events:auto}
  .vw-status.err{background:#b03d64;cursor:pointer}
  .v2-vs{border-radius:6px;padding:.5rem .8rem;margin:0 0 .7rem;font-size:.9rem;border:1px solid}
  .v2-vs.correct{background:#e4f1ec;border-color:#b9ddd0;color:#1f5446}
  .v2-vs.partial{background:#faf0da;border-color:#e8d19a;color:#6b4e0e}
  .v2-vs.wrong{background:#fbe9f0;border-color:#f0c2d3;color:#8c2a4d}
  .v2-vs.review{background:#eceaf4;border-color:#d6d2e6;color:#3f3a56}
  .v2-vs.completed{background:#e1effa;border-color:#b8d6ee;color:#1d5a86}
  .v2-confirm{margin-top:.6rem;padding:.7rem .8rem;border:1px dashed #c9c3d8;border-radius:10px;font-size:.9rem}
  .v2-confirm select,.v2-confirm input{font-size:.85rem;padding:.25rem .4rem;border:1px solid #d6d2e6;border-radius:6px}
  .v2-confirm .row2{display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;margin-top:.4rem}
  .v2-vs.none{background:#f5f3fa;border-color:#e3e0ea;color:#6b6480}
  .v2-code{display:inline-block;background:#4b3a94;color:#fff;border-radius:6px;padding:.05rem .55rem;margin-right:.35rem;letter-spacing:.03em}
  .v2-wr{margin-top:.9rem}
  .v2-wr h4{font-size:.9rem;font-weight:600;margin:0 0 .45rem;color:#2c2540}
  .v2-wr h4 span{font-weight:400;color:#8a83a0}
  .v2-wr table{width:100%;border-collapse:collapse;font-size:.84rem}
  .v2-wr th{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:#8a83a0;font-weight:600;text-align:left;padding:.3rem .4rem;border-bottom:1px solid #ebe8f1}
  .v2-wr td{padding:.4rem;border-bottom:1px solid #f3f1f7;vertical-align:top}
  .v2-wr td b{font-weight:600}
  .v2-wr q{display:block;font-size:.76rem;color:#7a7390;margin-top:.15rem;quotes:"“" "”";line-height:1.35}
  .v2-wr td small{display:block;font-size:.74rem;color:#8a83a0;margin-top:.15rem}
  .v2-wr-f{white-space:nowrap;color:#57516a}
  .v2-wr-r{display:inline-block;white-space:nowrap;border-radius:99px;padding:.08rem .55rem;font-size:.76rem;font-weight:600;border:1px solid}
  .v2-wr-r.agree{background:#e4f1ec;border-color:#b9ddd0;color:#1f5446}
  .v2-wr-r.near{background:#eef4e6;border-color:#cfe0b8;color:#41602a}
  .v2-wr-r.off_by_one{background:#faf0da;border-color:#e8d19a;color:#6b4e0e}
  .v2-wr-r.disagree{background:#fbe9f0;border-color:#f0c2d3;color:#8c2a4d}
  .v2-wr-r.not_stated,.v2-wr-r.not_seen{background:#f5f3fa;border-color:#e3e0ea;color:#6b6480}
  .v2-wr p{font-size:.76rem;color:#8a83a0;margin:.45rem 0 0}
  .v2-wait{color:#6b6480;font-size:.9rem;line-height:1.55}
  .v2-wait b{color:#2c2540}
</style>
@endpush

@section('content')

{{-- Parts marked data-swap are replaced from a fresh copy of this page when
     the run ends, so the result appears in place, without a reload. --}}
<div id="v2Head" data-swap style="display:flex;justify-content:space-between;align-items:baseline;flex-wrap:wrap;gap:.6rem;margin-bottom:.8rem">
  <h2 style="margin:0">{{ $dx['title'] }} #{{ $run->id }} ·
    <span style="font-weight:400">{{ $run->sample?->entity_submitter_id ?: ($run->sample?->file_name ?: 'slide') }}</span></h2>
  <div style="display:flex;gap:.5rem">
    @unless($run->isRunning())
    <form method="POST" action="{{ route($dx['route'] . '.rerun', $run) }}">@csrf
      <button class="btn btn-sm btn-outline-secondary">Re-run with the same inputs</button></form>
    @endunless
    <a href="{{ route($dx['route']) }}" class="btn btn-sm btn-outline-secondary">← all runs</a>
  </div>
</div>

@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif

{{-- The workflow: drawn by V2Flow.full from $progress, and kept live while the run goes. --}}
<div class="wf" id="wf" aria-live="polite"></div>

<div class="v2-top">
  <div class="v2-card" id="v2Reading" data-swap>
    @if($run->status === 'completed')
      <h3>AI reading</h3>
      @php
        $code = $run->diagnosis_code;
        $name = $code ? trim(preg_replace('/^' . preg_quote($code, '/') . '\s*[—:-]\s*/u', '', (string) $run->diagnosis)) : $run->diagnosis;
      @endphp
      <div class="v2-dx">@if($code)<span class="v2-code">{{ $code }}</span> @endif{{ $name }}
        <span style="font-weight:400;font-size:1rem;color:#6b6480">· confidence {{ round(($run->confidence ?? 0) * 100) }}%</span></div>
      @php $v = $run->verdict(); @endphp
      <div class="v2-vs {{ $v['result'] ?? 'none' }}">
        @if($v)
          <b>{{ ['correct' => '✓ Correct', 'partial' => '≈ Partially correct', 'completed' => '✔ Completed by a test', 'wrong' => '✗ Wrong', 'review' => '⚑ Label under review'][$v['result']] }}</b>
          against the recorded diagnosis <b>{{ $v['truth'] }}</b> — {{ $v['reason'] }}.
        @else
          No recorded diagnosis for this slide in the archive, so the answer cannot be checked against one.
        @endif
      </div>
      @if(($tc = $run->type_check) && isset($tc['votes']))
        {{-- Independent readings of the type from 20x and 40x places (V2DiagnoseRunner::typeCheck). --}}
        @php $ts = $tc['status'] ?? ''; @endphp
        <div class="v2-vs {{ $ts === 'confirmed' ? 'correct' : 'partial' }}" style="margin-top:.4rem">
          @if($ts === 'confirmed')
            <b>✓ Type confirmed</b> — {{ count($tc['readers']) }} independent readings of {{ $tc['places'] }} places of the
            invasive tumour (each at 20× and 40×), none shown this answer or another reading: <b>{{ \App\Services\V2DiagnoseRunner::typeVotesText($tc) }}</b>.
          @elseif(in_array($ts, ['disputed', 'undetermined'], true))
            <b>⚠ Type not confirmed</b> — {{ count($tc['readers']) }} independent readings of {{ $tc['places'] }} places gave
            <b>{{ \App\Services\V2DiagnoseRunner::typeVotesText($tc) }}</b>; this reading gave {{ $tc['first'] }}.
            E-cadherin is needed to settle ductal versus lobular.
          @else
            Type check not run: {{ $tc['reason'] ?? 'unknown' }}.
          @endif
          @foreach($tc['readers'] ?? [] as $r)
            <div style="font-size:.85rem;color:#6b6480;margin-top:.2rem">Reading {{ $loop->iteration }}
              ({{ $r['places'] }} places): <b>{{ $r['type'] ?? $r['status'] }}</b> — {{ $r['reason'] ?? '' }}</div>
          @endforeach
        </div>
      @elseif($tc)
        {{-- A second, independent reading of the type from 40x crops (V2DiagnoseRunner::typeCheck). --}}
        @php $ts = \App\Services\V2DiagnoseRunner::typeOutcome($tc); @endphp
        <div class="v2-vs {{ $ts === 'confirmed' ? 'correct' : 'partial' }}" style="margin-top:.4rem">
          @switch($ts ?? '')
            @case('confirmed')
              <b>✓ Type confirmed</b> — a second, independent reading of {{ $tc['crops'] }} 40× crops of the invasive tumour,
              which was not shown this answer, also gave <b>{{ $tc['second'] }}</b>@isset($tc['confidence']) ({{ round($tc['confidence'] * 100) }}%)@endisset.
              @break
            @case('disputed')
              <b>⚠ Type not confirmed</b> — a second, independent reading of {{ $tc['crops'] }} 40× crops gave
              <b>{{ $tc['second'] }}</b>@isset($tc['confidence']) ({{ round($tc['confidence'] * 100) }}%)@endisset, not {{ $tc['first'] }}.
              E-cadherin is needed to settle ductal versus lobular.
              @break
            @case('low_confidence')
              <b>⚠ Type not confirmed</b> — a second, independent reading of {{ $tc['crops'] }} 40× crops also gave
              <b>{{ $tc['second'] }}</b>, but only at {{ round(($tc['confidence'] ?? 0) * 100) }}%: too unsure to confirm.
              E-cadherin is needed to settle ductal versus lobular.
              @break
            @case('undetermined')
              <b>⚠ Type not confirmed</b> — a second, independent reading of {{ $tc['crops'] }} 40× crops could not decide
              between ductal and lobular. E-cadherin is needed.
              @break
            @default
              Type check not run: {{ $tc['reason'] ?? 'unknown' }}.
          @endswitch
          @if(! empty($tc['reason']) && in_array($ts, ['confirmed', 'disputed', 'undetermined', 'low_confidence'], true))
            <div style="font-size:.85rem;color:#6b6480;margin-top:.2rem">Second reading: {{ $tc['reason'] }}</div>
          @endif
        </div>
      @endif
      @if(($bc = $run->benign_check) && is_array($bc))
        {{-- Independent readings of a benign answer from the most cellular places (V2DiagnoseRunner::benignCheck). --}}
        @php $bs = $bc['status'] ?? ''; @endphp
        <div class="v2-vs {{ $bs === 'confirmed' ? 'correct' : 'partial' }}" style="margin-top:.4rem">
          @if($bs === 'confirmed')
            <b>✓ Benign confirmed</b> — {{ count($bc['readers'] ?? []) }} independent readings of {{ $bc['places'] ?? '?' }} of the most
            cellular places (each at 20× and 40×), none shown this answer: <b>{{ \App\Services\V2DiagnoseRunner::benignVotesText($bc) }}</b>.
          @elseif(in_array($bs, ['disputed', 'undetermined'], true))
            <b>⚠ Benign not confirmed</b> — {{ count($bc['readers'] ?? []) }} independent readings of {{ $bc['places'] ?? '?' }} of the most
            cellular places gave <b>{{ \App\Services\V2DiagnoseRunner::benignVotesText($bc) }}</b>; this reading gave {{ $bc['first'] ?? '?' }}.
            A myoepithelial stain (p63, SMMHC or calponin) with CK5/6 is needed before it is called benign.
          @else
            Benign check not run: {{ $bc['reason'] ?? 'unknown' }}.
          @endif
          @foreach($bc['readers'] ?? [] as $r)
            <div style="font-size:.85rem;color:#6b6480;margin-top:.2rem">Reading {{ $loop->iteration }}
              ({{ $r['places'] }} places): <b>{{ $r['verdict'] ?? $r['status'] }}</b> — {{ $r['reason'] ?? '' }}</div>
          @endforeach
        </div>
      @endif
      @if(! empty($run->stain_note))
        {{-- A fixed rule, no reading (V2DiagnoseRunner::stainNote). --}}
        <div class="v2-vs partial" style="margin-top:.4rem">
          <b>⚑ Myoepithelial stain needed</b> — a papillary lesion is called benign only after a myoepithelial stain
          ({{ $run->stain_note['stains'] ?? 'p63 or SMMHC, with CK5/6' }}). Added by rule to every papillary answer of this organ, not by the reading.
        </div>
      @endif
      @if($run->status === 'completed' && $run->diagnosis_code)
        @php
          $fd = $run->finalDiagnosis();
          $tsOpen = \App\Services\V2DiagnoseRunner::typeOutcome($run->type_check);
          $isBreastType = in_array(strtoupper($run->diagnosis_code), ['IDC', 'ILC', 'MIXED'], true);
          // Open: the AI named a test to settle it — a type it did not confirm, a suspicion, a related type.
          $open = ($v['result'] ?? null) === 'partial'
              || in_array($tsOpen, ['disputed', 'undetermined', 'low_confidence'], true)
              || \App\Services\V2DiagnoseRunner::benignOpen($run->benign_check)
              || ! empty($run->stain_note)
              || in_array(strtoupper($run->diagnosis_code), ['SUSP', 'NONDX'], true);
          $defaultTest = $isBreastType ? 'e_cadherin' : 'other';
        @endphp
        @if($fd)
          {{-- The final diagnosis a confirmatory test gave; the AI's answer above stays as it was. --}}
          <div class="v2-vs completed" style="margin-top:.4rem">
            <b>Final diagnosis: {{ $fd['code'] }}</b> — from {{ $fd['basis'] }}, entered by {{ $fd['by'] ?? 'unknown' }} on {{ $fd['at'] }}.
            @if($fd['note'])<div style="font-size:.85rem;margin-top:.2rem">{{ $fd['note'] }}</div>@endif
            <form method="POST" action="{{ route($dx['route'] . '.unconfirm', $run) }}" style="display:inline"
                  onsubmit="return confirm('Remove this confirmatory test?')">
              @csrf @method('DELETE')
              <button type="submit" class="btn btn-link btn-sm p-0">remove</button>
            </form>
          </div>
        @elseif($open)
          <form method="POST" action="{{ route($dx['route'] . '.confirm', $run) }}" class="v2-confirm">
            @csrf
            <b>Settle this case with its confirmatory test.</b>
            The AI left the final answer open. Enter the test's result and the case gets its final diagnosis;
            the AI's own answer stays as it was.
            <div class="row2">
              <select name="test" onchange="this.form.querySelector('.ec').style.display = this.value === 'e_cadherin' ? '' : 'none';
                                            this.form.querySelector('.ot').style.display = this.value === 'other' ? '' : 'none';">
                @foreach(\App\Models\V2Diagnosis::CONFIRM_TESTS as $k => $label)
                  <option value="{{ $k }}" @selected($k === $defaultTest)>{{ $label }}</option>
                @endforeach
              </select>
              <span class="ec" @if($defaultTest !== 'e_cadherin') style="display:none" @endif>
                <select name="result">
                  <option value="">E-cadherin result…</option>
                  <option value="positive">positive — membranous (ductal → IDC)</option>
                  <option value="negative">negative — lost (lobular → ILC)</option>
                  <option value="aberrant">aberrant — cytoplasmic or fragmented (lobular → ILC)</option>
                </select>
              </span>
              <span class="ot" @if($defaultTest !== 'other') style="display:none" @endif>
                <input name="test_name" placeholder="test, e.g. IDH1/2 + TERT" size="22">
                <input name="final_code" placeholder="final code, e.g. GBM" size="12">
              </span>
              <input name="note" placeholder="note (optional)" size="26">
              <button type="submit" class="btn btn-primary btn-sm">Record</button>
            </div>
          </form>
        @endif
      @endif
      <div class="v2-summary">{{ $run->summary }}</div>
      @if($written)
        {{-- Field by field against the pathologist's written report (V2WrittenCheck). --}}
        <div class="v2-wr">
          <h4>Against the written pathology report <span>· case {{ $written['patient'] }}</span></h4>
          <table>
            <thead><tr><th>Field</th><th>Report</th><th>Written by the AI</th><th></th></tr></thead>
            <tbody>
            @foreach($written['checks'] as $c)
              <tr>
                <td class="v2-wr-f">{{ $c['label'] }}</td>
                <td><b>{{ $c['report'] ?? '—' }}</b>@if($c['report_text'])<q>{{ $c['report_text'] }}</q>@endif</td>
                <td><b>{{ $c['written'] ?? '—' }}</b>@if($c['written_text'])<q>{{ $c['written_text'] }}</q>@endif</td>
                <td><span class="v2-wr-r {{ $c['result'] }}" title="{{ $c['note'] }}">{{ \App\Services\V2WrittenCheck::RESULTS[$c['result']] }}</span>
                  @if($c['note'])<small>{{ $c['note'] }}</small>@endif</td>
              </tr>
            @endforeach
            </tbody>
          </table>
          <p>The report describes the whole case; this run read one slide. A feature the report found that the slide
            does not show is “not on this slide”, not an error. Report fields are read from the TCGA pathology report and the GDC record.</p>
        </div>
      @endif
      @if(!empty($run->warnings))
        <div class="v2-warn">@foreach($run->warnings as $w)<div>{{ $w }}</div>@endforeach</div>
      @endif
      <p style="font-size:.8rem;color:#8a83a0;margin:.7rem 0 0">
        An automated first-pass reading by an AI model, for research. Not a diagnosis; a pathologist decides.</p>
    @elseif($run->status === 'failed')
      <h3>The run failed</h3>
      <div class="v2-err">{{ \App\Models\V2Diagnosis::publicMessage($run->error) }}</div>
      <p style="font-size:.84rem;color:#6b6480;margin:0">The workflow above shows the step where it stopped.
        “Re-run with the same inputs” starts it again under the same number.</p>
    @else
      <h3>AI reading</h3>
      <div class="v2-wait">
        <b>The reading appears here as soon as the last step of the workflow finishes</b> — no need to reload the page.
        The diagnosis, its confidence, the check against the recorded diagnosis and the regions on the slide below
        all arrive together.
      </div>
    @endif
  </div>

  <div class="v2-card" id="v2Record" data-swap>
    <h3>Run record</h3>
    <div class="v2-kv"><span>Context</span><b>{{ $run->organ }}{{ $run->stain ? ' · '.$run->stain : '' }}</b></div>
    <div class="v2-kv"><span>Patient</span><b>{{ collect([$run->age !== null ? $run->age.' y' : null, $run->sex, $run->race])->filter()->implode(' · ') ?: '—' }}</b></div>
    <div class="v2-kv"><span>Tiles</span><b>{{ $run->patches ?? '—' }}{{ $run->patch_size ? ' × '.$run->patch_size.' px @ '.$run->target_mpp.' µm/px' : '' }}</b></div>
    @php $cov = $final['coverage'] ?? null; @endphp
    <div class="v2-kv" title="Share of the slide's tissue that was tiled and read. Before full-slide tiling, large slides were read only in part.">
      <span>Tissue read</span>
      <b style="{{ isset($cov['tissue_read']) && $cov['tissue_read'] < 0.99 ? 'color:#b03d64' : '' }}">
        {{ isset($cov['tissue_read']) ? round($cov['tissue_read'] * 100, 1).'% of the slide' : 'not measured (older run)' }}
        @if($cov && isset($cov['tumour_tiles'])) · {{ $cov['tumour_tiles'] }} tumour tiles @endif
      </b></div>
    <div class="v2-kv"><span>Slide</span><b>{{ $run->slide_width ? number_format($run->slide_width).' × '.number_format($run->slide_height) : '—' }}</b></div>
    @php
      $u = $run->usage ?? [];
      $tok = fn ($n) => $n >= 1e6 ? round($n / 1e6, 1).'M' : ($n >= 1e3 ? round($n / 1e3).'k' : (string) $n);
      $read = ($u['input_tokens'] ?? 0) + ($u['cache_read_input_tokens'] ?? 0) + ($u['cache_creation_input_tokens'] ?? 0);
    @endphp
    <div class="v2-kv"><span>Turns · time</span><b>{{ $run->num_turns ?? '—' }} · {{ $run->duration_ms ? round($run->duration_ms / 60000, 1).' min' : '—' }}</b></div>
    <div class="v2-kv" title="What the analysis consumed. Cached reads count for much less than fresh ones."><span>Tokens read · written</span>
      <b>{{ $u ? $tok($read).' ('.$tok($u['cache_read_input_tokens'] ?? 0).' cached) · '.$tok($u['output_tokens'] ?? 0) : '—' }}</b></div>
    <div class="v2-kv"><span>SAM masks</span><b>{{ $run->sam_refined ? 'refined by SAM' : 'prompts only' }}</b></div>
    <div class="v2-kv"><span>By · at</span><b>{{ $run->user?->name ?? '—' }} · {{ $run->created_at->format('Y-m-d H:i') }}</b></div>
    @if($run->run_dir)
    <div style="margin-top:.6rem;font-size:.82rem">Records:
      @foreach(['final' => 'result (slide coords)', 'result' => 'raw result', 'prompt' => 'instructions', 'tiling' => 'tiling', 'density' => 'density'] as $k => $lbl)
        <a href="{{ route($dx['route'] . '.download', [$run, $k]) }}">{{ $lbl }}</a>@if(!$loop->last) · @endif
      @endforeach
    </div>
    @endif
    <details style="margin-top:.6rem"><summary style="font-size:.84rem;cursor:pointer">Stage log</summary>
      <div id="evLog" style="margin-top:.4rem">
        @foreach($run->events ?? [] as $e)
          <div class="v2-ev"><time>{{ substr($e['at'], 11) }}</time>{{ \App\Models\V2Diagnosis::publicMessage($e['message']) }}</div>
        @endforeach
      </div>
    </details>
  </div>
</div>

@if($viewer)
<div class="vw-wrap">
  <div>
    <div class="vw-bar">
      <label>Heat
        <select id="heatWhich" class="form-control" style="height:2rem;width:12rem;padding:.1rem .4rem">
          <option value="model">Tumour heatmap</option>
          <option value="density">Measured nuclear density</option>
          <option value="off">Off</option>
        </select>
      </label>
      <label>Strength <input type="range" id="heatOpacity" min="0" max="100" value="60" style="width:6.5rem"></label>
      <label title="Hide heat cells whose value is below this level">Hide below
        <input type="range" id="heatFloor" min="0" max="80" value="10" style="width:6.5rem">
        <span id="heatFloorPct" style="width:2.4rem;font-variant-numeric:tabular-nums">10%</span></label>
      <label title="Precise tumour border, cut from the pixel-level mask"><input type="checkbox" id="lyMask" checked> Tumour mask</label>
      <label title="The model's own rough region borders"><input type="checkbox" id="lyPoly" checked> Outlines</label>
      <label title="SAM prompts: green inside, red outside"><input type="checkbox" id="lyPts" checked> SAM points</label>
      <label id="lySamLbl" title="SAM's own masks"><input type="checkbox" id="lySam" checked> SAM masks</label>
      <label title="Each region's bounding box (dashed yellow)"><input type="checkbox" id="lyBox"> ROI boxes</label>
      <label title="The tiles analysed (dotted, coloured by tumour score)"><input type="checkbox" id="lyTiles"> Tiles</label>
      <span class="vw-legend"><span class="vw-chip" style="background:linear-gradient(90deg,#3b4cc0,#22d0d0,#a3f24a,#f9a825,#c0392b);width:52px"></span>low → high</span>
    </div>
    <div id="vwHint" style="display:none;background:#faf0da;border:1px solid #e8d19a;border-top:0;padding:.45rem .8rem;font-size:.82rem;color:#5c4a14"></div>
    <div id="osd"><div class="vw-tip" id="tip"></div><div class="vw-status" id="vwStatus" style="display:none"></div></div>
  </div>
  <div class="vw-side" id="side">
    @if(!$final)<p style="padding:.8rem;color:#8a83a0;font-size:.85rem">Regions appear here when the run completes.</p>@endif
  </div>
</div>
<p style="font-size:.82rem;color:#6b6480;margin:.6rem 0 1rem;line-height:1.55">
  <strong>Reading the layers.</strong> The <em>tumour mask</em> is the precise border: cut by the platform from a pixel-level nuclear-density map inside each region marked as tumour, minus what was marked as not tumour (negative points, lymphoid and other regions). <em>Outlines</em> are the model's own rough region borders (green tumour, amber in-situ, red LVI,
  grey necrosis, blue lymphoid). <em>SAM points</em> are the prompts for SAM — green inside, red outside; <em>SAM masks</em> are SAM's own mask where SAM
  was run. The <em>measured density</em> is lymphocyte-suppressed nuclear density, not a tumour probability; the <em>tumour heatmap</em>
  is that density kept inside the tumour mask and damped elsewhere, or the model's own grid where it gave one.
  Click a region to go to it.
</p>
@else
<div class="v2-card" style="color:#6b6480">The live slide cannot be shown: the image is not readable on this server
  or the tile service could not be told about it.</div>
@endif

<div id="v2Tiles" data-swap="if-empty">
@if($run->run_dir && in_array($run->status, ['analysing','finalising','completed'], true))
@php
  // JPEG where the run has it: the PNGs of earlier runs were 6-7 MB each and
  // held up the viewer's own data on a slow link.
  $img = fn ($n) => is_file("{$run->run_dir}/{$n}.jpg") ? "{$n}.jpg" : (is_file("{$run->run_dir}/{$n}.png") ? "{$n}.png" : null);
  $coverageImg = $img('coverage'); $overviewImg = $img('overview');
@endphp
<details class="v2-card" id="tilesCard">
  <summary style="cursor:pointer;font-weight:600;font-size:1rem">
    Tiles analysed — coverage map, overview and {{ (int) ceil(($run->patches ?? 0) / 16) }} contact sheets</summary>
  @if($coverageImg)
  <p style="font-size:.82rem;color:#6b6480;margin:.6rem 0 .7rem">
    First image: the coverage map — tissue that was read in green, tissue left out in red, with the tile grid.</p>
  @endif
  {{-- Loaded only when opened, so they never compete with the viewer's data. --}}
  <div class="v2-sheets">
    @foreach(array_filter([$coverageImg, $overviewImg]) as $n)
    <a href="{{ route($dx['route'] . '.asset', [$run, $n]) }}" target="_blank">
      <img data-src="{{ route($dx['route'] . '.asset', [$run, $n]) }}" alt="{{ $n }}"></a>
    @endforeach
    @for($i = 1; $i <= (int) ceil(($run->patches ?? 0) / 16); $i++)
      @php $p = sprintf('sheets/sheet_%02d.jpg', $i); @endphp
      <a href="{{ route($dx['route'] . '.asset', [$run, $p]) }}" target="_blank">
        <img data-src="{{ route($dx['route'] . '.asset', [$run, $p]) }}" alt="sheet {{ $i }}"></a>
    @endfor
  </div>
</details>
@endif
</div>
<script>
// Contact sheets load only when the card is opened. Listened for on the
// document, so a card swapped in when the run ends works the same way.
document.addEventListener('toggle', function (e) {
  var card = e.target;
  if (card.id !== 'tilesCard' || !card.open) return;
  card.querySelectorAll('img[data-src]').forEach(function (i) { i.src = i.dataset.src; i.removeAttribute('data-src'); });
}, true);
</script>

@include('admin.v2-diagnose.partials.workflow')
<script>
(function () {
  var root = document.getElementById('wf');
  var P = @json($progress), msg = @json(\App\Models\V2Diagnosis::publicMessage($run->stage_message));
  var running = @json($run->isRunning());
  var statusUrl = @json(route($dx['route'] . '.status', $run));
  var timer = null, fails = 0, busy = false;

  V2Flow.full(root, P, msg);
  if (!running) return;
  V2Flow.liveState(root, true);

  function esc(t) { return V2Flow.esc(t); }

  function poll() {
    clearTimeout(timer);
    if (document.hidden || busy || !running) return;     // resumes when the tab is shown again
    busy = true;
    fetch(statusUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
      .then(function (s) {
        busy = false; fails = 0;
        P = s.progress; msg = s.stage_message;
        V2Flow.full(root, P, msg);
        V2Flow.liveState(root, true);
        var log = document.getElementById('evLog');
        if (log && s.events) log.innerHTML = s.events.map(function (e) {
          return '<div class="v2-ev"><time>' + esc(e.at.substr(11)) + '</time>' + esc(e.message) + '</div>';
        }).join('');
        if (s.status === 'completed' || s.status === 'failed') { running = false; finish(s.status); return; }
        timer = setTimeout(poll, 3000);
      })
      .catch(function () {
        // A dropped connection or an expired login: keep the page, say so, retry.
        busy = false; fails++;
        V2Flow.liveState(root, false);
        timer = setTimeout(poll, Math.min(30000, 3000 * Math.pow(2, fails)));
      });
  }

  // The run has ended: take the reading, the record and the tiles from a
  // fresh copy of this page and put them in place, then tell the viewer to
  // draw the result on the slide that is already open.
  function finish(status) {
    fetch(location.pathname, { headers: { 'Accept': 'text/html' }, credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        document.querySelectorAll('[data-swap]').forEach(function (cur) {
          var fresh = doc.getElementById(cur.id);
          if (!fresh) return;
          if (cur.getAttribute('data-swap') === 'if-empty' && cur.children.length) return;
          var next = document.importNode(fresh, true);
          // A section the reader had opened (the stage log) stays open.
          var was = cur.querySelectorAll('details'), now = next.querySelectorAll('details');
          for (var i = 0; i < was.length && i < now.length; i++) now[i].open = was[i].open;
          cur.replaceWith(next);
        });
        var viewerNow = !!document.getElementById('osd'), viewerThen = !!doc.getElementById('osd');
        if (!viewerNow && viewerThen) {
          offer('The slide viewer is ready for this result.', 'Open it');
        }
        document.dispatchEvent(new CustomEvent('v2:finished', { detail: { status: status } }));
      })
      .catch(function () { offer('The run has ended.', 'Show the result'); });
  }

  // Only if the result cannot be put in place: a link, never a forced reload.
  function offer(text, action) {
    var el = document.createElement('div');
    el.className = 'v2-warn';
    el.innerHTML = esc(text) + ' <a href="' + esc(location.pathname) + '">' + esc(action) + '</a>';
    root.appendChild(el);
  }

  document.addEventListener('visibilitychange', function () { if (!document.hidden && running) poll(); });
  timer = setTimeout(poll, 3000);
})();
</script>

@if($viewer)
<script src="https://cdnjs.cloudflare.com/ajax/libs/openseadragon/4.1.0/openseadragon.min.js"></script>
<script>
(function () {
  var viewer = OpenSeadragon({
    id: 'osd',
    prefixUrl: 'https://cdnjs.cloudflare.com/ajax/libs/openseadragon/4.1.0/images/',
    @if($tiles['direct'])
    // DeepZoom geometry of wsi_tile_server.py (512 px tiles, 1 px overlap,
    // levels up to the full slide), described here instead of by a .dzi file.
    tileSources: {
      width: {{ (int) $run->slide_width }}, height: {{ (int) $run->slide_height }},
      tileSize: 512, tileOverlap: 1, minLevel: 0,
      maxLevel: Math.ceil(Math.log2(Math.max({{ (int) $run->slide_width }}, {{ (int) $run->slide_height }}))),
      getTileUrl: function (level, x, y) {
        return @json($tiles['url']) + level + '/' + x + '/' + y + '?wsi_path=' + encodeURIComponent(@json($tiles['wsi']));
      },
    },
    @else
    tileSources: @json($tiles['url']),
    @endif
    showNavigator: true, navigatorPosition: 'BOTTOM_RIGHT',
    maxZoomPixelRatio: 2, animationTime: 0.4,
    // Over HTTP/2 the browser no longer caps requests per site, so the cap is
    // here: a slide read from Drive must not flood the tile service.
    imageLoaderLimit: 8,
    gestureSettingsMouse: { clickToZoom: false },
  });
  @if(app()->isLocal()) window.__v2viewer = viewer;   // local debugging and browser tests only
  @endif

  {{-- A running run gets the overlay code too: it draws the result on the
       slide already open when the run finishes, without a reload. --}}
  @if($final || $run->isRunning())
  var R = @json(route($dx['route'] . '.result', $run));
  var RH = @json(route($dx['route'] . '.heat', $run));
  var NS = 'http://www.w3.org/2000/svg';
  var COLORS = { tumour: '#18c964', in_situ: '#f5a524', lymphovascular_invasion: '#f31260',
                 necrosis: '#9aa0a6', lymphoid: '#3b82f6', normal: '#a78bfa', other: '#e5e7eb' };
  var data, W, svg, gAll, layers = {}, scaleNow = 0;
  var hits = { regions: [], mask: [] };

  var heat = null;          // byte grids per tile, arrive after the vectors

  // The state of the overlay, on the viewer itself: a result that is still on
  // its way, or that failed, must never look like a result with nothing in it.
  var status = document.getElementById('vwStatus');
  function say(text, isError) {
    status.style.display = text ? '' : 'none';
    status.textContent = text || '';
    status.classList.toggle('err', !!isError);
  }

  function getJson(url) {
    return fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      });
  }

  function load() {
    say('Loading the tumour mask and the regions…');
    getJson(R).then(function (d) {
      data = d; W = d.slide_width;
      var go = function () { build(); say(''); loadHeat(); };
      if (viewer.world.getItemCount()) go(); else viewer.addOnceHandler('open', go);
    }).catch(function (e) {
      say('The tumour mask and regions could not be loaded (' + e.message + '). Click to retry.', true);
      status.onclick = function () { status.onclick = null; load(); };
    });
  }

  function loadHeat() {
    getJson(RH).then(function (h) {
      heat = { grid: h.grid, model: decodeAll(h.model), density: decodeAll(h.density) };
      drawHeat();
    }).catch(function (e) {
      say('The heatmap could not be loaded (' + e.message + '); the mask and regions are shown.', true);
    });
  }

  function decodeAll(m) {
    var outp = {};
    Object.keys(m || {}).forEach(function (k) {
      var bin = atob(m[k]), a = new Uint8Array(bin.length);
      for (var i = 0; i < bin.length; i++) a[i] = bin.charCodeAt(i);
      outp[k] = a;
    });
    return outp;
  }
  if (@json((bool) $final)) load();
  else document.addEventListener('v2:finished', function (e) { if (e.detail.status === 'completed') load(); });

  // ── SVG overlay in level-0 pixels, re-transformed on every viewport change ──
  function el(tag, attrs, parent) {
    var e = document.createElementNS(NS, tag);
    for (var k in attrs) e.setAttribute(k, attrs[k]);
    if (parent) parent.appendChild(e);
    return e;
  }
  function pts(a) { return a.map(function (p) { return p[0] + ',' + p[1]; }).join(' '); }

  function build() {
    svg = el('svg', { style: 'position:absolute;inset:0;width:100%;height:100%;pointer-events:none' });
    viewer.canvas.appendChild(svg);
    gAll = el('g', {}, svg);
    ['tiles', 'box', 'mask', 'poly', 'sam', 'pts'].forEach(function (k) { layers[k] = el('g', {}, gAll); });

    data.tiles.forEach(function (t) {
      var c = t.tumour_score >= 0.5 ? '#f31260' : t.tumour_score >= 0.2 ? '#f5a524' : '#9aa0a6';
      var r = el('rect', { x: t.x, y: t.y, width: t.size_l0, height: t.size_l0, fill: 'none', stroke: c,
        'stroke-width': 1.5, 'vector-effect': 'non-scaling-stroke', 'stroke-dasharray': '2 5' }, layers.tiles);
    });

    var side = document.getElementById('side');
    side.innerHTML = '<h4>Regions (' + data.regions.length + ')</h4>';
    data.regions.forEach(function (g) {
      var col = COLORS[g.label] || '#fff';
      var tipHtml = '<b>' + g.id + '</b> · ' + g.label.replace(/_/g, ' ') + ' · ' + Math.round(g.confidence * 100) + '%<br>tile ' + g.patch + (g.note ? '<br>' + esc(g.note) : '');
      var b = g.box;
      el('rect', { x: b[0], y: b[1], width: b[2] - b[0], height: b[3] - b[1], fill: 'none', stroke: '#facc15',
        'stroke-width': 3, 'stroke-dasharray': '14 8', 'vector-effect': 'non-scaling-stroke' }, layers.box);
      var poly = el('polygon', { points: pts(g.polygon), fill: col, 'fill-opacity': 0.18, stroke: col,
        'stroke-width': 2.2, 'vector-effect': 'non-scaling-stroke', 'data-id': g.id }, layers.poly);
      hits.regions.push({ g: g, rings: [g.polygon], bbox: bboxOf(g.polygon), html: tipHtml });
      (g.sam_polygons || []).forEach(function (sp) {
        el('polygon', { points: pts(sp), fill: 'none', stroke: '#22d3ee', 'stroke-width': 2,
          'stroke-dasharray': '5 3', 'vector-effect': 'non-scaling-stroke' }, layers.sam);
      });
      g.positive_points.forEach(function (p) { el('circle', { cx: p[0], cy: p[1], 'data-r': 1, fill: '#18c964', stroke: '#000', 'stroke-width': 1.2, 'vector-effect': 'non-scaling-stroke' }, layers.pts); });
      g.negative_points.forEach(function (p) { el('circle', { cx: p[0], cy: p[1], 'data-r': 1, fill: '#f31260', stroke: '#000', 'stroke-width': 1.2, 'vector-effect': 'non-scaling-stroke' }, layers.pts); });

      var it = document.createElement('div');
      it.className = 'vw-item';
      it.innerHTML = '<span class="vw-chip" style="background:' + col + '"></span><b>' + g.id + '</b> ' + g.label.replace(/_/g, ' ') +
        ' · ' + Math.round(g.confidence * 100) + '%<small>tile ' + g.patch + (g.note ? ' — ' + esc(g.note) : '') + '</small>';
      it.addEventListener('click', function () { go(g); });
      it.addEventListener('mouseenter', function () { poly.setAttribute('fill-opacity', 0.45); });
      it.addEventListener('mouseleave', function () { poly.setAttribute('fill-opacity', 0.18); });
      side.appendChild(it);
    });

    var tumourTiles = data.tiles.filter(function (t) { return t.tumour_score >= 0.5; }).length;
    var h = document.createElement('h4');
    h.textContent = 'Tiles (' + data.tiles.length + ', ' + tumourTiles + ' tumour)';
    side.appendChild(h);
    data.tiles.slice().sort(function (a, b) { return b.tumour_score - a.tumour_score; }).forEach(function (t) {
      var it = document.createElement('div');
      it.className = 'vw-item';
      it.innerHTML = '<b>' + t.id + '</b> ' + t.tissue + ' · ' + Math.round(t.tumour_score * 100) + '%' + (t.note ? '<small>' + esc(t.note) + '</small>' : '');
      it.addEventListener('click', function () { fit(t.x, t.y, t.x + t.size_l0, t.y + t.size_l0, 0.05); });
      side.appendChild(it);
    });

    // Say plainly when a control has nothing to change, instead of letting it
    // look broken: no SAM masks when SAM was not run, and outlines, boxes,
    // tiles and the two heat layers all coincide when regions cover whole tiles.
    var hint = [];
    if (!data.regions.some(function (g) { return (g.sam_polygons || []).length; })) {
      var sb = document.getElementById('lySam');
      sb.checked = false; sb.disabled = true;
      document.getElementById('lySamLbl').style.opacity = 0.45;
      document.getElementById('lySamLbl').title = 'SAM was not run for this slide — only its prompts (SAM points) exist.';
    }
    var sizeOf = {}; data.tiles.forEach(function (t) { sizeOf[t.id] = t.size_l0; });
    var whole = data.regions.filter(function (g) {
      var s = sizeOf[g.patch] || 1;
      return (g.box[2] - g.box[0]) * (g.box[3] - g.box[1]) >= 0.85 * s * s;
    }).length;
    // The tumour mask: one slide-wide set of rings, cut across tile borders.
    // Every nest is its own ring and the stroma between them a hole (even-odd
    // fill). Split into paths of a few hundred polygons so the browser can
    // skip the ones off screen; a polygon (outer ring + its holes) is never
    // split across two paths, or its holes would be painted as filled.
    var maskPolys = (data.tumour_mask && data.tumour_mask.polygons) || [];
    var ringPath = function (r) { return 'M' + r.map(function (p) { return p[0] + ' ' + p[1]; }).join('L') + 'Z'; };
    for (var i = 0; i < maskPolys.length; i += 200) {
      var d = maskPolys.slice(i, i + 200).map(function (poly) { return poly.map(ringPath).join(''); }).join('');
      var mp = el('path', { d: d, 'fill-rule': 'evenodd', fill: COLORS.tumour, 'fill-opacity': 0.35,
        stroke: COLORS.tumour, 'stroke-width': 1.6, 'vector-effect': 'non-scaling-stroke' }, layers.mask);
    }
    maskPolys.forEach(function (poly) { hits.mask.push({ rings: poly, bbox: bboxOf(poly[0]) }); });
    var hasMask = maskPolys.length > 0;
    if (hasMask) {
      // Both stay on: the mask is where the tumour is, the outlines are the
      // regions the reading was based on. Over the mask the outlines keep only
      // a faint fill so the mask is not hidden under them.
      layers.poly.querySelectorAll('polygon').forEach(function (e) { e.setAttribute('fill-opacity', 0.06); });
    } else {
      var mb = document.getElementById('lyMask');
      mb.checked = false; mb.disabled = true;
      mb.parentNode.style.opacity = 0.45;
      mb.parentNode.title = 'No pixel-level mask for this run (made before masks existed).';
    }
    if (!hasMask && whole && whole >= data.regions.length / 2) {
      hint.push(whole + ' of ' + data.regions.length + ' regions cover almost their whole tile, so Outlines, ROI boxes and Tiles '
        + 'draw nearly the same squares, and the tumour heatmap is nearly the measured density. Re-run with the tighter prompt for nest-level outlines.');
    }
    if (hint.length) { var h = document.getElementById('vwHint'); h.textContent = hint.join(' '); h.style.display = ''; }

    ['lyMask', 'lyPoly', 'lyTiles'].forEach(shown);

    // Full page shows only the viewer, so the toolbar rides inside it while
    // full page is on and goes back to its place after.
    var bar = document.querySelector('.vw-bar'), barHome = bar.parentNode, barNext = bar.nextSibling;
    var barStyle = bar.style.cssText;
    viewer.addHandler('full-page', function (e) {
      if (e.fullPage) {
        bar.classList.add('vw-bar-fp');
        viewer.addControl(bar, { anchor: OpenSeadragon.ControlAnchor.TOP_RIGHT, autoFade: false });
      } else {
        viewer.removeControl(bar);
        bar.classList.remove('vw-bar-fp');
        bar.style.cssText = barStyle;
        barHome.insertBefore(bar, barNext);
      }
    });

    ['Mask', 'Poly', 'Sam', 'Box', 'Pts', 'Tiles'].forEach(function (k) {
      document.getElementById('ly' + k).addEventListener('change', applyVis);
    });
    document.getElementById('heatWhich').addEventListener('change', drawHeatSoon);
    document.getElementById('heatFloor').addEventListener('input', drawHeatSoon);
    document.getElementById('heatOpacity').addEventListener('input', function () {
      if (heatCv) heatCv.style.opacity = this.value / 100;
    });

    ['animation', 'update-viewport', 'resize', 'open'].forEach(function (e) { viewer.addHandler(e, place); });
    applyVis(); place(); drawHeat();
  }

  function place() {
    if (!gAll || !viewer.world.getItemCount()) return;
    var p = viewer.viewport.pixelFromPoint(new OpenSeadragon.Point(0, 0), true);
    var s = viewer.viewport.getZoom(true) * viewer.viewport.getContainerSize().x / W;
    gAll.setAttribute('transform', 'translate(' + p.x + ',' + p.y + ') scale(' + s + ')');
    if (heatCv) heatCv.style.transform = 'translate(' + p.x + 'px,' + p.y + 'px) scale(' + s * heatCell + ')';
    gAll.classList.toggle('lowzoom', s < 0.06);
    if (!scaleNow || Math.abs(s - scaleNow) / scaleNow > 0.02) {
      scaleNow = s;
      layers.pts.querySelectorAll('circle').forEach(function (c) { c.setAttribute('r', 5 / s); });
    }
  }

  function applyVis() {
    var map = { mask: 'lyMask', poly: 'lyPoly', sam: 'lySam', box: 'lyBox', pts: 'lyPts', tiles: 'lyTiles' };
    Object.keys(map).forEach(function (k) {
      var on = document.getElementById(map[k]).checked;
      layers[k].style.display = on ? '' : 'none';
    });
  }

  function fit(x0, y0, x1, y1, pad) {
    var w = x1 - x0, h = y1 - y0, m = Math.max(w, h) * (pad || 0.25);
    viewer.viewport.fitBounds(new OpenSeadragon.Rect((x0 - m) / W, (y0 - m) / W, (w + 2 * m) / W, (h + 2 * m) / W));
  }
  function go(g) {
    fit(g.box[0], g.box[1], g.box[2], g.box[3]);
  }

  // ── Heat: every tile's grid placed in one small canvas covering the slide,
  //    one pixel per cell, laid over the slide like the drawings and scaled
  //    with it; the browser's smoothing does the rest.
  //
  //    Not an image added to the viewer, as it once was: those load through
  //    the same queue as the slide's own tiles, which a slide read from Drive
  //    keeps full for seconds at a time (2-15 s a tile), so every slider move
  //    waited behind them with the heat gone meanwhile, and each move encoded
  //    the whole layer as a PNG again. Here a move repaints the canvas from
  //    bytes kept ready, in a few milliseconds, on every frame of a drag. ──
  function jet(v) {
    var stops = [[0, [59, 76, 192]], [0.25, [34, 208, 208]], [0.5, [163, 242, 74]], [0.75, [249, 168, 37]], [1, [192, 57, 43]]];
    for (var i = 1; i < stops.length; i++) {
      if (v <= stops[i][0]) {
        var a = stops[i - 1], b = stops[i], f = (v - a[0]) / (b[0] - a[0]);
        return [0, 1, 2].map(function (k) { return Math.round(a[1][k] + f * (b[1][k] - a[1][k])); });
      }
    }
    return stops[stops.length - 1][1];
  }

  // Made once, when the grids arrive: per layer one byte per canvas pixel
  // (0 = no value), and the colour of every byte value as a whole RGBA word.
  var heatCv = null, heatImg = null, heatWords = null, heatLut = null;
  var heatCell = 0, heatCells = {}, heatFrame = 0;

  function prepareHeat() {
    var n = heat.grid;
    heatCell = data.tiles[0].size_l0 / n;
    var cols = Math.ceil(data.slide_width / heatCell), rows = Math.ceil(data.slide_height / heatCell);
    ['model', 'density'].forEach(function (k) {
      var cells = new Uint8Array(cols * rows);
      data.tiles.forEach(function (t) {
        var g = heat[k][t.id]; if (!g) return;
        var gx = Math.round(t.x / heatCell), gy = Math.round(t.y / heatCell);
        for (var r = 0; r < n; r++) for (var c = 0; c < n; c++) {
          var v = g[r * n + c], X = gx + c, Y = gy + r;
          if (v && X < cols && Y < rows) cells[Y * cols + X] = v;
        }
      });
      heatCells[k] = cells;
    });
    // Written as bytes and read back as words through the same byte order
    // the canvas uses, so the colours come out right on any machine.
    var rgba = new Uint8ClampedArray(256 * 4);
    for (var b = 1; b < 256; b++) {
      var rgb = jet(b / 255);
      rgba.set([rgb[0], rgb[1], rgb[2], Math.round(120 + 135 * b / 255)], b * 4);
    }
    heatLut = new Uint32Array(rgba.buffer);
    heatCv = document.createElement('canvas');
    heatCv.width = cols; heatCv.height = rows;
    heatCv.style.cssText = 'position:absolute;left:0;top:0;transform-origin:0 0;pointer-events:none';
    viewer.canvas.insertBefore(heatCv, svg);              // over the slide, under the drawings
    heatImg = heatCv.getContext('2d').createImageData(cols, rows);
    heatWords = new Uint32Array(heatImg.data.buffer);
    place();
  }

  function drawHeatSoon() {
    document.getElementById('heatFloorPct').textContent = document.getElementById('heatFloor').value + '%';
    if (!heatFrame) heatFrame = requestAnimationFrame(drawHeat);   // at most once a frame
  }

  function drawHeat() {
    heatFrame = 0;
    if (!heat) return;                                    // drawn when it arrives
    if (!heatCv) prepareHeat();
    var which = document.getElementById('heatWhich').value;
    heatCv.style.display = which === 'off' ? 'none' : '';
    heatCv.style.opacity = document.getElementById('heatOpacity').value / 100;
    if (which === 'off') return;
    // A value b (0-255) is hidden while b/255 is below the floor.
    var pct = +document.getElementById('heatFloor').value, lut = heatLut.slice();
    for (var b = 0; b < 256 && b * 100 < 255 * pct; b++) lut[b] = 0;
    var cells = heatCells[which];
    for (var i = 0; i < cells.length; i++) heatWords[i] = lut[cells[i]];
    heatCv.getContext('2d').putImageData(heatImg, 0, 0);
  }

  // ── Hover and click ──
  // The drawn shapes never take the pointer. When they did, every move across
  // a nest border read to the viewer as leaving its canvas and coming back,
  // dozens of times a second, and each time it faded its controls out and
  // in, which in full-page mode shook the whole screen. The pointer is read
  // here instead, once per frame, and tested against the shapes' geometry.
  var tip = document.getElementById('tip');
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

  function bboxOf(ring) {
    var b = [Infinity, Infinity, -Infinity, -Infinity];
    ring.forEach(function (p) {
      if (p[0] < b[0]) b[0] = p[0];
      if (p[1] < b[1]) b[1] = p[1];
      if (p[0] > b[2]) b[2] = p[0];
      if (p[1] > b[3]) b[3] = p[1];
    });
    return b;
  }
  function inRing(x, y, r) {
    var c = false;
    for (var i = 0, j = r.length - 1; i < r.length; j = i++) {
      if ((r[i][1] > y) !== (r[j][1] > y) && x < (r[j][0] - r[i][0]) * (y - r[i][1]) / (r[j][1] - r[i][1]) + r[i][0]) c = !c;
    }
    return c;
  }
  function inRings(x, y, rings) {            // even-odd, so a hole counts as outside
    var c = false;
    for (var i = 0; i < rings.length; i++) if (inRing(x, y, rings[i])) c = !c;
    return c;
  }
  function inBox(x, y, b) { return x >= b[0] && x <= b[2] && y >= b[1] && y <= b[3]; }
  var switches = {};
  function shown(id) {
    var e = switches[id] || (switches[id] = document.getElementById(id));
    return !!(e && e.checked);
  }

  function tileAt(x, y) {
    for (var i = 0; i < data.tiles.length; i++) {
      var t = data.tiles[i];
      if (x >= t.x && x < t.x + t.size_l0 && y >= t.y && y < t.y + t.size_l0) return t;
    }
    return null;
  }
  function tileHtml(t) {
    return '<b>' + t.id + '</b> · ' + t.tissue + ' · tumour ' + Math.round(t.tumour_score * 100) + '%' + (t.note ? '<br>' + esc(t.note) : '');
  }

  // What is under a slide point: a region outline, the tumour mask, a tile,
  // only among the layers switched on, the outline first.
  function hitAt(x, y) {
    var i, h;
    if (shown('lyPoly')) for (i = 0; i < hits.regions.length; i++) {
      h = hits.regions[i];
      if (inBox(x, y, h.bbox) && inRings(x, y, h.rings)) return { html: h.html, region: h.g };
    }
    if (shown('lyMask')) for (i = 0; i < hits.mask.length; i++) {
      h = hits.mask[i];
      if (inBox(x, y, h.bbox) && inRings(x, y, h.rings)) {
        var t = tileAt(x, y);
        var g = t && data.regions.filter(function (r) {
          return r.patch === t.id && r.label === 'tumour' && inBox(x, y, r.box);
        })[0];
        return { html: '<b>Tumour mask</b>' + (t ? '<br>' + tileHtml(t) : ''), region: g || null };
      }
    }
    if (shown('lyTiles')) {
      var tt = tileAt(x, y);
      if (tt) return { html: tileHtml(tt), region: null };
    }
    return null;
  }

  function slidePoint(clientX, clientY) {
    // Viewport units are slide widths, so one multiplication gives level-0
    // pixels, with no per-image conversion.
    var vp = viewer.viewport.windowToViewportCoordinates(
      new OpenSeadragon.Point(clientX + window.pageXOffset, clientY + window.pageYOffset));
    return [vp.x * W, vp.y * W];
  }

  @if(app()->isLocal()) window.__v2debug = { hitAt: hitAt, slidePoint: slidePoint };   // local tests only
  @endif
  var pending = null, frame = 0;
  function showHover() {
    frame = 0;
    if (!pending || !data) return;
    var p = slidePoint(pending.clientX, pending.clientY), h = hitAt(p[0], p[1]);
    viewer.canvas.style.cursor = h && h.region ? 'pointer' : '';
    if (!h) { tip.style.display = 'none'; return; }
    var b = document.getElementById('osd').getBoundingClientRect();
    if (tip.innerHTML !== h.html) tip.innerHTML = h.html;
    tip.style.left = (pending.clientX - b.left + 14) + 'px';
    tip.style.top = (pending.clientY - b.top + 14) + 'px';
    tip.style.display = 'block';
  }
  viewer.canvas.addEventListener('pointermove', function (e) {
    pending = { clientX: e.clientX, clientY: e.clientY };
    if (!frame) frame = requestAnimationFrame(showHover);
  }, { passive: true });
  viewer.canvas.addEventListener('pointerleave', function () { pending = null; tip.style.display = 'none'; });
  viewer.addHandler('canvas-drag', function () { tip.style.display = 'none'; });
  viewer.addHandler('canvas-click', function (e) {
    if (!e.quick || !data) return;
    var r = viewer.canvas.getBoundingClientRect();
    var p = slidePoint(r.left + e.position.x, r.top + e.position.y), h = hitAt(p[0], p[1]);
    if (h && h.region) go(h.region);
  });
  @endif
})();
</script>
@endif
@endsection
