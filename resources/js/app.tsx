import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';

type AdminRole = 'super_admin' | 'finance' | 'support';
type AdminUser = { id: number; name: string; email: string; role: AdminRole };
type ApiPayload = Record<string, any>;

const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

async function api<T = ApiPayload>(url: string, options: RequestInit = {}): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrf,
            ...(options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
            ...options.headers,
        },
    });
    const payload = response.headers.get('content-type')?.includes('application/json')
        ? await response.json()
        : null;
    if (!response.ok) {
        const message = payload?.message ?? 'Something went wrong. Please try again.';
        throw new Error(message);
    }

    return payload as T;
}

const money = (value) => new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', maximumFractionDigits: 2,
}).format(Number(value ?? 0));

function Login({ onLogin }: { onLogin: (user: AdminUser) => void }) {
    const [email, setEmail] = useState('admin@callforce.test');
    const [password, setPassword] = useState('password');
    const [error, setError] = useState('');
    const [loading, setLoading] = useState(false);
    const [twoFactor, setTwoFactor] = useState(false);
    const [code, setCode] = useState('');

    async function submit(event) {
        event.preventDefault();
        setLoading(true);
        setError('');
        try {
            const result = await api('/login', {
                method: 'POST',
                body: JSON.stringify({ email, password }),
            });
            if (result.two_factor_required) {
                setTwoFactor(true);
                return;
            }
            onLogin(result.user);
        } catch (reason) {
            setError(reason.message);
        } finally {
            setLoading(false);
        }
    }

    async function verify(event) {
        event.preventDefault();
        setLoading(true);
        setError('');
        try {
            const result = await api('/2fa/verify', {
                method: 'POST',
                body: JSON.stringify({ code }),
            });
            onLogin(result.user);
        } catch (reason) {
            setError(reason.message);
        } finally {
            setLoading(false);
        }
    }

    return (
        <main className="login-screen">
            <section className="login-card">
                <div className="brand-mark">cf</div>
                <p className="eyebrow">CALL FORCE AI · OPERATIONS</p>
                <h1>Welcome back</h1>
                <p className="muted">Sign in to your operations workspace.</p>
                {twoFactor ? (
                    <form onSubmit={verify} className="stack-form">
                        <label>Authenticator code<input inputMode="numeric" autoComplete="one-time-code" value={code} onChange={(event) => setCode(event.target.value)} required /></label>
                        {error && <div className="notice error">{error}</div>}
                        <button className="button primary wide" disabled={loading}>{loading ? 'Verifying…' : 'Verify code'}</button>
                    </form>
                ) : (
                    <form onSubmit={submit} className="stack-form">
                        <label>Email address<input type="email" autoComplete="username" value={email} onChange={(event) => setEmail(event.target.value)} required /></label>
                        <label>Password<input type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} required /></label>
                        {error && <div className="notice error">{error}</div>}
                        <button className="button primary wide" disabled={loading}>{loading ? 'Signing in…' : 'Sign in'}</button>
                    </form>
                )}
                <div className="demo-note"><span className="status-dot green" /> Demo account prefilled · change the role in the top-right menu</div>
            </section>
        </main>
    );
}

