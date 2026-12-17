import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM, VirtualConsole } from 'jsdom';

const manifest = JSON.parse(readFileSync(new URL('../../public/build/manifest.json', import.meta.url), 'utf8'));
const assets = entry => [entry.file, ...(entry.css || [])];
const appEntry = manifest['resources/js/app.js'];
const cssFiles = [...new Set([...assets(manifest['resources/css/app.css']), ...assets(appEntry)].filter(file => file.endsWith('.css')))];
const productionScript = readFileSync(new URL(`../../public/build/${appEntry.file}`, import.meta.url), 'utf8');
const styles = cssFiles.map(file => readFileSync(new URL(`../../public/build/${file}`, import.meta.url), 'utf8')).join('\n');
const themeScript = readFileSync(new URL('../../resources/views/components/theme-init.blade.php', import.meta.url), 'utf8').replace(/^\s*<script>\s*|\s*<\/script>\s*$/g, '');
const phase12Source = readFileSync(new URL('../../resources/js/binaaklatan-phase12.js', import.meta.url), 'utf8');
const phase14Source = readFileSync(new URL('../../resources/css/phase14.css', import.meta.url), 'utf8');
const appCssSource = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
const material = { id: 'BY-PROD', title: 'Community archive', description: 'A contributor-created source record.', category: 'Archives', author: 'Maria Santos', ownerId: 'demo-contributor', date: '2026-10-27', status: 'Approved', fileType: 'PDF', fileName: 'archive.pdf' };

test('built Vite bundle renders real page content visibly in both themes', () => {
    const pages = [
        ['home', 'visitor', '.hero'], ['repository', 'visitor', '.material-card'], ['material', 'visitor', '.meta-list'],
        ['about', 'visitor', 'h1'], ['help', 'visitor', 'h1'], ['admin-dashboard', 'admin', '.stat-card'],
        ['contributor-dashboard', 'contributor', '.stat-card'], ['upload', 'contributor', '#submission-form'],
        ['profile', 'visitor', '#profile-form'], ['account-settings', 'visitor', '#account-settings-form'],
        ['notifications', 'visitor', '.empty-state'],
    ];

    for (const theme of ['light', 'dark']) for (const [page, role, expected] of pages) {
        const errors = [];
        const virtualConsole = new VirtualConsole();
        virtualConsole.on('jsdomError', error => { if (!error.message.includes('navigation')) errors.push(error.message); });
        const dom = new JSDOM(`<html><head><style>${styles}</style></head><body data-page="${page}" data-item-id="${material.id}"><span class="brand-name"></span><span class="brand-sub"></span><span class="footer-title">BinaAklatan</span><span id="role-label"></span><span id="nav-avatar"></span><span id="notification-count"></span><div id="notification-preview"></div><main class="container binaaklatan-main" id="app-content"></main><div id="toast-host"></div><div id="confirm-modal" class="modal"><div class="modal-dialog"><div class="modal-content"><p id="confirm-message"></p><button id="confirm-action"></button></div></div></div></body></html>`, { url: 'http://localhost/', runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole });
        const { window } = dom;
        window.localStorage.setItem('binaaklatan.role', role);
        window.localStorage.setItem('binaaklatan.theme', theme);
        window.localStorage.setItem('binaaklatan.demo.v1', JSON.stringify({ materials: [material], categories: ['Archives'], accountPreferences: { theme, notifications: { submission: true, decisions: true, announcements: true } } }));
        window.eval(themeScript);
        try { window.eval(productionScript); } catch (error) { errors.push(error.stack || String(error)); }

        const content = window.document.querySelector('#app-content');
        const expectedContent = content.querySelector(expected);
        assert.ok(content.textContent.trim(), `${theme} ${page}: content is empty`);
        assert.ok(expectedContent, `${theme} ${page}: expected ${expected} in rendered content`);
        if (page === 'home') assert.ok(content.textContent.includes('LEARNING RESOURCES') && content.textContent.includes('SHARED LEARNING'), `${theme} home: readable hero kicker`);
        const style = window.getComputedStyle(expectedContent);
        assert.notEqual(style.display, 'none', `${theme} ${page}: rendered content is display:none`);
        assert.notEqual(style.visibility, 'hidden', `${theme} ${page}: rendered content is hidden`);
        assert.notEqual(style.opacity, '0', `${theme} ${page}: rendered content is transparent`);
        assert.equal(window.document.documentElement.getAttribute('data-bs-theme'), theme, `${page}: theme root`);
        assert.deepEqual(errors, [], `${theme} ${page}: runtime errors`);
        dom.window.close();
    }
});

test('live repository renderer uses only Laravel database payload', () => {
    const record = { id: 912, title: 'MariaDB Visible Resource', description: 'Database record body', status: 'Approved', has_file: false, published_at: '2026-10-27T00:00:00Z', created_at: '2026-10-27T00:00:00Z', contributor: { name: 'DB Contributor' }, curriculum: null, material_type: null, subjects: [{ name: 'Science' }], grade_levels: [{ name: 'Grade 6' }] };
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="repository"><main id="app-content"></main><div id="toast-host"></div></body></html>`, { url: 'http://localhost/repository?q=MariaDB', runScripts: 'outside-only' });
    dom.window.BinaAklatanBackend = { kind: 'repository', materials: { data: [record], total: 1, current_page: 1, last_page: 1 }, subjects: [{ id: 1, name: 'Science' }], grade_levels: [], curricula: [], material_types: [], tracks: [], strands: [], categories: [] };
    dom.window.BinaAklatanAuth = null;
    dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [{ id: 1, title: 'Local fake record', status: 'Approved' }], role: () => 'visitor', preferences: () => ({}) };
    dom.window.eval(productionScript);
    const content = dom.window.document.querySelector('#app-content').textContent;
    assert.match(content, /MariaDB Visible Resource/);
    assert.doesNotMatch(content, /Local fake record/);
    assert.equal(dom.window.document.querySelector('.cover-category'), null, 'missing material type does not render a placeholder badge');
    assert.equal(dom.window.document.querySelector('.file-chip'), null, 'missing curriculum does not render an Unspecified chip');
    assert.match(dom.window.document.querySelector('form[method="GET"]').outerHTML, /name="subject"/);
    dom.window.close();
});

test('percentage badge appears only for currently auto-approved database materials', () => {
    const records = [
        { id: 920, title: 'Automated approval', description: 'Public resource', status: 'Approved', auto_review_outcome: 'auto_approved', auto_review_score: 86.4, created_at: '2026-12-08T00:00:00Z', contributor: { name: 'Contributor' }, subjects: [], grade_levels: [] },
        { id: 921, title: 'Manual approval', description: 'Public resource', status: 'Approved', auto_review_outcome: null, auto_review_score: null, created_at: '2026-12-08T00:00:00Z', contributor: { name: 'Contributor' }, subjects: [], grade_levels: [] },
        { id: 922, title: 'Pending assessment', description: 'Pending resource', status: 'Pending', auto_review_outcome: 'manual_queue', auto_review_score: 55, created_at: '2026-12-08T00:00:00Z', contributor: { name: 'Contributor' }, subjects: [], grade_levels: [] },
        { id: 923, title: 'Auto rejection', description: 'Rejected resource', status: 'Rejected', auto_review_outcome: 'auto_rejected', auto_review_score: 22, created_at: '2026-12-08T00:00:00Z', contributor: { name: 'Contributor' }, subjects: [], grade_levels: [] },
    ];
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="repository"><main id="app-content"></main></body></html>`, { url: 'http://localhost/repository', runScripts: 'outside-only' });
    dom.window.BinaAklatanBackend = { kind: 'repository', materials: { data: records, total: records.length, current_page: 1, last_page: 1 }, subjects: [], grade_levels: [], curricula: [], material_types: [], tracks: [], strands: [], categories: [] };
    dom.window.BinaAklatanAuth = null;
    dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], role: () => 'visitor', preferences: () => ({}) };
    dom.window.eval(productionScript);
    const badges = [...dom.window.document.querySelectorAll('.material-card-title .badge')];
    assert.equal(badges.length, 1);
    assert.equal(badges[0].textContent.trim(), 'Auto-approved · 86%');
    assert.equal(dom.window.document.querySelectorAll('.material-card-title').length, 4);
    dom.window.close();
});

