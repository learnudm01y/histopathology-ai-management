@extends('admin.layouts.app')

@section('title', 'Mobile Training')

@push('styles')
<style>
    .mt-facts { display:grid; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:1rem; }
    .mt-facts dt { font-size:.75rem; font-weight:400; color:#666; margin:0; }
    .mt-facts dd { font-size:1.05rem; font-weight:600; color:#191919; margin:0; }
    .mt-chart { position:relative; height:260px; }
    .mt-log { font-size:.75rem; line-height:1.5; max-height:260px; overflow:auto; white-space:pre-wrap; overflow-wrap:anywhere; background:#f6f7f9; padding:.75rem; margin:0; }
    .mt-key { display:inline-block; width:14px; height:3px; margin:0 .35rem .2rem 0; }
    .mt-table td, .mt-table th { vertical-align:middle; }
    .mt-num { text-align:right; font-variant-numeric:tabular-nums; }
    .mt-table td.mt-wrap { white-space:normal; min-width:220px; }
</style>
@endpush

@section('content')
<div class="page-header">
    <h3 class="page-title">Mobile Training</h3>
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Dashboard</a></li>
            <li class="breadcrumb-item active" aria-current="page">Mobile Training</li>
        </ol>
    </nav>
</div>
<p class="text-muted">The model that recognises nine colon tissues inside the phone app, without a connection. This page follows its training and updates by itself.</p>

<div id="mt-problem" class="alert alert-warning d-none" role="status"></div>

<div class="row">
    <div class="col-12 grid-margin">
        <div class="card"><div class="card-body">
            <div class="d-flex justify-content-between align-items-start flex-wrap" style="gap:.5rem;">
                <div>
                    <h4 class="card-title mb-1" id="mt-now-title"></h4>
                    <p class="text-muted mb-0" id="mt-now-phase"></p>
                </div>
                <span class="h3 mb-0" id="mt-now-percent"></span>
            </div>
            <div class="progress my-3" style="height:8px;"><div class="progress-bar bg-info" id="mt-now-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"></div></div>
            <dl class="mt-facts mb-0" id="mt-now-facts"></dl>
        </div></div>
    </div>
</div>

<div class="row">
    <div class="col-12 grid-margin">
        <div class="card"><div class="card-body">
            <h4 class="card-title">Versions trained</h4>
            <div class="table-responsive">
                <table class="table mt-table">
                    <thead><tr>
                        <th>Version</th><th>State</th><th class="mt-num">Training images</th>
                        <th class="mt-num">Stanford images</th><th class="mt-num">Same source as training</th><th>Decision</th>
                    </tr></thead>
                    <tbody id="mt-versions"></tbody>
                </table>
            </div>
            <p class="small text-muted mb-0">Choose a version to see its details. Scores run from 0 to 1 (macro-F1, average of the repeats). The Stanford score covers the seven tissues both sources name the same way; the other covers all nine. The final test has not been run on any version.</p>
        </div></div>
    </div>
</div>

<div class="d-flex align-items-center flex-wrap mb-3" style="gap:.5rem;">
    <label for="mt-pick" class="mb-0 font-weight-bold">Details of</label>
    <select id="mt-pick" class="form-control form-control-sm" style="width:auto; min-width:200px;"></select>
    <span class="text-muted small" id="mt-about"></span>
</div>
<div id="mt-caution" class="alert alert-warning d-none" role="note"></div>

<div class="row">
    <div class="col-lg-6 grid-margin">
        <div class="card h-100"><div class="card-body">
            <h4 class="card-title mb-1">Score after each round</h4>
            <p class="small text-muted" id="mt-score-note"></p>
            <div class="mt-chart"><canvas id="mt-score" role="img" aria-label="Score after each round, one line per repeat. The table below holds the same values."></canvas></div>
            <div class="small mt-2" data-mt-legend></div>
        </div></div>
    </div>
    <div class="col-lg-6 grid-margin">
        <div class="card h-100"><div class="card-body">
            <h4 class="card-title mb-1">Training error after each round</h4>
            <p class="small text-muted">Loss on the training images. It should fall over time; short rises are normal.</p>
            <div class="mt-chart"><canvas id="mt-loss" role="img" aria-label="Training loss after each round, one line per repeat. The table below holds the same values."></canvas></div>
            <div class="small mt-2" data-mt-legend></div>
        </div></div>
    </div>
</div>

<div class="row">
    <div class="col-lg-6 grid-margin">
        <div class="card h-100"><div class="card-body">
            <h4 class="card-title">Share of each tissue recognised</h4>
            <div class="table-responsive"><table class="table table-sm mt-table">
                <thead><tr><th>Tissue</th><th class="mt-num">Stanford images</th><th class="mt-num">Same source</th></tr></thead>
                <tbody id="mt-recall"></tbody>
            </table></div>
        </div></div>
    </div>
    <div class="col-lg-6 grid-margin">
        <div class="card h-100"><div class="card-body">
            <h4 class="card-title">Decision rule, written before training</h4>
            <div id="mt-decisions"></div>
        </div></div>
    </div>
</div>

<div class="row">
    <div class="col-12 grid-margin">
        <div class="card"><div class="card-body">
            <details><summary class="font-weight-bold">Every round as a table</summary>
                <div class="table-responsive mt-3" style="max-height:420px;"><table class="table table-sm mt-table">
                    <thead><tr><th>Repeat</th><th class="mt-num">Round</th><th class="mt-num">Training loss</th><th class="mt-num">Training accuracy</th><th class="mt-num">Stanford images</th><th class="mt-num">Same source</th></tr></thead>
                    <tbody id="mt-rounds"></tbody>
                </table></div>
            </details>
            <details class="mt-3"><summary class="font-weight-bold">Latest lines from the machine</summary><pre class="mt-log mt-3" id="mt-log"></pre></details>
            <details class="mt-3"><summary class="font-weight-bold">Image sets ({{ $datasets->count() }})</summary>
                <div class="table-responsive mt-3"><table class="table table-sm mt-table">
                    <thead><tr><th>Set</th><th>Content</th><th>Use, size and archive</th></tr></thead>
                    <tbody>
                    @foreach($datasets as $set)
                        <tr><td><a href="{{ $set->base_url }}" target="_blank" rel="noopener">{{ $set->name }}</a></td><td class="mt-wrap">{{ $set->full_name }}</td>
                            <td class="mt-wrap small text-muted">{{ \Illuminate\Support\Str::after($set->description, 'Mobile training, ') }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            </details>
        </div></div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('admin-assets/vendors/chart.js/Chart.min.js') }}"></script>
<script>
(function () {
    var page = @json($page), url = @json(route('admin.mobile-training.status'));
    var COLOURS = ['#257de0', '#f47230', '#00b894'];
    var TISSUES = { ADI: 'Fat', BACK: 'Background', DEB: 'Debris', LYM: 'Lymphocytes', MUC: 'Mucus', MUS: 'Muscle', NORM: 'Normal mucosa', STR: 'Stroma', TUM: 'Tumour' };
    var RULES = { 1: 'Better than the reference on Stanford images', 2: 'Finds lymphocytes at least as well', 3: 'No loss on the original source', 4: 'Clearly better than colour alone', 5: 'The compressed phone version agrees' };
    var picked = null, charts = {};
    var $ = function (id) { return document.getElementById(id); };

    // Everything from the server goes in as text, never as markup.
    function el(tag, text, cls) { var e = document.createElement(tag); if (text !== undefined && text !== null) e.textContent = text; if (cls) e.className = cls; return e; }
    function row(cells) { var tr = el('tr'); cells.forEach(function (c) { tr.appendChild(c instanceof Node ? c : el('td', c)); }); return tr; }
    function num(v, digits) { return el('td', v === null || v === undefined ? 'Not measured' : Number(v).toFixed(digits === undefined ? 3 : digits), 'mt-num'); }
    function share(v) { return el('td', v === null || v === undefined ? 'Not measured' : Math.round(v * 100) + '%', 'mt-num'); }
    function errorShare(v) {
        if (v === null || v === undefined) return share(v);
        var over = v >= 0.025;  // the limit is 2%; allow for rounding and seed spread
        return el('td', (v * 100).toFixed(1) + '%' + (over ? ', over the limit' : ''), 'mt-num' + (over ? ' text-danger font-weight-bold' : ''));
    }
    function fill(node, children) { node.textContent = ''; children.forEach(function (c) { node.appendChild(c); }); }
    function when(iso) { return iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : 'Not yet'; }
    function duration(s) { var m = Math.round(s / 60); return m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + (m % 60) + ' min'; }
    function find(name) { return page.experiments.filter(function (e) { return e.name === name; })[0]; }

    function now() {
        var e = find(page.active), m = page.machine, facts = [];
        var alertText = page.problem || (e && !page.fresh ? 'No update since ' + when(page.feed_at) + '. The figures below may be old.' : null);
        $('mt-problem').textContent = alertText || '';
        $('mt-problem').classList.toggle('d-none', !alertText);
        $('mt-now-title').textContent = e ? e.title : 'No training is running';
        $('mt-now-phase').textContent = e ? e.phase + (e.current ? ', repeat ' + e.current.repeat + ' of ' + e.repeats + ', round ' + e.current.epoch + ' of ' + e.epochs : '') : 'The finished versions are below.';
        $('mt-now-percent').textContent = e ? e.percent + '%' : '';
        $('mt-now-bar').parentNode.classList.toggle('d-none', !e);
        $('mt-now-bar').style.width = (e ? e.percent : 0) + '%';
        $('mt-now-bar').setAttribute('aria-valuenow', e ? e.percent : 0);
        if (e) {
            if (e.seconds_left) facts.push(['Training time left, about', duration(e.seconds_left)]);
            if (e.current && e.current.loss !== null) facts.push(['Training loss', Number(e.current.loss).toFixed(3)]);
            if (e.current && e.current.images_per_second) facts.push(['Images per second', Math.round(e.current.images_per_second).toLocaleString()]);
            facts.push(['Started', when(e.started_at)]);
        }
        facts.push(['Machine', (m.name || 'GPU') + (m.on ? ', on' : ', off')]);
        if (m.gpu) facts.push(['GPU load', Math.round(m.gpu.load_percent) + '%']);
        facts.push(['Last read', when(page.feed_at)]);
        fill($('mt-now-facts'), facts.map(function (f) { var d = el('div'); d.appendChild(el('dt', f[0])); d.appendChild(el('dd', f[1])); return d; }));
    }

    function verdict(e) {
        if (!e.decisions.length) return e.status === 'completed' ? 'Not a candidate' : 'After training';
        var v = e.decisions[0].verdict;
        return v.charAt(0).toUpperCase() + v.slice(1);
    }

    function versions() {
        fill($('mt-versions'), page.experiments.map(function (e) {
            var open = el('button', e.title, 'btn btn-link p-0 font-weight-bold text-left'); open.type = 'button';
            open.setAttribute('aria-label', 'Details of ' + e.title);
            open.onclick = function () { pick(e.name); $('mt-pick').scrollIntoView({ behavior: 'smooth', block: 'start' }); };
            var name = el('td', null, 'mt-wrap'); name.appendChild(open); name.appendChild(el('div', e.about, 'small text-muted'));
            var outside = e.outside ? num(e.outside.score) : el('td', e.selected_on === 'crcval7k' ? 'Does not apply' : 'After training', 'mt-num');
            var same = e.same_source ? num(e.same_source.score) : el('td', 'After training', 'mt-num');
            var decision = el('td', verdict(e), 'mt-wrap');
            return row([name, e.phase + (e.percent && e.percent < 100 ? ' (' + e.percent + '%)' : ''), el('td', e.images ? e.images.toLocaleString() : '', 'mt-num'), outside, same, decision]);
        }));
        var select = $('mt-pick'), names = page.experiments.map(function (e) { return e.name; }).join();
        if (select.dataset.names !== names) {
            select.dataset.names = names;
            fill(select, page.experiments.map(function (e) { var o = el('option', e.title); o.value = e.name; return o; }));
        }
        select.value = picked;
    }

    function draw(id, e, key, digits) {
        var rounds = []; for (var i = 1; i <= e.epochs; i++) rounds.push(i);
        var sets = e.curves.map(function (h, i) {
            return { label: 'Repeat ' + (i + 1), borderColor: COLOURS[i], backgroundColor: COLOURS[i], fill: false, borderWidth: 2, lineTension: 0, pointRadius: h.length === 1 ? 4 : 0, pointHoverRadius: 5,
                data: rounds.map(function (r) { var f = h.filter(function (x) { return x.epoch === r; })[0]; return f ? f[key] : null; }) };
        });
        if (charts[id]) { charts[id].data.labels = rounds; charts[id].data.datasets = sets; charts[id].update(0); return; }
        charts[id] = new Chart($(id), { type: 'line', data: { labels: rounds, datasets: sets }, options: {
            maintainAspectRatio: false, animation: { duration: 0 }, legend: { display: false }, hover: { mode: 'index', intersect: false },
            tooltips: { mode: 'index', intersect: false, callbacks: {
                title: function (t) { return 'Round ' + t[0].xLabel; },
                label: function (t, d) { return ' ' + d.datasets[t.datasetIndex].label + ': ' + Number(t.yLabel).toFixed(digits); } } },
            scales: {
                xAxes: [{ gridLines: { display: false }, ticks: { fontColor: '#666', maxTicksLimit: 8, maxRotation: 0 }, scaleLabel: { display: true, labelString: 'Round', fontColor: '#666' } }],
                yAxes: [{ gridLines: { color: '#ececec', drawBorder: false }, ticks: { fontColor: '#666', maxTicksLimit: 6 } }] } } });
    }

    function details() {
        var e = find(picked); if (!e) return;
        $('mt-about').textContent = e.about || '';
        $('mt-caution').textContent = e.caution || '';
        $('mt-caution').classList.toggle('d-none', !e.caution);
        $('mt-score-note').textContent = 'Seven shared tissues, on ' + (e.selected_on === 'crcval7k' ? 'images from the same source as the training.' : 'Stanford images.')
            + (e.colour_only && e.selected_on !== 'crcval7k' ? ' Colour alone reaches ' + e.colour_only.toFixed(3) + '.' : '');
        draw('mt-score', e, 'score', 3); draw('mt-loss', e, 'loss', 3);
        document.querySelectorAll('[data-mt-legend]').forEach(function (n) {
            fill(n, e.curves.map(function (h, i) { var s = el('span', null, 'mr-3'), k = el('span', null, 'mt-key'); k.style.background = COLOURS[i]; s.appendChild(k); s.appendChild(document.createTextNode('Repeat ' + (i + 1))); return s; }));
        });
        var measured = e.outside || e.same_source;
        fill($('mt-recall'), measured ? Object.keys(TISSUES).map(function (t) {
            return row([TISSUES[t], share(e.outside && e.outside.recall[t]), share(e.same_source && e.same_source.recall[t])]);
        }).concat([
            row([el('td', 'Images it answers instead of declining', 'mt-wrap font-weight-bold'), share(e.outside && e.outside.answered), share(e.same_source && e.same_source.answered)]),
            row([el('td', 'Errors among those answers (limit 2%)', 'mt-wrap font-weight-bold'), errorShare(e.outside && e.outside.error), errorShare(e.same_source && e.same_source.error)])])
            : [row([(function () { var td = el('td', 'Measured when the training ends.', 'text-muted'); td.colSpan = 3; return td; })()])]);
        fill($('mt-decisions'), e.decisions.length ? e.decisions.map(function (d) {
            var box = el('div', null, 'mb-3'), ref = find(d.reference);
            box.appendChild(el('p', 'Compared with ' + (ref ? ref.title : d.reference) + ': ' + d.verdict + '.', 'font-weight-bold mb-2'));
            var t = el('table', null, 'table table-sm mt-table'), b = el('tbody');
            Object.keys(d.checks).sort().forEach(function (k) {
                var c = d.checks[k], mark = c.result === 'pass' ? 'mdi-check text-success' : c.result === 'fail' ? 'mdi-close text-danger' : 'mdi-minus text-muted';
                var r = el('td'); r.appendChild(el('i', null, 'mdi mr-1 ' + mark)); r.appendChild(document.createTextNode({ pass: 'Met', fail: 'Not met' }[c.result] || 'Not measured'));
                var what = el('td', null, 'mt-wrap'); what.appendChild(el('div', RULES[k.charAt(0)] || k)); what.appendChild(el('div', c.detail, 'small text-muted'));
                b.appendChild(row([what, r]));
            });
            t.appendChild(b); box.appendChild(t); return box;
        }) : [el('p', e.status === 'completed' ? 'This version is a base for comparison, so the rule is not applied to it.' : 'Applied when the training ends.', 'text-muted')]);
        var rounds = []; e.curves.forEach(function (h, i) { h.forEach(function (x) { rounds.push(row([String(i + 1), num(x.epoch, 0), num(x.loss), num(x.train_accuracy), num(x.stanford_large), num(x.crcval7k)])); }); });
        fill($('mt-rounds'), rounds);
        $('mt-log').textContent = page.log.length ? page.log.join('\n') : 'Nothing yet.';
    }

    function pick(name) { picked = name; $('mt-pick').value = name; details(); }
    function render() {
        if (!find(picked)) picked = page.active || (page.experiments.length ? page.experiments[page.experiments.length - 1].name : null);
        now(); versions(); details();
    }
    $('mt-pick').onchange = function () { pick(this.value); };
    render();

    setInterval(function () {
        if (document.hidden) return;
        fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
            .then(function (p) { page = p; render(); })
            .catch(function () { $('mt-problem').textContent = 'The page could not update itself. Reload it, and sign in again if asked.'; $('mt-problem').classList.remove('d-none'); });
    }, 20000);
})();
</script>
@endpush