function App() {
    const [user, setUser] = useState<AdminUser | null>(null);
    const [checking, setChecking] = useState(true);
    const [section, setSection] = useState('Overview');
    const [data, setData] = useState<ApiPayload | null>(null);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [loading, setLoading] = useState(false);
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [featureFilter, setFeatureFilter] = useState('');
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');
    const [agentFilters, setAgentFilters] = useState<Record<string, string>>({});
    const [campaignStatus, setCampaignStatus] = useState('');
    const [financeResult, setFinanceResult] = useState('');
    const [financeOrganizationId, setFinanceOrganizationId] = useState('');
    const [orgDetail, setOrgDetail] = useState<ApiPayload | null>(null);
    const [showCreate, setShowCreate] = useState(false);
    const [editingItem, setEditingItem] = useState<ApiPayload | null>(null);

    useEffect(() => {
        api('/api/me').then((result) => setUser(result.user)).catch(() => setUser(null)).finally(() => setChecking(false));
    }, []);

    async function load(page = 1) {
        if (!user) return;
        setLoading(true);
        setError('');
        try {
            let endpoint = '/api/dashboard';
            if (section === 'Organizations') {
                const feature = featureFilter ? { [featureFilter]: '1' } : {};
                endpoint = `/api/organizations?${new URLSearchParams({ page: String(page), search, ...(statusFilter ? { status: statusFilter } : {}), ...(dateFrom ? { from: dateFrom } : {}), ...(dateTo ? { to: dateTo } : {}), ...feature })}`;
            }
            if (section === 'Agents') endpoint = `/api/agents?${new URLSearchParams({ page: String(page), ...agentFilters })}`;
            if (section === 'Packages') endpoint = '/api/packages';
            if (section === 'Finance') endpoint = `/api/finance?${new URLSearchParams({ page: String(page), ...(financeResult ? { result: financeResult } : {}), ...(financeOrganizationId ? { organization_id: financeOrganizationId } : {}), ...(dateFrom ? { from: dateFrom } : {}), ...(dateTo ? { to: dateTo } : {}) })}`;
            if (section === 'Campaigns') endpoint = `/api/campaigns?${new URLSearchParams({ page: String(page), ...(campaignStatus ? { status: campaignStatus } : {}) })}`;
            const result = await api(endpoint);
            setData(result);
        } catch (reason) {
            setError(reason.message);
        } finally {
            setLoading(false);
        }
    }

    useEffect(() => {
        load();
    }, [user, section, statusFilter, featureFilter, dateFrom, dateTo, agentFilters, campaignStatus, financeResult, financeOrganizationId]);

    useEffect(() => {
        if (!user || section !== 'Campaigns') return undefined;
        const timer = window.setInterval(() => load(), 5000);
        return () => window.clearInterval(timer);
    }, [user, section]);

    async function logout() {
        await api('/logout', { method: 'POST', body: JSON.stringify({}) });
        setUser(null);
        setData(null);
    }

    async function action(url, body = {}, method = 'POST') {
        setError('');
        setNotice('');
        try {
            await api(url, { method, body: body instanceof FormData ? body : JSON.stringify(body) });
            setNotice('Changes saved.');
            setShowCreate(false);
            setEditingItem(null);
            setOrgDetail(null);
            await load();
        } catch (reason) {
            setError(reason.message);
        }
    }

    async function startCheckout(organizationId, packageId) {
        try {
            const result = await api(`/api/organizations/${organizationId}/checkout/${packageId}`, {
                method: 'POST',
                body: JSON.stringify({}),
            });
            window.location.assign(result.checkout_url);
        } catch (reason) {
            setError(reason.message);
        }
    }

    async function setupTwoFactor() {
        try {
            const setup = await api('/api/settings/2fa/setup', { method: 'POST', body: JSON.stringify({}) });
            const message = setup.confirmed
                ? 'Two-factor authentication is already enabled.'
                : `Your 2FA secret is ${setup.secret}. Add it to your authenticator app, then enter the 6-digit code.`;
            const code = setup.confirmed ? '' : window.prompt(message);
            if (code) {
                await api('/api/settings/2fa/confirm', { method: 'POST', body: JSON.stringify({ code }) });
                setNotice('Two-factor authentication enabled.');
            }
        } catch (reason) {
            setError(reason.message);
        }
    }

    function openCreate() {
        setEditingItem(null);
        setShowCreate(true);
    }

    const isFinance = user?.role === 'finance' || user?.role === 'super_admin';
    const canManage = user?.role === 'super_admin';
    const canCampaign = user?.role === 'super_admin' || user?.role === 'support';
    const sections = [
        ['Overview', '⌂'],
        ['Organizations', '◉'],
        ['Agents', '◈'],
        ['Campaigns', '↗'],
        ['Finance', '$'],
        ['Packages', '▧'],
    ].filter(([label]) => label !== 'Finance' || isFinance);

    if (checking) return <div className="loading-screen">Loading workspace…</div>;
    if (!user) return <Login onLogin={(nextUser) => setUser(nextUser)} />;

    return (
        <div className="app-shell">
            <aside className="sidebar">
                <div className="brand"><div className="brand-mark">cf</div><div><b>call force</b><small>AI OPERATIONS</small></div></div>
                <div className="workspace-label">WORKSPACE</div>
                <nav>
                    {sections.map(([label, icon]) => (
                        <button key={label} className={`nav-item ${section === label ? 'selected' : ''}`} onClick={() => { setData(null); setSection(label); setOrgDetail(null); }}>
                            <span className="nav-icon">{icon}</span>{label}
                        </button>
                    ))}
                </nav>
                <div className="sidebar-bottom">
                    <div className="help-card"><span>Need a hand?</span><small>Visit the operations guide</small><button onClick={() => setNotice('Operations guide is included in the README.')}>Open guide <b>↗</b></button></div>
                    <div className="profile">
                        <div className="avatar">{user.name?.slice(0, 1) ?? 'A'}</div>
                        <div className="profile-text"><strong>{user.name}</strong><small>{user.role.replace('_', ' ')}</small></div>
                        <button className="icon-button" title="Sign out" onClick={logout}>⋯</button>
                    </div>
                </div>
            </aside>

            <main className="main-content">
                <header className="topbar">
                    <div className="breadcrumbs">Call Force <span>/</span> <b>{orgDetail ? orgDetail.name : section}</b></div>
                    <div className="top-actions">
                        <span className="live-indicator"><i /> SYSTEMS OPERATIONAL</span>
                        <button className="text-button" onClick={setupTwoFactor}>2FA</button>
                        <button className="icon-button" aria-label="Notifications">♧<span className="notification-dot" /></button>
                        <div className="user-role">{user.role.replace('_', ' ')}</div>
                    </div>
                </header>

                <div className="page-wrap">
                    <div className="page-heading">
                        <div><p className="eyebrow">{orgDetail ? 'ORGANIZATION PROFILE' : 'CALL FORCE AI · ADMIN'}</p><h1>{orgDetail?.name ?? section}</h1>
                            <p className="muted">{orgDetail ? 'Wallet balance, agents, and latest activity.' : headingDescription(section)}</p></div>
                        <div className="heading-actions">
                            {orgDetail && canManage && <button className="button secondary" onClick={() => { setEditingItem(orgDetail); setShowCreate(true); }}>Edit organization</button>}
                            {section === 'Organizations' && canManage && <button className="button primary" onClick={openCreate}>＋ Add organization</button>}
                            {section === 'Agents' && canManage && <button className="button primary" onClick={openCreate}>＋ Add agent</button>}
                            {section === 'Packages' && canManage && <button className="button primary" onClick={openCreate}>＋ New package</button>}
                            {section === 'Campaigns' && canCampaign && <button className="button primary" onClick={openCreate}>＋ New campaign</button>}
                            {section === 'Finance' && <a className="button secondary" href={`/api/finance/export?${new URLSearchParams({ ...(financeResult ? { result: financeResult } : {}), ...(financeOrganizationId ? { organization_id: financeOrganizationId } : {}), ...(dateFrom ? { from: dateFrom } : {}), ...(dateTo ? { to: dateTo } : {}) })}`}>↓ Export CSV</a>}
                            {section === 'Overview' && <span className="date-pill">◷ &nbsp; {new Date().toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' })}</span>}
                        </div>
                    </div>

                    {notice && <div className="notice success">{notice}<button onClick={() => setNotice('')}>×</button></div>}
                    {error && <div className="notice error">{error}<button onClick={() => setError('')}>×</button></div>}
                    {loading && <div className="loading-line" />}

                    {orgDetail ? <OrganizationDetail organization={orgDetail} onBack={() => setOrgDetail(null)} canPurchase={isFinance} onCheckout={startCheckout} /> :
                        <>
                            {section === 'Overview' && <Overview data={data} />}
                            {section === 'Organizations' && <Organizations data={data} search={search} setSearch={setSearch} status={statusFilter} setStatus={setStatusFilter} feature={featureFilter} setFeature={setFeatureFilter} dateFrom={dateFrom} setDateFrom={setDateFrom} dateTo={dateTo} setDateTo={setDateTo} onOpen={async (id) => setOrgDetail(await api(`/api/organizations/${id}`))} onAction={action} canManage={canManage} onPage={load} />}
                            {section === 'Agents' && <Agents data={data} filters={agentFilters} onFilter={setAgentFilters} onPage={load} canManage={canManage} onEdit={(item) => { setEditingItem(item); setShowCreate(true); }} />}
                            {section === 'Campaigns' && <Campaigns data={data} status={campaignStatus} setStatus={setCampaignStatus} onAction={action} canManage={canCampaign} onPage={load} />}
                            {section === 'Finance' && <Finance data={data} result={financeResult} setResult={setFinanceResult} organizationId={financeOrganizationId} setOrganizationId={setFinanceOrganizationId} dateFrom={dateFrom} setDateFrom={setDateFrom} dateTo={dateTo} setDateTo={setDateTo} onPage={load} />}
                            {section === 'Packages' && <Packages data={data} canManage={canManage} onAction={action} onEdit={(item) => { setEditingItem(item); setShowCreate(true); }} />}
                        </>}
                </div>
            </main>
            {showCreate && <CreateDialog section={section} editing={editingItem} onClose={() => { setShowCreate(false); setEditingItem(null); }} onSubmit={action} />}
        </div>
    );
}

function headingDescription(section) {
    return {
        Overview: 'A clear view of your voice operations and unit economics.',
        Organizations: 'Manage customers, product access, and wallet health.',
        Agents: 'Voice agents deployed across your customer organizations.',
        Campaigns: 'Outbound activity, progress, and campaign controls.',
        Finance: 'Call-level ledger and organization profitability.',
        Packages: 'Credit products and recent organization purchases.',
    }[section] ?? '';
}

function Metric({ label, value, note, tone, icon }) {
    return <article className="metric-card"><div className="metric-top"><span>{label}</span><span className={`metric-icon ${tone}`}>{icon}</span></div><strong>{value}</strong><small>{note}</small></article>;
}

function Overview({ data }) {
    if (!data?.organizations) return <EmptyState />;
    const maximum = Math.max(1, ...data.monthly.map((item) => Number(item.revenue)));
    return <>
        <div className="metric-grid">
            <Metric label="Active organizations" value={data.organizations.active} note={`${data.organizations.inactive} inactive`} tone="blue" icon="◉" />
            <Metric label="Active voice agents" value={data.active_agents} note="Across all organizations" tone="violet" icon="◈" />
            <Metric label="Calls this month" value={Number(data.calls_month).toLocaleString()} note="Call transactions" tone="amber" icon="↗" />
            <Metric label="Revenue this month" value={money(data.revenue)} note="Gross call revenue" tone="green" icon="$" />
        </div>
        <div className="overview-grid">
            <section className="panel chart-panel">
                <div className="panel-heading"><div><h2>Revenue &amp; cost</h2><p>Monthly comparison · last 6 months</p></div><div className="chart-legend"><span><i className="legend-revenue" /> Revenue</span><span><i className="legend-cost" /> Cost</span></div></div>
                <div className="chart-area">
                    <div className="chart-y-labels"><span>$ {Math.round(maximum).toLocaleString()}</span><span>$ {(maximum * .66).toFixed(0)}</span><span>$ {(maximum * .33).toFixed(0)}</span><span>$0</span></div>
                    <div className="bar-chart">
                        {[0, 1, 2, 3].map((line) => <div key={line} className="grid-line" style={{ top: `${line * 33.33}%` }} />)}
                        {data.monthly.map((item) => <div className="bar-group" key={item.month}><div className="bars"><span className="bar revenue" style={{ height: `${Math.max(3, Number(item.revenue) / maximum * 100)}%` }} title={`Revenue ${money(item.revenue)}`} /><span className="bar cost" style={{ height: `${Math.max(3, Number(item.cost) / maximum * 100)}%` }} title={`Cost ${money(item.cost)}`} /></div><small>{new Date(`${item.month}-02`).toLocaleDateString('en-US', { month: 'short' })}</small></div>)}
                    </div>
                </div>
                <div className="chart-foot"><span>Net profit this month</span><strong>{money(data.profit)}</strong><small>Cost {money(data.cost)}</small></div>
            </section>
            <section className="panel health-panel">
                <div className="panel-heading"><div><h2>Platform health</h2><p>Current deployment snapshot</p></div><span className="health-badge"><i /> Healthy</span></div>
                <div className="health-row"><div className="health-icon green-bg">✓</div><div><b>Voice network</b><small>All regions responding</small></div><span className="health-ok">Operational</span></div>
                <div className="health-row"><div className="health-icon purple-bg">↗</div><div><b>Campaign queue</b><small>Outbound processing ready</small></div><span className="health-ok">Operational</span></div>
                <div className="health-row"><div className="health-icon blue-bg">◌</div><div><b>Payments</b><small>Test-mode checkout enabled</small></div><span className="health-ok">Operational</span></div>
                <div className="profit-callout"><small>NET PROFIT · THIS MONTH</small><strong>{money(data.profit)}</strong><span>Revenue less direct call cost</span></div>
            </section>
        </div>
        <section className="panel table-panel">
            <div className="panel-heading"><div><h2>Recent call activity</h2><p>Latest transactions recorded in the ledger</p></div><span className="subtle-count">{data.recent_transactions.length} recent</span></div>
            <TransactionTable rows={data.recent_transactions} />
        </section>
    </>;
}

function Organizations({ data, search, setSearch, status, setStatus, feature, setFeature, dateFrom, setDateFrom, dateTo, setDateTo, onOpen, onAction, canManage, onPage }) {
    const [selected, setSelected] = useState([]);
    if (!Array.isArray(data?.data) || (data.data.length > 0 && !('agents_count' in data.data[0]))) return <EmptyState />;
    const exportQuery = new URLSearchParams({
        search,
        ...(status ? { status } : {}),
        ...(feature ? { [feature]: '1' } : {}),
        ...(dateFrom ? { from: dateFrom } : {}),
        ...(dateTo ? { to: dateTo } : {}),
    });
    return <section className="panel table-panel">
        <div className="filter-row"><div className="search-box"><span>⌕</span><input value={search} onChange={(event) => setSearch(event.target.value)} onKeyDown={(event) => event.key === 'Enter' && onPage()} placeholder="Search organizations…" /></div><select value={status} onChange={(event) => setStatus(event.target.value)}><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option></select><select value={feature} onChange={(event) => setFeature(event.target.value)}><option value="">All features</option><option value="sms_enabled">SMS enabled</option><option value="call_transfer_enabled">Call transfer</option><option value="caller_memory_enabled">Caller memory</option></select><input aria-label="Created from" type="date" value={dateFrom} onChange={(event) => setDateFrom(event.target.value)} /><input aria-label="Created to" type="date" value={dateTo} onChange={(event) => setDateTo(event.target.value)} /><button className="button secondary" onClick={() => onPage()}>Apply</button><a className="button secondary" href={`/api/organizations/export?${exportQuery}`}>↓ CSV</a><span className="spacer" /><span className="subtle-count">{data.total} organizations</span></div>
        {canManage && selected.length > 0 && <div className="bulk-row"><span>{selected.length} selected</span><button onClick={() => onAction('/api/organizations/bulk', { ids: selected, action: 'activate' })}>Activate</button><button onClick={() => onAction('/api/organizations/bulk', { ids: selected, action: 'deactivate' })}>Deactivate</button><button className="danger-text" onClick={() => onAction('/api/organizations/bulk', { ids: selected, action: 'delete' })}>Soft delete</button></div>}
        <table><thead><tr>{canManage && <th><input type="checkbox" aria-label="Select all organizations" checked={data.data.length > 0 && data.data.every((org) => selected.includes(org.id))} onChange={(event) => setSelected(event.target.checked ? data.data.map((org) => org.id) : [])} /></th>}<th>ORGANIZATION</th><th>INDUSTRY</th><th>AGENTS</th><th>FEATURES</th><th>WALLET</th><th>STATUS</th><th /></tr></thead><tbody>
            {data.data.map((org) => <tr key={org.id}>{canManage && <td><input type="checkbox" aria-label={`Select ${org.name}`} checked={selected.includes(org.id)} onChange={(event) => setSelected((current) => event.target.checked ? [...current, org.id] : current.filter((id) => id !== org.id))} /></td>}<td><button className="org-link" onClick={() => onOpen(org.id)}><span className="org-avatar">{org.name.slice(0, 1)}</span><span><b>{org.name}</b><small>{org.email}</small></span></button></td><td>{org.industry ?? '—'}</td><td>{org.agents_count}</td><td className="feature-tags">{org.sms_enabled && <span>SMS</span>}{org.call_transfer_enabled && <span>Transfer</span>}{org.caller_memory_enabled && <span>Memory</span>}</td><td className="money-cell">{money(org.wallet_balance)}</td><td><StatusBadge status={org.status} /></td><td>{canManage && <button className="text-button" onClick={() => onAction(`/api/organizations/${org.id}`, { status: org.status === 'active' ? 'inactive' : 'active' }, 'PATCH')}>{org.status === 'active' ? 'Deactivate' : 'Activate'}</button>}</td></tr>)}
        </tbody></table>
        {data.data.length === 0 && <EmptyState title="No organizations found" />}
        <Pagination data={data} onPage={onPage} />
    </section>;
}

function OrganizationDetail({ organization, onBack, canPurchase, onCheckout }) {
    const [packages, setPackages] = useState([]);
    const [packageId, setPackageId] = useState('');
    useEffect(() => { api('/api/packages').then((result) => setPackages(result.packages.filter((item) => item.active))).catch(() => {}); }, []);
    return <><button className="back-button" onClick={onBack}>← Back to organizations</button><div className="metric-grid compact"><Metric label="Wallet balance" value={money(organization.wallet_balance)} note="Available credits" tone="green" icon="$" /><Metric label="Voice agents" value={organization.agents.length} note="Assigned to this organization" tone="violet" icon="◈" /><Metric label="Status" value={organization.status} note={organization.industry ?? 'No industry set'} tone="blue" icon="◉" /></div>
        {canPurchase && <section className="panel filter-row purchase-row"><div><b>Top up credits</b><small className="muted">Hosted Stripe test checkout</small></div><span className="spacer" /><select aria-label="Credit package" value={packageId} onChange={(event) => setPackageId(event.target.value)}><option value="">Choose a package</option>{packages.map((item) => <option key={item.id} value={item.id}>{item.name} · {money(item.price)}</option>)}</select><button className="button primary" disabled={!packageId} onClick={() => onCheckout(organization.id, packageId)}>Buy credits</button></section>}
        <div className="overview-grid detail-grid"><section className="panel table-panel"><div className="panel-heading"><div><h2>Agents</h2><p>Organization voice fleet</p></div></div><table><thead><tr><th>NAME</th><th>DIRECTION</th><th>TYPE</th><th>STATUS</th></tr></thead><tbody>{organization.agents.map((agent) => <tr key={agent.id}><td><b>{agent.name}</b></td><td>{agent.direction}</td><td>{agent.call_type.toUpperCase()}</td><td><StatusBadge status={agent.status} /></td></tr>)}</tbody></table></section>
        <section className="panel table-panel"><div className="panel-heading"><div><h2>Latest transactions</h2><p>Call-level organization activity</p></div></div><TransactionTable rows={organization.transactions} compact /></section></div></>;
}

function Agents({ data, filters, onFilter, onPage, canManage, onEdit }) {
    const [organizations, setOrganizations] = useState([]);
    useEffect(() => { api('/api/organizations?per_page=100').then((result) => setOrganizations(result.data)).catch(() => setOrganizations([])); }, []);
    if (!Array.isArray(data?.data) || (data.data.length > 0 && !('call_type' in data.data[0]))) return <EmptyState />;
    const updateFilter = (key, value) => onFilter((current) => ({ ...current, [key]: value }));
    return <section className="panel table-panel"><div className="filter-row"><span className="subtle-count">{data.total} deployed agents</span><span className="spacer" /><select aria-label="Organization" value={filters.organization_id ?? ''} onChange={(event) => updateFilter('organization_id', event.target.value)}><option value="">All organizations</option>{organizations.map((org) => <option value={org.id} key={org.id}>{org.name}</option>)}</select><select aria-label="Agent status" value={filters.status ?? ''} onChange={(event) => updateFilter('status', event.target.value)}><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option></select><select aria-label="Agent direction" value={filters.direction ?? ''} onChange={(event) => updateFilter('direction', event.target.value)}><option value="">All directions</option><option value="inbound">Inbound</option><option value="outbound">Outbound</option><option value="both">Both</option></select><select aria-label="Call type" value={filters.call_type ?? ''} onChange={(event) => updateFilter('call_type', event.target.value)}><option value="">All types</option><option value="sip">SIP</option><option value="web">Web</option></select></div><table><thead><tr><th>AGENT</th><th>ORGANIZATION</th><th>PHONE</th><th>VOICE</th><th>DIRECTION</th><th>TYPE</th><th>STATUS</th>{canManage && <th />}</tr></thead><tbody>{data.data.map((agent) => <tr key={agent.id}><td><span className="org-link"><span className="agent-avatar">◈</span><b>{agent.name}</b></span></td><td>{agent.organization?.name}</td><td>{agent.phone_number}</td><td>{agent.voice}</td><td>{agent.direction}</td><td><span className="type-pill">{agent.call_type.toUpperCase()}</span></td><td><StatusBadge status={agent.status} /></td>{canManage && <td><button className="text-button" onClick={() => onEdit(agent)}>Edit</button></td>}</tr>)}</tbody></table><Pagination data={data} onPage={onPage} /></section>;
}

function Campaigns({ data, status, setStatus, onAction, canManage, onPage }) {
    if (!Array.isArray(data?.data) || (data.data.length > 0 && !('contacts_count' in data.data[0]))) return <EmptyState />;
    return <section className="panel table-panel"><div className="filter-row"><span className="subtle-count">{data.total} campaigns</span><span className="spacer" /><select aria-label="Campaign status" value={status} onChange={(event) => setStatus(event.target.value)}><option value="">All statuses</option>{['queued', 'running', 'paused', 'completed', 'stopped'].map((item) => <option key={item} value={item}>{item}</option>)}</select><button className="button secondary" onClick={() => onPage()}>Refresh</button></div><table><thead><tr><th>CAMPAIGN</th><th>ORGANIZATION</th><th>PROGRESS</th><th>STATUS</th><th>CREATED</th><th>CONTROLS</th><th /></tr></thead><tbody>{data.data.map((campaign) => {    const done = campaign.finished_count ?? 0; const percent = campaign.contacts_count ? Math.round(done / campaign.contacts_count * 100) : 0; return <tr key={campaign.id}><td><b>{campaign.name}</b><small>{campaign.agent?.name ?? `Agent #${campaign.agent_id}`} · {campaign.outbound_number}</small></td><td>{campaign.organization?.name ?? `Org #${campaign.organization_id}`}</td><td><div className="progress-cell"><div className="progress-track"><span style={{ width: `${percent}%` }} /></div><small>{done} / {campaign.contacts_count}</small></div></td><td><StatusBadge status={campaign.status} /></td><td>{new Date(campaign.created_at).toLocaleDateString()}</td><td className="campaign-controls">{canManage && campaign.status !== 'paused' && ['queued', 'running'].includes(campaign.status) && <button onClick={() => onAction(`/api/campaigns/${campaign.id}/pause`)}>Pause</button>}{canManage && campaign.status === 'paused' && <button onClick={() => onAction(`/api/campaigns/${campaign.id}/resume`)}>Resume</button>}{canManage && ['queued', 'running', 'paused'].includes(campaign.status) && <button className="danger-text" onClick={() => onAction(`/api/campaigns/${campaign.id}/stop`)}>Stop</button>}</td><td><a className="text-button" href={`/api/campaigns/${campaign.id}/report`}>CSV</a> <a className="text-button" href={`/api/campaigns/${campaign.id}/report?format=xlsx`}>XLSX</a></td></tr>;})}</tbody></table><Pagination data={data} onPage={onPage} /></section>;
}

function Finance({ data, result, setResult, organizationId, setOrganizationId, dateFrom, setDateFrom, dateTo, setDateTo, onPage }) {
    const [organizations, setOrganizations] = useState([]);
    useEffect(() => { api('/api/organizations?per_page=100').then((response) => setOrganizations(response.data)).catch(() => setOrganizations([])); }, []);
    if (!data?.totals) return <EmptyState />;
    return <>
        <div className="metric-grid three">
            <Metric label="Revenue" value={money(data.totals.revenue)} note={`${data.totals.calls} calls in view`} tone="green" icon="$" />
            <Metric label="Direct call cost" value={money(data.totals.cost)} note="Voice network and delivery" tone="amber" icon="↘" />
            <Metric label="Profit / loss" value={money(data.totals.profit)} note={Number(data.totals.profit) >= 0 ? 'Positive contribution' : 'Below cost'} tone="blue" icon="∑" />
        </div>
        <section className="panel table-panel"><div className="filter-row"><div><h2>Organization margins</h2><small className="muted">Profit divided by revenue</small></div><span className="spacer" /><select aria-label="Finance organization" value={organizationId} onChange={(event) => setOrganizationId(event.target.value)}><option value="">All organizations</option>{organizations.map((organization) => <option key={organization.id} value={organization.id}>{organization.name}</option>)}</select><select value={result} onChange={(event) => setResult(event.target.value)}><option value="">All results</option><option value="profit">Profit only</option><option value="loss">Loss only</option></select><input aria-label="Finance from date" type="date" value={dateFrom} onChange={(event) => setDateFrom(event.target.value)} /><input aria-label="Finance to date" type="date" value={dateTo} onChange={(event) => setDateTo(event.target.value)} /></div><table><thead><tr><th>ORGANIZATION</th><th>REVENUE</th><th>COST</th><th>PROFIT / LOSS</th><th>MARGIN</th></tr></thead><tbody>{data.organizations.map((org) => <tr key={org.id}><td><b>{org.name}</b></td><td>{money(org.revenue)}</td><td>{money(org.cost)}</td><td className={Number(org.profit) >= 0 ? 'positive' : 'negative'}>{money(org.profit)}</td><td><span className="margin-pill">{org.margin}%</span></td></tr>)}</tbody></table></section>
        <section className="panel table-panel"><div className="panel-heading"><div><h2>Call ledger</h2><p>Per-call cost and revenue detail</p></div></div><TransactionTable rows={data.transactions.data} /><Pagination data={data.transactions} onPage={onPage} /></section>
    </>;
}

function Packages({ data, canManage, onAction, onEdit }) {
    if (!Array.isArray(data?.packages)) return <EmptyState />;
    return <><div className="package-grid">{data.packages.map((item, index) => <article className="package-card" key={item.id}><div className={`package-symbol symbol-${index % 3}`}>✦</div><div className="package-price">{money(item.price)}<small> one-time</small></div><h3>{item.name}</h3><p>{Number(item.credits).toLocaleString()} voice credits</p><span className={`package-state ${item.active ? 'active' : ''}`}>{item.active ? 'Available' : 'Archived'}</span>{canManage && <div className="package-actions"><button className="text-button" onClick={() => onEdit(item)}>Edit</button><button className="text-button" onClick={() => onAction(`/api/packages/${item.id}`, { active: !item.active }, 'PATCH')}>{item.active ? 'Archive' : 'Activate'}</button></div>}</article>)}</div><section className="panel table-panel"><div className="panel-heading"><div><h2>Recent purchases</h2><p>Checkout history by organization</p></div></div><table><thead><tr><th>ORGANIZATION</th><th>PACKAGE</th><th>CREDITS</th><th>AMOUNT</th><th>STATUS</th><th>DATE</th></tr></thead><tbody>{data.purchases.map((purchase) => <tr key={purchase.id}><td>{purchase.organization_name}</td><td>{purchase.package_name}</td><td>{Number(purchase.credits).toLocaleString()}</td><td>{money(purchase.amount)}</td><td><StatusBadge status={purchase.status} /></td><td>{new Date(purchase.created_at).toLocaleDateString()}</td></tr>)}</tbody></table>{data.purchases.length === 0 && <EmptyState title="No purchases yet" />}</section></>;
}

function TransactionTable({ rows = [], compact = false }) {
    return <table><thead><tr><th>ORGANIZATION</th><th>AGENT</th>{!compact && <th>DATE</th>}<th>COST</th><th>REVENUE</th><th>PROFIT</th></tr></thead><tbody>{rows.map((row) => <tr key={row.id}><td><b>{row.organization?.name ?? `Org #${row.organization_id}`}</b></td><td>{row.agent?.name ?? '—'}</td>{!compact && <td>{new Date(row.created_at).toLocaleDateString()}</td>}<td>{money(row.cost)}</td><td>{money(row.revenue)}</td><td className={Number(row.profit) >= 0 ? 'positive' : 'negative'}>{money(row.profit)}</td></tr>)}</tbody></table>;
}

function StatusBadge({ status }) {
    const kind = ['active', 'ended', 'completed', 'paid'].includes(status) ? 'green' : ['paused', 'queued', 'pending', 'running'].includes(status) ? 'amber' : ['inactive', 'stopped', 'failed', 'declined', 'cancelled'].includes(status) ? 'gray' : 'blue';
    return <span className={`status-badge ${kind}`}><i />{status?.replace('_', ' ')}</span>;
}

function Pagination({ data, onPage }) {
    if (!data || !data.last_page || data.last_page < 2) return null;
    return <div className="pagination"><span>Page {data.current_page} of {data.last_page}</span><div><button disabled={data.current_page <= 1} onClick={() => onPage(data.current_page - 1)}>← Previous</button><button disabled={data.current_page >= data.last_page} onClick={() => onPage(data.current_page + 1)}>Next →</button></div></div>;
}

function CreateDialog({ section, editing, onClose, onSubmit }) {
    const [orgs, setOrgs] = useState([]);
    useEffect(() => { api('/api/organizations?status=active&per_page=100').then((result) => setOrgs(result.data)).catch(() => {}); }, []);
    const [agents, setAgents] = useState([]);
    const [values, setValues] = useState(() => ({
        name: '', email: '', industry: '', organization_id: '', agent_id: '',
        phone_number: '', voice: 'Nova', languages: 'English,Hindi', direction: 'outbound',
        call_type: 'web', status: 'active', transfer_enabled: false, transfer_number: '',
        price: '', credits: '', active: true, outbound_number: '+14155550199', concurrency_limit: 3,
        ...editing,
        ...(Array.isArray(editing?.languages) ? { languages: editing.languages.join(',') } : {}),
    }));
    const [file, setFile] = useState(null);
    useEffect(() => {
        if (!values.organization_id || !['Agents', 'Campaigns'].includes(section)) {
            setAgents([]);
            return;
        }
        api(`/api/agents?organization_id=${values.organization_id}&status=active`)
            .then((result) => setAgents(result.data))
            .catch(() => setAgents([]));
    }, [section, values.organization_id]);
    const update = (key, value) => setValues((current) => ({ ...current, [key]: value }));
    async function submit(event) {
        event.preventDefault();
        if (section === 'Campaigns') {
            const body = new FormData();
            Object.entries(values).forEach(([key, value]) => body.append(key, String(value)));
            if (file) body.append('contacts_file', file);
            await onSubmit('/api/campaigns', body);
        } else if (section === 'Agents') {
            await onSubmit(editing ? `/api/agents/${editing.id}` : '/api/agents', {
                organization_id: Number(values.organization_id),
                name: values.name,
                phone_number: values.phone_number,
                voice: values.voice,
                languages: values.languages.split(',').map((item) => item.trim()).filter(Boolean),
                direction: values.direction,
                call_type: values.call_type,
                status: values.status,
                transfer_enabled: values.transfer_enabled,
                transfer_number: values.transfer_number,
            }, editing ? 'PATCH' : 'POST');
        } else if (section === 'Packages') {
            await onSubmit(editing ? `/api/packages/${editing.id}` : '/api/packages', {
                name: values.name, price: Number(values.price), credits: Number(values.credits), active: values.active,
            }, editing ? 'PATCH' : 'POST');
        } else {
            await onSubmit(editing ? `/api/organizations/${editing.id}` : '/api/organizations', {
                name: values.name, email: values.email, industry: values.industry,
                sms_enabled: values.sms_enabled, call_transfer_enabled: values.call_transfer_enabled,
                caller_memory_enabled: values.caller_memory_enabled,
            }, editing ? 'PATCH' : 'POST');
        }
    }
    return <div className="modal-backdrop" onMouseDown={(event) => event.target === event.currentTarget && onClose()}><section className="modal-card"><div className="modal-heading"><div><p className="eyebrow">{editing ? 'UPDATE RECORD' : 'CREATE NEW'}</p><h2>{section === 'Campaigns' ? 'Outbound campaign' : section === 'Agents' ? 'Voice agent' : section === 'Packages' ? 'Credit package' : 'Organization'}</h2></div><button className="icon-button" onClick={onClose}>×</button></div>
        <form className="stack-form" onSubmit={submit}>
            <label>Name<input value={values.name} onChange={(event) => update('name', event.target.value)} required /></label>
            {section === 'Organizations' && <><label>Contact email<input type="email" value={values.email} onChange={(event) => update('email', event.target.value)} /></label><label>Industry<input value={values.industry} onChange={(event) => update('industry', event.target.value)} /></label><div className="checkbox-row">{[['sms_enabled', 'SMS'], ['call_transfer_enabled', 'Call transfer'], ['caller_memory_enabled', 'Caller memory']].map(([key, text]) => <label key={key}><input type="checkbox" checked={values[key] ?? false} onChange={(event) => update(key, event.target.checked)} /> {text}</label>)}</div></>}
            {section === 'Agents' && <><label>Organization<select required value={values.organization_id} onChange={(event) => update('organization_id', event.target.value)}><option value="">Choose organization</option>{orgs.map((org) => <option value={org.id} key={org.id}>{org.name}</option>)}</select></label><label>Phone number<input value={values.phone_number ?? ''} onChange={(event) => update('phone_number', event.target.value)} /></label><div className="form-grid"><label>Voice<input value={values.voice} onChange={(event) => update('voice', event.target.value)} required /></label><label>Languages<input value={values.languages} onChange={(event) => update('languages', event.target.value)} /></label><label>Direction<select value={values.direction} onChange={(event) => update('direction', event.target.value)}><option>outbound</option><option>inbound</option><option>both</option></select></label><label>Call type<select value={values.call_type} onChange={(event) => update('call_type', event.target.value)}><option>web</option><option>sip</option></select></label><label>Status<select value={values.status} onChange={(event) => update('status', event.target.value)}><option>active</option><option>inactive</option></select></label></div><label className="checkbox-label"><input type="checkbox" checked={values.transfer_enabled} onChange={(event) => update('transfer_enabled', event.target.checked)} /> Enable call transfer</label>{values.transfer_enabled && <label>Transfer number<input value={values.transfer_number ?? ''} onChange={(event) => update('transfer_number', event.target.value)} /></label>}</>}
            {section === 'Packages' && <><div className="form-grid"><label>Price (USD)<input type="number" min="1" step="0.01" value={values.price} onChange={(event) => update('price', event.target.value)} required /></label><label>Credits<input type="number" min="1" value={values.credits} onChange={(event) => update('credits', event.target.value)} required /></label></div>{editing && <label className="checkbox-label"><input type="checkbox" checked={values.active} onChange={(event) => update('active', event.target.checked)} /> Package is available</label>}</>}
            {section === 'Campaigns' && <><label>Organization<select required value={values.organization_id} onChange={(event) => update('organization_id', event.target.value)}><option value="">Choose organization</option>{orgs.map((org) => <option value={org.id} key={org.id}>{org.name}</option>)}</select></label><label>Agent<select required value={values.agent_id} onChange={(event) => update('agent_id', event.target.value)}><option value="">Choose active agent</option>{agents.map((agent) => <option value={agent.id} key={agent.id}>{agent.name} · #{agent.id}</option>)}</select></label><label>Outbound number (E.164)<input value={values.outbound_number} onChange={(event) => update('outbound_number', event.target.value)} required /></label><label>Contact list CSV or XLSX<input type="file" accept=".csv,.txt,.xlsx" onChange={(event) => setFile(event.target.files?.[0] ?? null)} required /><small className="muted">Include a phone column; optional name, context and custom columns.</small></label><label>Concurrency limit<input type="number" min="1" max="20" value={values.concurrency_limit} onChange={(event) => update('concurrency_limit', Number(event.target.value))} /></label></>}
            <div className="modal-actions"><button type="button" className="button secondary" onClick={onClose}>Cancel</button><button className="button primary">{editing ? 'Save changes' : `Create ${section === 'Organizations' ? 'organization' : section === 'Agents' ? 'agent' : section === 'Campaigns' ? 'campaign' : 'package'}`}</button></div>
        </form></section></div>;
}

function EmptyState({ title = 'Loading data…' }) {
    return <div className="empty-state"><span>◌</span><p>{title}</p></div>;
}

createRoot(document.getElementById('app')).render(<App />);