test('auto-approved percentage badge is present in contributor detail, admin review, and management rows', () => {
    const material = {
        id: 925, title: 'Validated high-school resource', description: 'Curriculum-aligned science resource.',
        attachment_type: 'instructional_material', status: 'Approved', auto_review_outcome: 'auto_approved',
        auto_review_score: 91, auto_review_matched_keywords: ['science'], auto_review_missing_keywords: [],
        auto_review_breakdown: { keyword_coverage: { label: 'Keyword coverage', score: 100, weight: 25, weighted_score: 25 } },
        created_at: '2026-12-08T00:00:00Z', published_at: '2026-12-08T00:00:00Z',
        contributor: { name: 'Contributor' }, category: { name: 'Curricular' }, subjects: [], grade_levels: [], reviews: [], attachments: [],
    };
    const render = (page, role, backend, url) => {
        const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="${page}"><main id="app-content"></main><div id="toast-host"></div><div id="confirm-modal"><div id="confirm-message"></div><button id="confirm-action"></button></div></body></html>`, { url, runScripts: 'outside-only' });
        dom.window.BinaAklatanAuth = { id: 1, name: 'Test User', role };
        dom.window.BinaAklatanBackend = backend;
        dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], users: () => [], role: () => role, currentProfile: () => ({ name: 'Test User' }), preferences: () => ({ theme: 'light', notifications: {} }) };
        dom.window.eval(themeScript);
        dom.window.eval(productionScript);
        return dom;
    };
    const contributor = render('submission-detail', 'contributor', { kind: 'material', material, contributor_view: true, auto_review_history: [] }, 'http://localhost/contributor/submissions/925');
    assert.equal(contributor.window.document.querySelector('.workspace-content h2 .badge')?.textContent.trim(), 'Auto-approved · 91%');
    assert.match(contributor.window.document.querySelector('#app-content').textContent, /Automated assessment/);
    contributor.window.close();

    const adminReview = render('review', 'admin', { kind: 'material', material, transitions: ['Pending', 'Rejected'], auto_review_history: [] }, 'http://localhost/admin/review/925');
    assert.equal(adminReview.window.document.querySelector('[data-review-details-panel] h2 .badge')?.textContent.trim(), 'Auto-approved · 91%');
    adminReview.window.close();

    const manage = render('manage-materials', 'admin', { kind: 'records', materials: { data: [material], current_page: 1, last_page: 1, total: 1 }, categories: [], curricula: [], subjects: [], grade_levels: [], contributors: [], material_types: [], tracks: [], strands: [] }, 'http://localhost/admin/materials');
    assert.equal(manage.window.document.querySelector('tbody .badge')?.textContent.trim(), 'Auto-approved · 91%');
    manage.window.close();
});

test('admin automated review settings and score logs render database-backed controls and evidence', () => {
    const render = (page, backend, url) => {
        const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="${page}"><main id="app-content"></main><div id="toast-host"></div><div id="confirm-modal"><div id="confirm-message"></div><button id="confirm-action"></button></div></body></html>`, { url, runScripts: 'outside-only' });
        dom.window.BinaAklatanAuth = { id: 1, name: 'Admin', role: 'admin' };
        dom.window.BinaAklatanBackend = backend;
        dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], users: () => [], role: () => 'admin', currentProfile: () => ({ name: 'Admin' }), preferences: () => ({ theme: 'light', notifications: {} }) };
        dom.window.eval(themeScript);
        dom.window.eval(productionScript);
        return dom;
    };
    const weights = { curriculum_alignment: 15, subject_grade_alignment: 25, keyword_coverage: 25, instructional_structure: 15, metadata_completeness: 15, readable_text: 5 };
    const labels = Object.fromEntries(Object.keys(weights).map(key => [key, key]));
    const settings = render('system-settings', { kind: 'auto-review-settings', settings: { approval_threshold: 80, rejection_threshold: 40, auto_reject_enabled: true, weights, weight_labels: labels, keywords: '' } }, 'http://localhost/admin/system-settings');
    const form = settings.window.document.querySelector('#system-settings-form');
    assert.equal(form.getAttribute('method'), 'POST');
    assert.equal(form.querySelectorAll('[name^="weights["]').length, 6);
    assert.equal(form.querySelector('[name="auto_reject_enabled"][type="checkbox"]').checked, true);
    const submit = new settings.window.Event('submit', { bubbles: true, cancelable: true });
    form.dispatchEvent(submit);
    assert.equal(submit.defaultPrevented, false, 'the real admin settings form must submit to Laravel');
    settings.window.close();

    const logs = render('auto-approval-logs', { kind: 'auto-review-logs', outcomes: ['auto_approved', 'manual_queue', 'auto_rejected'], logs: { data: [{ id: 1, outcome: 'auto_rejected', title: 'Low score material', resource_url: '/admin/review/55', score: 22, thresholds: { approval: 80, rejection: 40, auto_reject_enabled: true }, matched_keywords: ['science'], missing_keywords: ['ecosystems'], breakdown: { keyword_coverage: { label: 'Keyword coverage', score: 25, weight: 25, weighted_score: 6.25 } }, reason: 'Score below threshold', created_at: '2026-12-08T00:00:00Z' }], current_page: 1, last_page: 1, total: 1 } }, 'http://localhost/admin/auto-approval-logs?outcome=auto_rejected');
    assert.match(logs.window.document.querySelector('#app-content').textContent, /Auto-Approval Logs/);
    assert.match(logs.window.document.querySelector('#app-content').textContent, /22\.00%/);
    assert.match(logs.window.document.querySelector('#app-content').textContent, /ecosystems/);
    assert.equal(logs.window.document.querySelector('#auto-outcome-filter').value, 'auto_rejected');
    assert.equal(logs.window.document.querySelector('a[href="/admin/review/55"]')?.textContent, 'Low score material');
    logs.window.close();
});

