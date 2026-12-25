{{-- The phone model's training on the dashboard: shown while one is running. --}}
@inject('mobileTraining', 'App\Services\MobileTrainingMonitor')
@php($mt = $mobileTraining->active())
@if($mt)
<h5 class="text-muted font-weight-bold mb-2" style="font-size:.8rem; letter-spacing:.05em; text-transform:uppercase;">
    <i class="mdi mdi-cellphone mr-1"></i>Mobile Training
</h5>
<div class="row grid-margin">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center flex-wrap" style="gap:.5rem;">
                    <div style="min-width:220px;flex:1 1 320px;">
                        <a href="{{ route('admin.mobile-training') }}" class="font-weight-medium">{{ $mt['title'] }}</a>
                        <div class="small text-muted">
                            {{ $mt['phase'] }}@if($mt['current']), repeat {{ $mt['current']['repeat'] }} of {{ $mt['repeats'] }}, round {{ $mt['current']['epoch'] }} of {{ $mt['epochs'] }}@endif
                            @unless($mt['fresh']) <span class="text-danger">(no recent update)</span> @endunless
                        </div>
                    </div>
                    <span class="h5 mb-0 text-info">{{ $mt['percent'] }}%</span>
                </div>
                <div class="progress mt-2" style="height:6px;">
                    <div class="progress-bar bg-info" role="progressbar" style="width: {{ $mt['percent'] }}%"
                         aria-valuenow="{{ $mt['percent'] }}" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
                <div class="text-right mt-2">
                    <a href="{{ route('admin.mobile-training') }}" class="btn btn-sm btn-outline-primary">Open Mobile Training</a>
                </div>
            </div>
        </div>
    </div>
</div>
@endif
