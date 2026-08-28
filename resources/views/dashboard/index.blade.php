@extends('statamic::layout')

@section('title', __('kai-personalize::messages.dashboard.title'))

@section('content')
<div class="kai-personalize">
    <div class="flex items-center justify-between mb-3">
        <h1 class="flex-1">{{ __('kai-personalize::messages.dashboard.title') }}</h1>
        <div class="flex gap-1" id="period-toggle" role="group"
             aria-label="{{ __('kai-personalize::messages.dashboard.period.label') }}">
            @foreach (['today', 'week', 'month', 'all'] as $p)
                <button type="button" class="btn btn-sm{{ $p === 'today' ? ' btn-primary' : '' }}"
                        data-period="{{ $p }}" aria-pressed="{{ $p === 'today' ? 'true' : 'false' }}">
                    {{ __('kai-personalize::messages.dashboard.period.'.$p) }}
                </button>
            @endforeach
        </div>
    </div>

    <div id="dashboard-loading" class="text-center p-8">
        <div class="spinner" style="border: 3px solid #f3f4f6; border-top: 3px solid #3b82f6; border-radius: 50%; width: 40px; height: 40px; animation: spin 1s linear infinite; margin: 0 auto 1rem;"></div>
        <p class="text-gray-600">Loading dashboard data...</p>
    </div>

    <div id="dashboard-content" style="display: none;">
        {{-- Within the selected period. The label follows the toggle, so the
             number and its heading can never disagree. --}}
        <div class="grid grid-cols-4 gap-4 mb-6">
            <div class="card p-4">
                <div class="text-xs text-gray-600 uppercase mb-1">
                    {{ __('kai-personalize::messages.dashboard.visitors_in_period') }}
                    <span data-period-label></span>
                </div>
                <div class="text-3xl font-bold" id="stat-visitors-period">-</div>
                <div class="text-xs text-gray-600 mt-2">
                    <span id="stat-total-visitors">-</span> {{ __('kai-personalize::messages.dashboard.total') }}
                </div>
            </div>

            <div class="card p-4">
                <div class="text-xs text-gray-600 uppercase mb-1">
                    {{ __('kai-personalize::messages.dashboard.new_visitors') }}
                    <span data-period-label></span>
                </div>
                <div class="text-3xl font-bold text-green-600" id="stat-new-period">-</div>
                <div class="text-xs text-gray-600 mt-2">
                    <span id="stat-page-views-period">-</span> {{ __('kai-personalize::messages.dashboard.page_views_in_period') }}
                </div>
            </div>

            <div class="card p-4">
                <div class="text-xs text-gray-600 uppercase mb-1">
                    {{ __('kai-personalize::messages.dashboard.sessions_in_period') }}
                    <span data-period-label></span>
                </div>
                <div class="text-3xl font-bold" id="stat-sessions-period">-</div>
                <div class="text-xs text-gray-600 mt-2">
                    <span id="stat-total-sessions">-</span> {{ __('kai-personalize::messages.dashboard.total') }}
                </div>
            </div>

            {{-- A live gauge: deliberately outside the period filter. --}}
            <div class="card p-4">
                <div class="text-xs text-gray-600 uppercase mb-1">
                    {{ __('kai-personalize::messages.dashboard.active_sessions') }}
                </div>
                <div class="text-3xl font-bold" id="stat-active-sessions">-</div>
                <div class="text-xs text-gray-600 mt-2">
                    {{ __('kai-personalize::messages.dashboard.now') }}
                </div>
            </div>
        </div>

        {{-- Configuration and rule activity --}}
        <div class="grid grid-cols-3 gap-4 mb-6">
            <div class="card p-4">
                <div class="text-xs text-gray-600 uppercase mb-1">Active Rules</div>
                <div class="text-2xl font-bold" id="stat-active-rules">-</div>
                <div class="text-xs text-gray-600 mt-2">
                    <span id="stat-total-rules">-</span> {{ __('kai-personalize::messages.dashboard.total') }}
                </div>
            </div>

            <div class="card p-4">
                <div class="text-xs text-gray-600 uppercase mb-1">API Connections</div>
                <div class="text-2xl font-bold" id="stat-active-api">-</div>
                <div class="text-xs text-gray-600 mt-2">
                    <span id="stat-total-api">-</span> {{ __('kai-personalize::messages.dashboard.configured') }}
                </div>
            </div>

            <div class="card p-4">
                <div class="text-xs text-gray-600 uppercase mb-1">
                    {{ __('kai-personalize::messages.dashboard.rule_matches') }}
                    <span data-period-label></span>
                </div>
                <div class="text-2xl font-bold" id="stat-matches-period">-</div>
                <div class="text-xs text-gray-600 mt-2">
                    <span id="stat-total-matches">-</span> {{ __('kai-personalize::messages.dashboard.total') }}
                </div>
            </div>
        </div>

        {{-- Recent Visitors --}}
        <div class="card p-0 mb-6">
            <div class="p-4 border-b">
                <h3 class="font-bold">Recent Visitors <span class="text-xs text-gray-600 font-normal" data-period-label></span></h3>
            </div>
            <div class="p-4">
                <div id="recent-visitors-table"></div>
            </div>
        </div>

        {{-- Top Pages --}}
        <div class="card p-0">
            <div class="p-4 border-b">
                <h3 class="font-bold">Top Pages <span class="text-xs text-gray-600 font-normal" data-period-label></span></h3>
            </div>
            <div class="p-4">
                <div id="top-pages-table"></div>
            </div>
        </div>

        {{-- Top Engaged Visitors --}}
        <div class="card p-0 mt-6">
            <div class="p-4 border-b">
                <h3 class="font-bold">
                    {{ __('kai-personalize::messages.dashboard.top_engaged_visitors') }}
                    <span class="text-xs text-gray-600 font-normal" data-period-label></span>
                </h3>
                <p class="text-xs text-gray-600 mt-1" id="engagement-note"></p>
            </div>
            <div class="p-4">
                <div id="engaged-visitors-table"></div>
            </div>
        </div>

        {{-- Recent Sessions --}}
        <div class="card p-0 mt-6">
            <div class="p-4 border-b">
                <h3 class="font-bold">Recent Sessions <span class="text-xs text-gray-600 font-normal" data-period-label></span></h3>
            </div>
            <div class="p-4">
                <div id="recent-sessions-table"></div>
            </div>
        </div>
    </div>