test('repository type badge stays in its own label row below the preview', () => {
    const record = {
        id: 913, title: 'Archived resource', description: 'Public archive item', status: 'Approved', has_file: false,
        published_at: '2026-10-27T00:00:00Z', created_at: '2026-10-27T00:00:00Z',
        contributor: { name: 'DB Contributor' }, category: { name: 'Archives' }, material_type: { name: 'Assessment' },
        subjects: [], grade_levels: [],
    };
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="repository"><main id="app-content"></main></body></html>`, { url: 'http://localhost/repository', runScripts: 'outside-only' });
    dom.window.BinaAklatanBackend = { kind: 'repository', materials: { data: [record], total: 1, current_page: 1, last_page: 1 }, subjects: [], grade_levels: [], curricula: [], material_types: [], tracks: [], strands: [], categories: [] };
    dom.window.BinaAklatanAuth = null;
    dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], role: () => 'visitor', preferences: () => ({}) };
    dom.window.eval(productionScript);
    const content = dom.window.document.querySelector('#app-content');
    assert.equal(content.querySelector('.material-cover-label .cover-category')?.textContent, 'Assessment');
    assert.equal(content.querySelector('.material-cover-wrap .cover-category'), null);
    dom.window.close();
});

test('database resource details keep the preview in place and show attachments beside type-aware metadata', () => {
    const material = {
        id: 42, title: 'Community archive', description: 'Historical description', attachment_type: 'general_historical_archive',
        status: 'Approved', created_at: '2026-12-06T10:00:00Z', published_at: '2026-12-06T10:00:00Z',
        contributor: { name: 'Contributor' }, category: { name: 'Archives' }, keywords: 'oral history, community records',
        has_file: true, file_type: 'application/pdf', file_size: 1200, original_filename: 'archive.pdf',
        attachments: [{ id: 7, original_filename: 'archive.pdf', mime_type: 'application/pdf', file_size: 1200, is_primary: true }],
    };
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="material" data-item-id="42"><main id="app-content"></main></body></html>`, { url: 'http://localhost/materials/42', runScripts: 'outside-only' });
    dom.window.BinaAklatanBackend = { kind: 'material', material };
    dom.window.BinaAklatanAuth = null;
    dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], role: () => 'visitor', preferences: () => ({}) };
    dom.window.eval(productionScript);
    const content = dom.window.document.querySelector('#app-content');
    const rows = [...content.querySelectorAll('dt')].map(item => item.textContent);
    assert.ok(content.textContent.includes('General Historical Archive'));
    assert.ok(content.textContent.includes('oral history, community records'));
    assert.doesNotMatch(rows.join(' '), /Curriculum|Subjects|Grade levels|Material type|Topic|Track \/ strand/);
    const preview = content.querySelector('.resource-preview-primary iframe');
    assert.equal(preview?.getAttribute('src'), '/materials/42/attachments/7/preview?embed=1');
    assert.ok(preview.closest('.resource-detail-layout'));
    assert.equal(content.querySelectorAll('.resource-preview-wide').length, 0);
    const attachmentSlot = content.querySelector('[data-resource-attachments-slot]');
    assert.ok(attachmentSlot.querySelector('.resource-attachments'));
    assert.ok(attachmentSlot.querySelector('a[href="/materials/42/attachments/7/preview"]'));
    assert.ok(attachmentSlot.querySelector('a[href="/materials/42/attachments/7/file"]'));
    dom.window.close();
});

test('authorized confidential resource detail shows restricted visibility without education fields', () => {
    const material = {
        id: 43, title: 'Confidential record', description: 'Restricted record details',
        attachment_type: 'confidential_record', status: 'Approved', created_at: '2026-12-06T10:00:00Z',
        contributor: { name: 'Contributor' }, category: { name: 'Records' }, has_file: false, attachments: [],
    };
    const dom = new JSDOM(`<html><head></head><body data-page="material" data-item-id="43"><main id="app-content"></main></body></html>`, { url: 'http://localhost/materials/43', runScripts: 'outside-only' });
    dom.window.BinaAklatanBackend = { kind: 'material', material };
    dom.window.BinaAklatanAuth = null;
    dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], role: () => 'visitor', preferences: () => ({}) };
    dom.window.eval(productionScript);
    const content = dom.window.document.querySelector('#app-content');
    const rows = [...content.querySelectorAll('dt')].map(item => item.textContent);
    assert.ok(content.textContent.includes('Confidential Record'));
    assert.ok(content.textContent.includes('Private / Restricted record'));
    assert.ok(content.textContent.includes('Confidential record'));
    assert.doesNotMatch(rows.join(' '), /Curriculum|Subjects|Grade levels|Material type|Topic|Track \/ strand/);
    dom.window.close();
});

test('repository keeps simple search visible, advanced filters expandable, and query state removable', () => {
    const dom = new JSDOM(`<html><head></head><body data-page="repository"><main id="app-content"></main><div id="toast-host"></div></body></html>`, { url: 'http://localhost/repository?q=fractions&subject=2&grade=12&curriculum=3&category=4&sort=title', runScripts: 'outside-only' });
    dom.window.BinaAklatanBackend = {
        kind: 'repository', materials: { data: [], total: 0, current_page: 1, last_page: 2 },
        subjects: [{ id: 2, name: 'Mathematics' }], grade_levels: [{ id: 12, name: 'Grade 11' }],
        curricula: [{ id: 3, name: 'MATATAG' }], material_types: [{ id: 5, name: 'Worksheet' }],
        categories: [{ id: 4, name: 'Lesson resources' }], contributors: [{ id: 8, name: 'Contributor' }],
        tracks: [{ id: 1, name: 'Academic' }], strands: [{ id: 6, name: 'STEM' }],
        grade_metadata: [{ id: 12, stage: 'senior_high' }],
    };
    dom.window.BinaAklatanAuth = null;
    dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], role: () => 'visitor', preferences: () => ({ theme: 'light' }) };
    dom.window.eval(themeScript);
    dom.window.eval(productionScript);
    const content = dom.window.document.querySelector('#app-content');
    assert.ok(content.querySelector('.binaaklatan-page-heading'), 'repository uses the shared editorial page heading');
    assert.equal(content.querySelector('#search-query').value, 'fractions');
    assert.ok(content.querySelector('[name="subject"]'));
    assert.ok(content.querySelector('[name="grade"]'));
    assert.equal(content.querySelector('.repository-more-filters').open, true);
    assert.equal(content.querySelector('.repository-more-filters summary').textContent, 'More filters');
    assert.ok(content.querySelector('.repository-search.toolbar'));
    assert.ok(content.querySelector('.repository-actions .clear-filters-action'));
    assert.equal(content.querySelector('[name="category"]').value, '4');
    assert.ok(content.querySelector('[name="track"]'), 'SHS filters appear for a Senior High grade');
    assert.ok(content.querySelectorAll('.active-filter-chip').length >= 5);
    assert.match(content.querySelector('.repository-results-bar').textContent, /0 approved resources/);
    assert.match(content.querySelector('.repository-sort-summary').textContent, /Title/);
    const removeCurriculum = [...content.querySelectorAll('.active-filter-chip')].find(chip => chip.getAttribute('aria-label').includes('Curriculum'));
    assert.match(removeCurriculum.href, /q=fractions/);
    assert.doesNotMatch(removeCurriculum.href, /curriculum=/);
    assert.match(content.querySelector('.repository-search a[href="/repository"]').textContent, /Clear All/);
    assert.match(content.querySelector('[aria-label="Pages"] a[href*="curriculum=3"]').href, /sort=title/);
    content.querySelector('[data-open-sort]').click();
    assert.equal(content.querySelector('.repository-more-filters').open, true);
    assert.equal(dom.window.document.activeElement.id, 'sort-materials', 'results sort shortcut opens and focuses the advanced control');
    dom.window.close();
});

