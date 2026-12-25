@php
    $routeName = Route::currentRouteName();
    $inSettings = str_starts_with($routeName ?? '', 'admin.settings');
    $inStains = str_starts_with($routeName ?? '', 'admin.settings.stains');
@endphp
<nav class="sidebar sidebar-offcanvas dynamic-active-class-disabled" id="sidebar">
    <ul class="nav">
        <li class="nav-item nav-category">Main Menu</li>

        <li class="nav-item {{ $routeName === 'admin.dashboard' ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.dashboard') }}">
                <i class="menu-icon typcn typcn-document-text"></i>
                <span class="menu-title">Dashboard</span>
            </a>
        </li>

        <li class="nav-item {{ $routeName === 'admin.samples' ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.samples') }}">
                <i class="menu-icon typcn typcn-clipboard"></i>
                <span class="menu-title">Samples</span>
            </a>
        </li>

        <li class="nav-item {{ str_starts_with($routeName ?? '', 'admin.cases') ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.cases.index') }}">
                <i class="menu-icon mdi mdi-account-multiple-outline"></i>
                <span class="menu-title">Cases</span>
            </a>
        </li>

        @php
            // Running work and reviewing what ran are two halves of the same
            // job, so they live under one menu rather than as unrelated pages.
            $inOperations = $routeName === 'admin.workflow'
                || str_starts_with($routeName ?? '', 'admin.operations.');
        @endphp
        <li class="nav-item {{ $inOperations ? 'active' : '' }}">
            <a class="nav-link sidebar-submenu-toggle" href="#operations-dropdown"
               data-target="#operations-dropdown"
               aria-expanded="false"
               aria-controls="operations-dropdown">
                <i class="menu-icon typcn typcn-cog"></i>
                <span class="menu-title">Operations</span>
                <i class="menu-arrow"></i>
            </a>
            {{-- Always collapsed on load: the menu opens only when clicked, even
                 while you are on one of its own pages. The parent stays
                 highlighted so the section is still identifiable. --}}
            <div class="sidebar-submenu" id="operations-dropdown">
                <ul class="nav flex-column sub-menu">
                    <li class="nav-item">
                        <a class="nav-link {{ $routeName === 'admin.workflow' ? 'active' : '' }}"
                           href="{{ route('admin.workflow') }}">Run Operation</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ str_starts_with($routeName ?? '', 'admin.operations.audit') ? 'active' : '' }}"
                           href="{{ route('admin.operations.audit.index') }}">Operations Audit</a>
                    </li>
                </ul>
            </div>
        </li>

        <li class="nav-item {{ $routeName === 'admin.mobile-training' ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.mobile-training') }}">
                <i class="menu-icon mdi mdi-cellphone"></i>
                <span class="menu-title">Mobile Training</span>
            </a>
        </li>

        <li class="nav-item {{ $routeName === 'admin.ai-workflow' ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.ai-workflow') }}">
                <i class="menu-icon mdi mdi-microscope"></i>
                <span class="menu-title">AI - Diagnosis Workflow</span>
            </a>
        </li>

        <li class="nav-item {{ str_starts_with($routeName ?? '', 'admin.v2-diagnose') ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.v2-diagnose') }}">
                <i class="menu-icon mdi mdi-robot-outline"></i>
                <span class="menu-title">V2 Diagnose</span>
            </a>
        </li>

        <li class="nav-item {{ str_starts_with($routeName ?? '', 'admin.v3-diagnose') ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.v3-diagnose') }}">
                <i class="menu-icon mdi mdi-console"></i>
                <span class="menu-title">Diagnostic 3</span>
            </a>
        </li>

        <li class="nav-item {{ str_starts_with($routeName ?? '', 'admin.v4-diagnose') ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.v4-diagnose') }}">
                <i class="menu-icon mdi mdi-flask-outline"></i>
                <span class="menu-title">Diagnostic v4</span>
            </a>
        </li>

        <li class="nav-item {{ str_starts_with($routeName ?? '', 'admin.ai-results') ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.ai-results') }}">
                <i class="menu-icon mdi mdi-clipboard-text-outline"></i>
                <span class="menu-title">AI - Results</span>
            </a>
        </li>

        <li class="nav-item {{ $routeName === 'admin.ai-diagnosis-test' ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('admin.ai-diagnosis-test') }}">
                <i class="menu-icon mdi mdi-flask-outline"></i>
                <span class="menu-title">AI - Diagnosis Test</span>
            </a>
        </li>

        {{-- ── Settings Dropdown ──────────────────────────────────── --}}
        <li class="nav-item nav-category">System</li>

        <li class="nav-item {{ $inSettings ? 'active' : '' }}">
            <a class="nav-link sidebar-submenu-toggle" href="#settings-dropdown"
               data-target="#settings-dropdown"
               aria-expanded="{{ $inSettings ? 'true' : 'false' }}"
               aria-controls="settings-dropdown">
                <i class="menu-icon mdi mdi-settings-outline"></i>
                <span class="menu-title">Settings</span>
                <i class="menu-arrow"></i>
            </a>
            <div class="sidebar-submenu {{ $inSettings ? 'show' : '' }}" id="settings-dropdown">
                <ul class="nav flex-column sub-menu">
                    <li class="nav-item">
                        <a class="nav-link {{ str_starts_with($routeName ?? '', 'admin.settings.categories') ? 'active' : '' }}"
                           href="{{ route('admin.settings.categories.index') }}">
                            Categories
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ str_starts_with($routeName ?? '', 'admin.settings.organs') ? 'active' : '' }}"
                           href="{{ route('admin.settings.organs.index') }}">
                            Organs
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ str_starts_with($routeName ?? '', 'admin.settings.data-sources') ? 'active' : '' }}"
                           href="{{ route('admin.settings.data-sources.index') }}">
                            Data Sources
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ $inStains ? 'active' : '' }}"
                           href="{{ route('admin.settings.stains.index') }}">
                            Stains
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ str_starts_with($routeName ?? '', 'admin.settings.ai-models') ? 'active' : '' }}"
                           href="{{ route('admin.settings.ai-models.index') }}">
                            AI Models
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ str_starts_with($routeName ?? '', 'admin.settings.servers') ? 'active' : '' }}"
                           href="{{ route('admin.settings.servers.index') }}">
                            Servers
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ str_starts_with($routeName ?? '', 'admin.settings.patch-sizes') ? 'active' : '' }}"
                           href="{{ route('admin.settings.patch-sizes.index') }}">
                            Patch Sizes
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ str_starts_with($routeName ?? '', 'admin.settings.magnifications') ? 'active' : '' }}"
                           href="{{ route('admin.settings.magnifications.index') }}">
                            Magnifications
                        </a>
                    </li>
                </ul>
            </div>
        </li>

    </ul>
</nav>
@push('scripts')
<script>
(function () {
    // Custom sidebar submenu toggle: independent of Bootstrap collapse so it
    // can never get stuck open due to mismatched aria/show state.
    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('.sidebar-submenu-toggle');
        if (!toggle) return;
        e.preventDefault();
        var selector = toggle.getAttribute('data-target') || toggle.getAttribute('href');
        if (!selector) return;
        var panel = document.querySelector(selector);
        if (!panel) return;
        var isOpen = panel.classList.toggle('show');
        toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

        // Close other open submenus
        document.querySelectorAll('#sidebar .sidebar-submenu.show').forEach(function (other) {
            if (other !== panel) {
                other.classList.remove('show');
                var otherToggle = document.querySelector('.sidebar-submenu-toggle[data-target="#' + other.id + '"], .sidebar-submenu-toggle[href="#' + other.id + '"]');
                if (otherToggle) otherToggle.setAttribute('aria-expanded', 'false');
            }
        });
    });
})();
</script>
<style>
    /* Mimic Bootstrap collapse behavior without the JS plugin */
    #sidebar .sidebar-submenu { display: none; }
    #sidebar .sidebar-submenu.show { display: block; }
</style>
@endpush