</div>
@endsection

<style>
    @keyframes spin {
        0% { transform: rotate(0deg); }
        100% { transform: rotate(360deg); }
    }
</style>

<script>
    const DATA_URL = '{{ cp_route('kai-personalize.data') }}';
    const PERIOD_LABELS = {!! json_encode(collect(['today', 'week', 'month', 'all'])
        ->mapWithKeys(fn ($p) => [$p => __('kai-personalize::messages.dashboard.period.'.$p)])) !!};
    const ENGAGEMENT_NOTES = {!! json_encode([
        'period' => __('kai-personalize::messages.dashboard.engagement_period_note'),
        'all' => __('kai-personalize::messages.dashboard.engagement_all_note'),
    ]) !!};

    let currentPeriod = 'today'
    let inFlight = null

    function markActivePeriod(period) {
        document.querySelectorAll('#period-toggle [data-period]').forEach(b => {
            const active = b.dataset.period === period
            b.classList.toggle('btn-primary', active)
            b.setAttribute('aria-pressed', String(active))
        })
    }

    function setNumber(id, value) {
        const el = document.getElementById(id)
        if (el) el.textContent = value?.toLocaleString() ?? '0'
    }

    function loadDashboardData(period = currentPeriod) {
        currentPeriod = period

        markActivePeriod(period)

        // Clicking back and forth quickly must not let a stale response win.
        if (inFlight) inFlight.abort()
        inFlight = new AbortController()

        document.getElementById('dashboard-loading').style.display = ''
        document.getElementById('dashboard-content').style.display = 'none'

        fetch(`${DATA_URL}?period=${encodeURIComponent(period)}`, { signal: inFlight.signal })
            .then(response => response.json())
            .then(data => {
                // Label from the response, not from currentPeriod: the server
                // may have fallen back to its default.
                // Opnieuw markeren: tussen de start van de fetch en dit punt
                // kan de CP het DOM hebben herbouwd. En op data.period, want
                // de server kan op zijn default zijn teruggevallen.
                markActivePeriod(data.period)

                const label = PERIOD_LABELS[data.period] ?? ''
                document.querySelectorAll('[data-period-label]').forEach(el => {
                    el.textContent = label ? `— ${label}` : ''
                })
                const note = document.getElementById('engagement-note')
                if (note) note.textContent = data.period === 'all' ? ENGAGEMENT_NOTES.all : ENGAGEMENT_NOTES.period

                if (data.stats) {
                    setNumber('stat-visitors-period', data.stats.visitors_in_period)
                    setNumber('stat-new-period', data.stats.new_in_period)
                    setNumber('stat-page-views-period', data.stats.page_views_in_period)
                    setNumber('stat-sessions-period', data.stats.sessions_in_period)
                    setNumber('stat-matches-period', data.stats.rule_matches_in_period)
                    setNumber('stat-total-visitors', data.stats.total_visitors)
                    setNumber('stat-total-sessions', data.stats.total_sessions)
                    setNumber('stat-total-matches', data.stats.total_rule_matches)
                    setNumber('stat-active-sessions', data.stats.active_sessions)
                    setNumber('stat-active-rules', data.stats.active_rules)
                    setNumber('stat-total-rules', data.stats.total_rules)
                    setNumber('stat-active-api', data.stats.active_api_connections)
                    setNumber('stat-total-api', data.stats.total_api_connections)
                }

                // Render tables
                if (data.recentVisitors) renderRecentVisitors(data.recentVisitors);
                if (data.topPages) renderTopPages(data.topPages);
                if (data.topEngagedVisitors) renderEngagedVisitors(data.topEngagedVisitors);
                if (data.recentSessions) renderRecentSessions(data.recentSessions);

                // Show content
                document.getElementById('dashboard-loading').style.display = 'none';
                document.getElementById('dashboard-content').style.display = 'block';
            })
            .catch(error => {
                if (error.name === 'AbortError') return
                console.error('Error loading dashboard data:', error);
                document.getElementById('dashboard-loading').innerHTML = '<p class="text-red-600">Error loading dashboard data: ' + error.message + '</p>';
            });
    }

    function renderRecentVisitors(visitors) {
        const container = document.getElementById('recent-visitors-table');
        if (!visitors || visitors.length === 0) {
            container.innerHTML = '<p class="text-gray-600 text-center py-4">No visitors yet</p>';
            return;
        }
        container.innerHTML = `
            <table class="data-table w-full">
                <thead>
                    <tr>
                        <th>Fingerprint</th>
                        <th>First Seen</th>
                        <th>Last Seen</th>
                        <th>Sessions</th>
                        <th>Type</th>
                    </tr>
                </thead>
                <tbody>
                    ${visitors.map(v => {
                        const visitorId = v.id ? String(v.id) : '';
                        return `
                        <tr>
                            <td>
                                <a href="/cp/kai-personalize/visitors/${visitorId}">
                                    <code class="text-xs text-blue-600 hover:underline">${v.fingerprint}</code>
                                </a>
                            </td>
                            <td class="text-xs">${v.first_seen}</td>
                            <td class="text-xs">${v.last_seen}</td>
                            <td>${v.sessions_count}</td>
                            <td>
                                <span class="badge-sm ${v.is_returning ? 'badge-info' : 'badge-success'}">
                                    ${v.is_returning ? 'Returning' : 'New'}
                                </span>
                            </td>
                        </tr>
                        `;
                    }).join('')}
                </tbody>
            </table>
        `;
    }

    function renderTopPages(pages) {
        const container = document.getElementById('top-pages-table');
        if (!pages || pages.length === 0) {
            container.innerHTML = '<p class="text-gray-600 text-center py-4">No page views yet</p>';
            return;
        }
        container.innerHTML = `
            <table class="data-table w-full">
                <thead>
                    <tr>
                        <th>Page</th>
                        <th class="text-right">Views</th>
                        <th class="text-right">Unique Visitors</th>
                    </tr>
                </thead>
                <tbody>
                    ${pages.map(p => {
                        // Generate link based on entry_slug or url_path
                        let pageLink;
                        if (p.entry_slug) {
                            pageLink = `/cp/kai-personalize/analytics/pages/${p.entry_slug}`;
                        } else {
                            pageLink = `/cp/kai-personalize/analytics/pages/detail?path=${encodeURIComponent(p.url_path || '/')}`;
                        }
                        return `
                        <tr>
                            <td>
                                <a href="${pageLink}" class="text-blue-600 hover:underline">
                                    ${p.name}
                                </a>
                            </td>
                            <td class="text-right font-bold">${p.views?.toLocaleString() ?? '0'}</td>
                            <td class="text-right">${p.unique_visitors?.toLocaleString() ?? '0'}</td>
                        </tr>
                        `;
                    }).join('')}
                </tbody>
            </table>
        `;
    }

    function renderEngagedVisitors(visitors) {
        const container = document.getElementById('engaged-visitors-table');
        if (!visitors || visitors.length === 0) {
            container.innerHTML = '<p class="text-gray-600 text-center py-4">No visitors yet</p>';
            return;
        }
        container.innerHTML = `
            <table class="data-table w-full">
                <thead>
                    <tr>
                        <th>{{ __('kai-personalize::messages.visitors.fingerprint') }}</th>
                        <th>{{ __('kai-personalize::messages.analytics.engagement_score') }}</th>
                        <th>{{ __('kai-personalize::messages.dashboard.page_views') }}</th>
                        <th>{{ __('kai-personalize::messages.dashboard.sessions') }}</th>
                        <th>{{ __('kai-personalize::messages.visitors.last_visit') }}</th>
                    </tr>
                </thead>
                <tbody>
                    ${visitors.map(v => {
                        const visitorId = v.id ? String(v.id) : '';
                        return `
                        <tr>
                            <td>
                                <a href="/cp/kai-personalize/visitors/${visitorId}">
                                    <code class="text-xs">${v.fingerprint}</code>
                                </a>
                            </td>
                            <td>
                                <span class="badge-sm ${v.score >= 70 ? 'badge-success' : (v.score >= 40 ? 'badge-info' : 'badge-warning')}">
                                    ${v.score}/100
                                </span>
                            </td>
                            <td>${v.page_views?.toLocaleString() ?? '0'}</td>
                            <td>${v.sessions}</td>
                            <td class="text-xs">${v.last_seen}</td>
                        </tr>
                        `;
                    }).join('')}
                </tbody>
            </table>
        `;
    }

    function renderRecentSessions(sessions) {
        const container = document.getElementById('recent-sessions-table');
        if (!sessions || sessions.length === 0) {
            container.innerHTML = '<p class="text-gray-600 text-center py-4">No sessions yet</p>';
            return;
        }
        container.innerHTML = `
            <table class="data-table w-full">
                <thead>
                    <tr>
                        <th>Session ID</th>
                        <th>Visitor ID</th>
                        <th>Started</th>
                        <th>Last Activity</th>
                        <th>Pages Viewed</th>
                        <th>Duration</th>
                    </tr>
                </thead>
                <tbody>
                    ${sessions.map(s => {
                        const sessionId = s.id ? String(s.id).substring(0, 8) : '...';
                        const visitorId = s.visitor_id ? String(s.visitor_id) : '';
                        const visitorIdShort = visitorId ? visitorId.substring(0, 8) : '...';
                        return `
                        <tr>
                            <td><code class="text-xs">${sessionId}...</code></td>
                            <td>
                                <a href="/cp/kai-personalize/visitors/${visitorId}">
                                    <code class="text-xs text-blue-600 hover:underline">${visitorIdShort}...</code>
                                </a>
                            </td>
                            <td class="text-xs">${s.started || '-'}</td>
                            <td class="text-xs">${s.last_activity || '-'}</td>
                            <td>${s.pages_viewed ?? 0}</td>
                            <td>${s.duration || 'N/A'}</td>
                        </tr>
                        `;
                    }).join('')}
                </tbody>
            </table>
        `;
    }

    function initDashboard() {
        // Delegated from document rather than bound to #period-toggle: the CP
        // is a Vue app and a re-render would throw away a listener bound to
        // the element itself.
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('#period-toggle [data-period]')
            if (!btn) return
            e.preventDefault()
            loadDashboardData(btn.dataset.period)
        })

        // Explicit argument: the DOMContentLoaded listener would otherwise pass
        // the Event object as the period.
        loadDashboardData('today')
    }

    // Load data when page is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initDashboard);
    } else {
        initDashboard();
    }
</script>