test('database homepage has distinct learning steps and dashboard metrics stay balanced', () => {
    const render = (page, backend, role) => {
        const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="${page}"><main id="app-content"></main><div id="toast-host"></div></body></html>`, { url: 'http://localhost/', runScripts: 'outside-only' });
        dom.window.BinaAklatanAuth = { id: 1, name: 'Test User', role };
        dom.window.BinaAklatanBackend = backend;
        dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], role: () => role, currentProfile: () => ({ name: 'Test User' }), preferences: () => ({}) };
        dom.window.eval(themeScript);
        dom.window.eval(productionScript);
        return dom;
    };
    const home = render('home', { kind:'home', featured:[], stats:{ approved:18, subjects:49, curricula:3, material_types:22 } }, 'visitor');
    const steps = [...home.window.document.querySelectorAll('.home-step p')].map(node => node.textContent);
    assert.equal(new Set(steps).size, 3, 'each home step explains a distinct action');
    assert.equal(home.window.document.querySelectorAll('.hero-actions a[href="/repository"]').length, 1);
    assert.ok(home.window.document.querySelector('.hero-art-panel'));
    assert.equal(home.window.document.querySelectorAll('.hero-panel-stats strong').length, 3);
    assert.deepEqual([...home.window.document.querySelectorAll('.hero-editorial h1 span')].map(node => node.textContent), ['Find resources', 'for every learner.']);
    assert.equal(home.window.document.querySelector('.hero-summary-stats'), null, 'hero has no nested statistics panel');
    assert.equal(home.window.document.querySelector('.hero-actions .btn-primary')?.getAttribute('href'), '/repository');
    assert.equal(home.window.document.querySelector('.hero-actions .btn-outline-primary')?.getAttribute('href'), '/about');
    home.window.close();

    const admin = render('admin-dashboard', { kind:'records', materials:{data:[],total:0}, stats:{total:12,approved:8,pending:2,archived:2}, catalog_stats:{subjects:49} }, 'admin');
    assert.equal(admin.window.document.querySelectorAll('.dashboard-metrics .stat-card').length, 4);
    assert.equal(admin.window.document.querySelector('.dashboard-catalog-summary[href="/admin/education/subjects"] strong')?.textContent, '49 subjects');
    assert.ok(admin.window.document.querySelector('.dashboard-overview-note .dashboard-catalog-summary'));
    assert.ok(admin.window.document.querySelector('.dashboard-recent .section-heading'));
    admin.window.close();
});

test('shared semantic theme tokens and dark utility overrides are included in the production CSS', () => {
    for (const token of ['--binaaklatan-bg', '--binaaklatan-surface', '--binaaklatan-text', '--binaaklatan-text-muted', '--binaaklatan-border', '--binaaklatan-primary', '--binaaklatan-input-bg', '--binaaklatan-hover']) assert.ok(styles.includes(token), `missing ${token}`);
    assert.match(styles, /\[data-theme=dark\]\s*\.text-dark/);
    assert.match(styles, /\[data-theme=dark\]\s*\.bg-white/);
});

test('repository and home styling removes decorative boxes while keeping control focus', () => {
    assert.match(appCssSource, /\.form-control, \.form-select \{[^}]*border: 1px solid transparent/);
    assert.match(appCssSource, /\.form-control:focus, \.form-select:focus \{[^}]*border-color: var\(--teal\)/);
    assert.doesNotMatch(phase14Source, /\.panel,\s*\.toolbar,\s*\.stat-card,\s*\.card\s*\{\s*border:\s*0\s*!important/);
    assert.doesNotMatch(phase14Source, /html\[data-theme="dark"\] \.topbar[^{}]*\{[^}]*border-color: transparent !important/);
    assert.match(phase14Source, /\.binaaklatan-main \.panel, \.binaaklatan-main \.toolbar, \.binaaklatan-main \.stat-card, \.binaaklatan-main \.card \{ border: 0;/);
    assert.match(styles, /\.repository-search\.toolbar\{[^}]*border:0[^}]*background:transparent/);
    assert.match(styles, /\.binaaklatan-page-heading \.page-title\{margin:0;font:500[^}]*Georgia/);
    assert.match(styles, /\.repository-results-bar\{[^}]*border:0/);
    assert.match(styles, /\.repository-more-filters summary:focus-visible/);
    assert.match(styles, /\.repository-sort-summary:focus-visible/);
    assert.match(styles, /\.hero\.hero-editorial\{position:relative;isolation:isolate;overflow:visible;[^}]*background:transparent!important/);
    assert.match(styles, /\.hero-art-panel\{[^}]*background:linear-gradient\(145deg,#173e2f,#35644a\)/);
    assert.match(styles, /\.hero-art-panel\{position:relative;overflow:hidden;[^}]*background:radial-gradient\([^}]*linear-gradient\(145deg,#183d2d,#294c39 74%,#3f6248\)/);
    assert.match(styles, /\.cover-category\{[^}]*border:0/);
});

test('primary anchor buttons and highlighted dashboard metrics keep readable foregrounds in both themes', () => {
    assert.match(appCssSource, /\.btn\.btn-primary\s*\{[^}]*color:\s*var\(--bs-btn-color\)/);
    assert.match(appCssSource, /\.btn\.btn-outline-primary\s*\{[^}]*color:\s*var\(--bs-btn-color\)/);
    assert.match(phase14Source, /\.dashboard-metrics \.col-xl-3:first-child \.stat-icon\s*\{[^}]*background:\s*var\(--binaaklatan-surface-alt\);\s*color:\s*var\(--binaaklatan-text\)/);
    assert.match(phase14Source, /html\[data-theme="dark"\] \.dashboard-metrics \.col-xl-3:first-child \.small-label\s*\{[^}]*color:\s*var\(--binaaklatan-kpi-label-on-primary\) !important/);
    assert.match(phase14Source, /html\[data-theme="dark"\] \.dashboard-metrics \.col-xl-3:first-child \.stat-value\s*\{[^}]*color:\s*var\(--binaaklatan-kpi-value-on-primary\) !important/);
});

test('archived route renders the archived list even when the page marker is stale', () => {
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="submissions"><main id="app-content"></main><div id="toast-host"></div><div id="confirm-modal"><div id="confirm-message"></div><button id="confirm-action"></button></div></body></html>`, { url: 'http://localhost/contributor/archived', runScripts: 'outside-only' });
    dom.window.BinaAklatanAuth = { id: 1, name: 'Contributor', role: 'contributor' };
    dom.window.BinaAklatanBackend = { kind: 'records', archived_count: 1, can_permanently_delete: false, materials: { data: [{ id: 77, title: 'Archived fixture', description: 'Private archive record', status: 'Archived', deleted_at: '2026-10-27T00:00:00Z', attachments_count: 2, contributor: { name: 'Contributor' } }], current_page: 1, last_page: 1, total: 1 } };
    dom.window.BinaAklatanStore = { systemSettings: () => ({}), role: () => 'contributor', currentProfile: () => ({ name: 'Contributor' }), preferences: () => ({ theme: 'light' }) };
    dom.window.eval(themeScript);
    dom.window.eval(productionScript);
    const content = dom.window.document.querySelector('#app-content');
    assert.match(content.querySelector('h1').textContent, /Archived materials/);
    assert.match(content.textContent, /Archived fixture/);
    assert.ok(content.querySelector('form[action="/contributor/archived/77/restore"]'));
    assert.equal(content.querySelector('.toolbar'), null);
    assert.equal(content.querySelector('[data-permanent-delete]'), null);
    dom.window.close();
});

test('profile picture labels render clean UTF-8 punctuation and upload limits', () => {
    for (const [page, backend] of [
        ['profile', null],
        ['profile', { kind: 'profile', profile: { id: 1, name: 'Test User', email: 'test@example.test', role: 'contributor' } }],
    ]) {
        const dom = new JSDOM(`<html><head></head><body data-page="${page}"><main id="app-content"></main></body></html>`, { url: 'http://localhost/', runScripts: 'outside-only' });
        dom.window.BinaAklatanBackend = backend;
        dom.window.BinaAklatanAuth = backend ? backend.profile : null;
        dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], users: () => [], role: () => 'visitor', currentProfile: () => ({ id: 'guest', name: 'Guest', email: 'guest@example.test' }), preferences: () => ({ theme: 'light', notifications: {} }) };
        dom.window.eval(productionScript);
        const label = [...dom.window.document.querySelectorAll('label')].find(x => x.textContent.includes('Profile picture'))?.textContent;
        assert.equal(label, 'Profile picture \u2014 PNG/JPG/WEBP, max 10 MB');
        assert.ok(dom.window.document.querySelector('#profile-avatar'));
        assert.match(dom.window.document.querySelector('#app-content').textContent, /Maximum 10 MB|up to 10 MB/);
        dom.window.close();
    }
});

test('built authenticated pages render real account forms without exposing demo role switching', () => {
    for (const page of ['login', 'register', 'profile', 'account-settings', 'contributor-dashboard']) {
        const errors = [];
        const virtualConsole = new VirtualConsole();
        virtualConsole.on('jsdomError', error => { if (!error.message.includes('navigation')) errors.push(error.message); });
        const dom = new JSDOM(`<html><head><meta name="csrf-token" content="test-token"><style>${styles}</style></head><body data-page="${page}" data-item-id=""><span class="brand-name"></span><span class="brand-sub"></span><span class="footer-title">BinaAklatan</span><span id="role-label"></span><span id="nav-avatar"></span><span id="notification-count"></span><div id="notification-preview"></div><main class="container binaaklatan-main" id="app-content"></main><div id="toast-host"></div><div id="confirm-modal" class="modal"><div class="modal-dialog"><div class="modal-content"><p id="confirm-message"></p><button id="confirm-action"></button></div></div></div></body></html>`, { url: 'http://localhost/', runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole });
        const { window } = dom;
        window.BinaAklatanAuth = { id: 17, name: 'Authenticated Person', email: 'person@example.test', role: 'contributor', organization: 'Community School', contact: '', bio: 'Educator', avatar: '' };
        window.BinaAklatanAuthErrors = [];
        window.BinaAklatanOldInput = {};
        window.localStorage.setItem('binaaklatan.role', 'admin');
        window.localStorage.setItem('binaaklatan.theme', 'dark');
        const legacy = JSON.stringify({ materials: [{ id: 'BY-OLD', title: 'Legacy browser record', status: 'Approved' }] });
        window.localStorage.setItem('binaaklatan.demo.v1', legacy);
        window.eval(themeScript);
        try { window.eval(productionScript); } catch (error) { errors.push(error.stack || String(error)); }

        const content = window.document.querySelector('#app-content');
        assert.ok(content.textContent.trim(), `${page}: content is empty`);
        assert.equal(window.document.documentElement.getAttribute('data-bs-theme'), 'dark', `${page}: saved theme remains applied after authentication`);
        if (page === 'login') assert.equal(content.querySelector('form[action="/login"] input[name="password"]')?.type, 'password');
        if (page === 'register') {
            assert.equal(content.querySelector('form[action="/register"] input[name="password_confirmation"]')?.type, 'password');
            assert.equal(content.querySelector('form[action="/register"] input[name="role"]'), null, 'registration has no client role field');
        }
        if (page === 'profile') assert.equal(content.querySelector('#profile-form[data-real-profile="true"] input[name="email"]')?.value, 'person@example.test');
        assert.match(window.document.getElementById('role-label').textContent, /Authenticated Person.*Contributor/);
        assert.equal(window.localStorage.getItem('binaaklatan.role'), 'admin', 'the old demo role preference is preserved');
        assert.equal(window.localStorage.getItem('binaaklatan.demo.v1'), legacy, 'the existing demo record is preserved');
        assert.deepEqual(errors, [], `${page}: runtime errors`);
        dom.window.close();
    }
});

test('built material form posts real multipart files and exposes authorized attachment controls', () => {
    assert.match(phase12Source, /name="attachments\[\]" multiple/);
    const virtualConsole = new VirtualConsole();
    const errors = [];
    virtualConsole.on('jsdomError', error => { if (!error.message.includes('navigation')) errors.push(error.message); });
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="test-token"><style>${styles}</style></head><body data-page="edit" data-item-id="42"><span class="brand-name"></span><span class="brand-sub"></span><span class="footer-title">BinaAklatan</span><span id="role-label"></span><span id="nav-avatar"></span><span id="notification-count"></span><div id="notification-preview"></div><main class="container binaaklatan-main" id="app-content"></main><div id="toast-host"></div><div id="confirm-modal" class="modal"><div class="modal-dialog"><div class="modal-content"><p id="confirm-message"></p><button id="confirm-action"></button></div></div></div></body></html>`, { url: 'http://localhost/', runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole });
    const { window } = dom;
    window.BinaAklatanAuth = { id: 1, name: 'Contributor', role: 'contributor' };
    window.BinaAklatanAuthErrors = [];
    window.BinaAklatanOldInput = {};
    window.BinaAklatanBackend = { kind:'material-form', max_upload_mb:20, material:{ id:42, title:'Lesson', description:'A resource', attachment_type:'instructional_material', status:'Revision Requested', has_file:true, original_filename:'cover.png', file_type:'image/png', file_size:300, subjects:[{id:1,name:'Mathematics'}], grade_levels:[{id:2,name:'Grade 2'}], attachments:[{id:99,original_filename:'cover.png',mime_type:'image/png',file_size:300,display_order:0,is_primary:true}] }, curricula:[], subjects:[{id:1,name:'Mathematics'},{id:3,name:'Science'}], grade_levels:[{id:2,name:'Grade 2'},{id:4,name:'Grade 4'}], material_types:[], tracks:[], strands:[], categories:[], subject_mappings:[], grade_metadata:[], track_metadata:[], strand_metadata:[] };
    window.eval(themeScript);
    window.eval(productionScript);
    const form = window.document.querySelector('#db-material-form');
    assert.equal(form?.getAttribute('enctype'), 'multipart/form-data');
    assert.equal(form?.querySelector('input[type=file][name="attachments[]"][multiple]') !== null, true);
    assert.ok(form?.querySelector('details.material-additional'), 'optional metadata starts in a collapsible section');
    assert.equal(form?.querySelector('[name="description"]')?.required, false);
    assert.equal(form?.querySelector('[name="title"]')?.required, true);
    assert.equal(form?.querySelector('[name="attachment_type"]')?.value, 'instructional_material');
    assert.match(form?.querySelector('[name="attachment_type"]')?.textContent || '', /Instructional \/ Curricular Material/);
    assert.ok(form?.querySelector('[name="attachment_type"]').compareDocumentPosition(form.querySelector('[name="title"]')) & window.Node.DOCUMENT_POSITION_FOLLOWING, 'attachment type is asked before title and classification');
    assert.equal(form?.querySelectorAll('[data-required-group="grade_levels"], [data-required-group="subjects"]').length, 2);
    assert.equal(form?.querySelector('.material-primary-fields')?.hidden, false, 'Instructional Material shows education classification');
    assert.equal(form?.querySelector('[name="description"]')?.value, 'A resource', 'collapsed edit fields retain existing values');
    assert.match(form?.textContent || '', /SHS Track/);
    assert.ok(form?.querySelector('#selected-attachments'));
    assert.match(form?.textContent || '', /Existing files remain attached/);
    const classification = [...form.querySelectorAll('#field-curriculum_id, #subjects-toggle, #grade_levels-toggle, #field-material_type_id')];
    assert.deepEqual(classification.map(field => field.id), ['field-curriculum_id', 'subjects-toggle', 'grade_levels-toggle', 'field-material_type_id']);
    assert.equal(form.querySelector('#subjects-options').hidden, true, 'multi-select starts collapsed');
    assert.equal(form.querySelector('#subjects-1').checked, true, 'existing subject remains selected when editing');
    const subjectsToggle = form.querySelector('#subjects-toggle');
    subjectsToggle.click();
    assert.equal(form.querySelector('#subjects-options').hidden, false);
    assert.equal(window.document.activeElement.id, 'subjects-search', 'opening moves focus into the searchable menu');
    const science = form.querySelector('#subjects-3');
    science.checked = true;
    science.dispatchEvent(new window.Event('change', { bubbles: true }));
    assert.match(form.querySelector('#subjects-toggle').textContent, /2 selected/);
    assert.equal(form.querySelectorAll('[data-multi-select="subjects"] .binaaklatan-multiselect-selected .binaaklatan-selection-chip').length, 2);
    form.querySelector('[data-remove-option="3"]').click();
    assert.equal(science.checked, false, 'selected chip removes its checkbox value');
    assert.equal(form.querySelectorAll('[data-multi-select="subjects"] .binaaklatan-multiselect-selected .binaaklatan-selection-chip').length, 1);
    subjectsToggle.click();
    window.document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    assert.equal(form.querySelector('#subjects-options').hidden, true);
    assert.equal(window.document.activeElement.id, 'subjects-toggle', 'Escape closes and restores trigger focus');
    subjectsToggle.click();
    window.document.body.click();
    assert.equal(form.querySelector('#subjects-options').hidden, true, 'outside click closes the menu');
    assert.equal(form?.querySelectorAll('form').length, 0, 'removal controls do not nest forms');
    assert.equal(form?.querySelector('[data-delete-attachment="99"]')?.dataset.url, '/contributor/submissions/42/attachments/99');
    assert.equal(form?.querySelector('[data-primary-attachment="99"]')?.checked, true);
    assert.equal(form?.querySelector('a[href="/materials/42/attachments/99/preview"]')?.textContent, 'Preview');
    assert.equal(form?.querySelector('a[href="/materials/42/attachments/99/file"]')?.textContent, 'Download');
    const attachmentType = form.querySelector('[name="attachment_type"]');
    for (const type of ['general_historical_archive', 'confidential_record']) {
        attachmentType.value = type;
        attachmentType.dispatchEvent(new window.Event('change', { bubbles: true }));
        assert.equal(form.querySelector('.material-primary-fields')?.hidden, true, `${type} hides education classification`);
        assert.equal(form.querySelector('[name="subjects[]"]')?.disabled, true, `${type} excludes hidden education fields from submission`);
        assert.equal(form.querySelector('[name="track_id"]')?.disabled, true, `${type} omits SHS classification too`);
        assert.equal(form.querySelector('[name="track_id"]')?.required, false, `${type} removes SHS required validation`);
    }
    assert.deepEqual(errors, []);
    dom.window.close();
});

test('upload subject and grade options require mappings for every selected grade', () => {
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="test-token"></head><body data-page="upload"><main id="app-content"></main><div id="toast-host"></div></body></html>`, { url: 'http://localhost/contributor/upload', runScripts: 'outside-only' });
    dom.window.BinaAklatanAuth = { id: 1, name: 'Contributor', role: 'contributor' };
    dom.window.BinaAklatanBackend = {
        kind: 'material-form',
        max_upload_mb: 20,
        material: { attachment_type: 'instructional_material', curriculum_id: 1 },
        curricula: [{ id: 1, name: 'MATATAG Curriculum' }],
        subjects: [{ id: 11, name: 'Araling Panlipunan' }, { id: 12, name: 'English' }],
        grade_levels: [{ id: 7, name: 'Grade 7' }, { id: 8, name: 'Grade 8' }],
        material_types: [], tracks: [], strands: [], categories: [],
        subject_mappings: [
            { curriculum_id: 1, subject_id: 11, grade_level_id: 8 },
            { curriculum_id: 1, subject_id: 12, grade_level_id: 7 },
            { curriculum_id: 1, subject_id: 12, grade_level_id: 8 },
        ],
        grade_metadata: [{ id: 7, stage: 'junior_high' }, { id: 8, stage: 'junior_high' }],
        track_metadata: [], strand_metadata: [],
    };
    dom.window.BinaAklatanStore = { systemSettings: () => ({}), materials: () => [], role: () => 'contributor', currentProfile: () => ({ name: 'Contributor' }), preferences: () => ({}) };
    dom.window.eval(productionScript);
    const form = dom.window.document.querySelector('#db-material-form');
    const grade7 = form.querySelector('#grade_levels-7');
    const grade8 = form.querySelector('#grade_levels-8');
    grade7.checked = true;
    grade7.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    grade8.checked = true;
    grade8.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    assert.equal(form.querySelector('#subjects-11').closest('.form-check').hidden, true, 'AP is not offered for a grade combination missing Grade 7');
    assert.equal(form.querySelector('#subjects-12').closest('.form-check').hidden, false, 'English is available for both selected grades');
    grade7.checked = false;
    grade7.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    assert.equal(form.querySelector('#subjects-11').closest('.form-check').hidden, false, 'AP becomes selectable for its mapped Grade 8');
    dom.window.close();
});

test('new non-instructional submissions still require an attachment', () => {
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="test-token"></head><body data-page="upload"><span class="brand-name"></span><span class="brand-sub"></span><span class="footer-title">BinaAklatan</span><span id="role-label"></span><span id="nav-avatar"></span><span id="notification-count"></span><div id="notification-preview"></div><main class="container binaaklatan-main" id="app-content"></main><div id="toast-host"></div><div id="confirm-modal" class="modal"><div class="modal-dialog"><div class="modal-content"><p id="confirm-message"></p><button id="confirm-action"></button></div></div></div></body></html>`, { url: 'http://localhost/', runScripts: 'outside-only' });
    const { window } = dom;
    window.BinaAklatanAuth = { id: 1, name: 'Contributor', role: 'contributor' };
    window.BinaAklatanAuthErrors = [];
    window.BinaAklatanOldInput = {};
    window.BinaAklatanBackend = { kind:'material-form', max_upload_mb:20, material:{}, curricula:[], subjects:[], grade_levels:[], material_types:[], tracks:[], strands:[], categories:[], subject_mappings:[], grade_metadata:[], track_metadata:[], strand_metadata:[] };
    window.eval(themeScript);
    window.eval(productionScript);
    const form = window.document.querySelector('#db-material-form');
    const attachmentType = form.querySelector('[name="attachment_type"]');
    for (const type of ['general_historical_archive', 'confidential_record']) {
        attachmentType.value = type;
        attachmentType.dispatchEvent(new window.Event('change', { bubbles: true }));
        const submitEvent = new window.Event('submit', { bubbles: true, cancelable: true });
        form.dispatchEvent(submitEvent);
        assert.equal(submitEvent.defaultPrevented, true, `${type} still requires an attachment`);
        assert.match(form.querySelector('#attachment-error')?.textContent || '', /Choose at least one attachment/);
    }
    dom.window.close();
});

test('built database catalog and educational resource forms render real backend records', () => {
    const catalogs = [
        { page: 'education-subjects', role: 'admin', backend: { kind:'education-catalog', catalog:'subjects', heading:'Subjects', records:{data:[{id:1,name:'Mathematics',code:'MATH',status:'active'}],current_page:1,last_page:1,total:1}, curricula:[], subjects:[], grade_levels:[], tracks:[] }, expected:'Mathematics' },
        { page: 'home', role: 'visitor', backend:{kind:'home',featured:[],stats:{approved:0,subjects:49,curricula:3,material_types:22}}, expected:'Find resources' },
        { page: 'repository', role: 'visitor', backend: { kind:'repository', materials:{data:[],current_page:1,last_page:1,total:0}, curricula:[{id:1,name:'MATATAG'}], subjects:[{id:1,name:'Science'}], grade_levels:[{id:4,name:'Grade 4'}], material_types:[],tracks:[],strands:[],categories:[] }, expected:'Subject' },
        { page: 'material', role: 'visitor', backend:{kind:'material',material:{id:7,title:'Science worksheet',description:'A saved resource',status:'Approved',contributor:{name:'Educator'},curriculum:{name:'MATATAG'},material_type:{name:'Worksheet'},subjects:[{name:'Science'}],grade_levels:[{name:'Grade 4'}],track:null,strand:null}}, expected:'Science' },
        { page: 'admin-dashboard', role: 'admin', backend:{kind:'records',materials:[],stats:{total:0,approved:0,pending:0},catalog_stats:{subjects:49}}, expected:'49' },
        { page: 'reports', role: 'admin', backend: { kind:'reports', statuses:{Approved:2,Pending:1}, total:3, curricula:1, types:4, by_subject:[{name:'Science',total:2}], by_grade:[{name:'Grade 4',total:1}] }, expected:'Resources by subject' },
        { page: 'upload', role: 'contributor', backend: { kind:'material-form', curricula:[{id:1,name:'MATATAG'}], subjects:[{id:1,name:'Reading and Literacy'}], grade_levels:[{id:2,name:'Grade 1'}], material_types:[{id:3,name:'Worksheet'}], tracks:[], strands:[], categories:[],subject_mappings:[{curriculum_id:1,subject_id:1,grade_level_id:2}],grade_metadata:[{id:2,stage:'elementary'}],track_metadata:[],strand_metadata:[] }, expected:'Reading and Literacy' },
    ];
    for (const testCase of catalogs) {
        const errors=[]; const vc=new VirtualConsole(); vc.on('jsdomError',e=>{if(!e.message.includes('navigation'))errors.push(e.message);});
        const dom=new JSDOM(`<html><head><meta name="csrf-token" content="token"><style>${styles}</style></head><body data-page="${testCase.page}"><div id="app-content"></div><div id="toast-host"></div><div id="confirm-modal"><div id="confirm-message"></div><button id="confirm-action"></button></div></body></html>`,{url:'http://localhost/',runScripts:'outside-only',pretendToBeVisual:true,virtualConsole:vc});
        dom.window.BinaAklatanAuth={id:1,name:'Admin',email:'admin@example.test',role:testCase.role};
        dom.window.BinaAklatanBackend=testCase.backend;
        dom.window.localStorage.setItem('binaaklatan.theme','dark'); dom.window.eval(themeScript);
        try { dom.window.eval(productionScript); } catch(e) { errors.push(e.stack||String(e)); }
        assert.ok(dom.window.document.querySelector('#app-content').textContent.includes(testCase.expected),`${testCase.page}: expected DB-backed content`);
        assert.deepEqual(errors,[],`${testCase.page}: runtime errors`); dom.window.close();
    }
});

test('built review screens show append-only history and database workflow notifications', () => {
    const cases = [
        { page:'review', role:'admin', backend:{kind:'material',transitions:['Approved','Rejected','Revision Requested'],material:{id:18,title:'Review target',description:'Needs approval',status:'Pending',contributor:{name:'Contributor'},reviews:[{decision:'Revision Requested',remarks:'Add a source citation.',reviewed_at:'2026-10-27T10:00:00Z',reviewer:{name:'Administrator'}}]}}, expected:['Review history','Add a source citation.','Administrator','Approve and publish'] },
        { page:'notifications', role:'contributor', backend:{kind:'notifications',notifications:{data:[{id:'n1',read_at:null,created_at:'2026-10-27T10:00:00Z',data:{title:'Material approved',message:'Your material was approved and published.',remarks:'Approved for publication.',url:'/contributor/submissions/18'}}]}}, expected:['Material approved','Approved for publication.','Open'] },
    ];
    for (const testCase of cases) {
        const errors=[]; const vc=new VirtualConsole(); vc.on('jsdomError',e=>{if(!e.message.includes('navigation'))errors.push(e.message);});
        const dom=new JSDOM(`<html><head><meta name="csrf-token" content="token"><style>${styles}</style></head><body data-page="${testCase.page}" data-item-id="18"><div id="app-content"></div><div id="toast-host"></div><div id="confirm-modal"><div id="confirm-message"></div><button id="confirm-action"></button></div></body></html>`,{url:'http://localhost/',runScripts:'outside-only',pretendToBeVisual:true,virtualConsole:vc});
        dom.window.BinaAklatanAuth={id:1,name:'Test account',role:testCase.role}; dom.window.BinaAklatanBackend=testCase.backend;
        dom.window.localStorage.setItem('binaaklatan.theme','dark'); dom.window.eval(themeScript); dom.window.eval(productionScript);
        const content=dom.window.document.querySelector('#app-content');
        for(const text of testCase.expected) assert.ok(content.textContent.includes(text),`${testCase.page}: expected ${text}`);
        assert.deepEqual(errors,[],`${testCase.page}: runtime errors`); dom.window.close();
    }
});

test('built administrator queue exposes database filter controls', () => {
    const dom=new JSDOM(`<html><head><meta name="csrf-token" content="token"><style>${styles}</style></head><body data-page="review-queue"><div id="app-content"></div><div id="toast-host"></div><div id="confirm-modal"><div id="confirm-message"></div><button id="confirm-action"></button></div></body></html>`,{url:'http://localhost/admin/review?status=Pending',runScripts:'outside-only',pretendToBeVisual:true});
    dom.window.BinaAklatanAuth={id:1,name:'Admin',role:'admin'};
    dom.window.BinaAklatanBackend={kind:'records',materials:{data:[],current_page:1,last_page:1,total:0},categories:[],curricula:[{id:1,name:'MATATAG'}],subjects:[{id:2,name:'Science'}],grade_levels:[{id:4,name:'Grade 4'}],contributors:[{id:3,name:'Contributor'}],material_types:[],tracks:[],strands:[]};
    dom.window.eval(themeScript); dom.window.eval(productionScript);
    const form=dom.window.document.querySelector('.toolbar');
    for(const name of ['status','subject','grade','curriculum','contributor']) assert.ok(form.querySelector(`[name="${name}"]`),`missing ${name} filter`);
    assert.match(dom.window.document.querySelector('#app-content').textContent,/No matching materials/);
    dom.window.close();
});

test('administrator review queue badges all attachment categories', () => {
    const records = ['instructional_material', 'general_historical_archive', 'confidential_record'].map((attachment_type, index) => ({
        id: index + 1,
        title: `Review record ${index + 1}`,
        attachment_type,
        status: 'Pending',
        created_at: '2026-12-06T10:00:00Z',
        contributor: { name: 'Contributor' },
        category: { name: 'Archives' },
    }));
    const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="review-queue"><div id="app-content"></div></body></html>`, { url: 'http://localhost/admin/review', runScripts: 'outside-only' });
    dom.window.BinaAklatanAuth = { id: 1, name: 'Admin', role: 'admin' };
    dom.window.BinaAklatanBackend = { kind: 'records', materials: { data: records, current_page: 1, last_page: 1, total: records.length }, categories: [], curricula: [], subjects: [], grade_levels: [], contributors: [], material_types: [], tracks: [], strands: [] };
    dom.window.eval(themeScript);
    dom.window.eval(productionScript);
    const content = dom.window.document.querySelector('#app-content');
    assert.ok([...content.querySelectorAll('th')].some(header => header.textContent.includes('Attachment type')));
    for (const label of ['Instructional / Curricular Material', 'General Historical Archive', 'Confidential Record']) {
        assert.ok(content.textContent.includes(label), `missing category badge ${label}`);
    }
    dom.window.close();
});

test('admin review detail shows attachment-specific metadata and one adaptive remarks field', () => {
    const renderReview = attachment_type => {
        const material = {
            id: 42,
            title: 'Review resource',
            description: 'Submission details',
            attachment_type,
            status: 'Pending',
            created_at: '2026-12-06T10:00:00Z',
            contributor: { name: 'Contributor' },
            category: { name: 'Archives' },
            curriculum: { name: 'MATATAG' },
            subjects: [{ name: 'History' }],
            grade_levels: [{ name: 'Grade 7' }],
            material_type: { name: 'Lesson plan' },
            track: { name: 'Academic' },
            strand: { name: 'Humanities' },
            topic: 'Local history',
            keywords: 'oral history, community records',
            has_file: true,
            file_type: 'application/pdf',
            original_filename: 'archive.pdf',
            attachments: [
                { id: 7, original_filename: 'archive.pdf', mime_type: 'application/pdf', file_size: 1200, is_primary: true },
                { id: 8, original_filename: 'minutes.pdf', mime_type: 'application/pdf', file_size: 800, is_primary: false },
            ],
            reviews: [{ decision: 'Revision Requested', remarks: 'Earlier reviewer note', reviewed_at: '2026-12-05T10:00:00Z', reviewer: { name: 'Reviewer' } }],
        };
        const dom = new JSDOM(`<html><head><meta name="csrf-token" content="token"></head><body data-page="review"><div id="app-content"></div></body></html>`, { url: 'http://localhost/admin/review/42', runScripts: 'outside-only' });
        dom.window.BinaAklatanAuth = { id: 1, name: 'Admin', role: 'admin' };
        dom.window.BinaAklatanBackend = { kind: 'material', material, transitions: ['Approved', 'Rejected', 'Revision Requested'] };
        dom.window.eval(themeScript);
        dom.window.eval(productionScript);
        return dom;
    };

    const curricular = renderReview('instructional_material');
    let content = curricular.window.document.querySelector('#app-content');
    assert.ok(content.textContent.includes('Pending'));
    assert.ok(content.textContent.includes('Instructional / Curricular Material'));
    assert.ok(content.textContent.includes('Public upon approval'));
    for (const label of ['Contributor', 'Curriculum', 'Subjects', 'Grades', 'Material type', 'Topic', 'Track / strand', 'Category']) {
        assert.ok([...content.querySelectorAll('dt')].some(item => item.textContent === label), `missing curricular field ${label}`);
    }

    const archive = renderReview('general_historical_archive');
    content = archive.window.document.querySelector('#app-content');
    assert.ok(content.textContent.includes('General Historical Archive'));
    assert.ok(content.textContent.includes('Tags'));
    assert.ok(content.textContent.includes('oral history, community records'));
    assert.doesNotMatch([...content.querySelectorAll('dt')].map(item => item.textContent).join(' '), /Curriculum|Subjects|Grades|Material type|Topic|Track \/ strand/);
    const attachmentColumn = content.querySelector('[data-review-attachments-slot]');
    const attachmentCard = attachmentColumn.querySelector('.resource-attachments');
    assert.ok(attachmentColumn.classList.contains('col-12') && attachmentColumn.classList.contains('col-lg-5'));
    assert.ok(content.querySelector('.review-resource-layout .col-lg-7').contains(content.querySelector('[data-review-details-panel]')));
    assert.ok(attachmentCard);
    assert.equal(attachmentCard.querySelectorAll('[data-attachment-row]').length, 2);
    assert.ok(attachmentCard.textContent.includes('archive.pdf') && attachmentCard.textContent.includes('minutes.pdf'));
    assert.ok(attachmentCard.querySelector('a[href="/materials/42/attachments/7/preview"]'));
    assert.ok(attachmentCard.querySelector('a[href="/materials/42/attachments/8/file"]'));

    const confidential = renderReview('confidential_record');
    content = confidential.window.document.querySelector('#app-content');
    assert.ok(content.textContent.includes('Confidential Record'));
    assert.ok(content.textContent.includes('Private / Restricted record'));
    assert.doesNotMatch([...content.querySelectorAll('dt')].map(item => item.textContent).join(' '), /Curriculum|Subjects|Grades|Material type|Topic|Track \/ strand|Tags/);
    assert.ok(content.textContent.includes('Earlier reviewer note'));
    assert.equal(content.querySelectorAll('textarea[name="remarks"]').length, 1);
    for (const status of ['Approved', 'Rejected', 'Revision Requested']) {
        assert.ok(content.querySelector(`button[name="status"][value="${status}"]`), `missing ${status} action`);
    }

    const form = content.querySelector('form[action="/admin/materials/42/status"]');
    const remarks = form.querySelector('#review-remarks');
    form.addEventListener('submit', event => event.preventDefault());
    form.querySelector('[data-review-action="Approved"]').click();
    assert.equal(remarks.required, false);
    assert.match(form.querySelector('#review-remarks-help').textContent, /optional/i);
    form.querySelector('[data-review-action="Rejected"]').click();
    assert.equal(remarks.required, true);
    assert.match(form.querySelector('#review-remarks-help').textContent, /required/i);
    form.querySelector('[data-review-action="Revision Requested"]').click();
    assert.equal(remarks.required, true);
    curricular.window.close();
    archive.window.close();
    confidential.window.close();
});
