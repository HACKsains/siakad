<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — BASE TEMPLATE FOOTER (BNB-25 Concave Subtract + Mobile Sheet)
 * 100% Identik dengan Ilmuna Learn
 * ==============================================================================
 */
if (!defined('BASE_PATH')) {
    exit;
}

$activeRole    = $GLOBALS['activeRole'] ?? $activeRole ?? getActiveRole();
$currentScript = basename($_SERVER['PHP_SELF']);
$requestUri    = $_SERVER['REQUEST_URI'] ?? '';

require_once __DIR__ . '/menu.php';

$_mobileNav    = $mobileNavMenus[$activeRole] ?? ['primary' => []];
$_sidebarItems = [];
if (!empty($sidebarMenus[$activeRole]) && is_array($sidebarMenus[$activeRole])) {
    foreach ($sidebarMenus[$activeRole] as $_mItem) {
        if (($_mItem['type'] ?? '') === 'item') {
            $_sidebarItems[] = $_mItem;
        }
    }
}

$roleNavPrimary = !empty($_mobileNav['primary']) ? $_mobileNav['primary'] : [];
if (empty($roleNavPrimary) && !empty($_sidebarItems)) {
    foreach (array_slice($_sidebarItems, 0, 4) as $_sItem) {
        $roleNavPrimary[] = [
            'label' => $_sItem['label'] ?? 'Menu',
            'icon'  => $_sItem['icon']  ?? 'solar:widget-5-bold',
            'href'  => $_sItem['href']  ?? '#',
            'match' => $_sItem['route'] ?? '',
        ];
    }
}

$_primaryHrefs = [];
foreach ($roleNavPrimary as $_pItem) {
    if (!empty($_pItem['href'])) {
        $_primaryHrefs[rtrim((string)$_pItem['href'], '/')] = true;
    }
}

$roleNavSheet = [];
foreach ($_sidebarItems as $_sItem) {
    $_href = (string)($_sItem['href'] ?? '');
    if ($_href !== '' && isset($_primaryHrefs[rtrim($_href, '/')])) {
        continue;
    }
    $roleNavSheet[] = [
        'label' => $_sItem['label'] ?? 'Menu',
        'icon'  => $_sItem['icon']  ?? 'solar:widget-5-bold',
        'href'  => $_href,
    ];
}
$roleNavSheet[] = [
    'label'   => 'Keluar',
    'icon'    => 'solar:logout-2-bold',
    'danger'  => true,
    'onclick' => 'siakadConfirmLogout()',
];

$sheetPages = array_chunk($roleNavSheet, 12);
$currentRouteFoot = preg_replace('/\.php$/i', '', $currentScript);
$activeNavIndex = 0;
foreach ($roleNavPrimary as $idx => $it) {
    if (!empty($it['match']) && strtolower((string)$it['match']) === strtolower($currentRouteFoot)) {
        $activeNavIndex = $idx;
        break;
    }
}
?>
    </main><!-- Close .ilmuna-content-area -->

    <style id="ilmuna-footer-react-styles">
    .ilmuna-bottomnav {
        --notch-x: 48px;
        position: fixed !important; left: 0 !important; right: 0 !important; bottom: 0 !important;
        height: calc(75px + env(safe-area-inset-bottom, 0px)) !important;
        padding: 0 16px env(safe-area-inset-bottom, 0px) 16px !important;
        background: transparent !important; border: none !important;
        filter: drop-shadow(0 -8px 22px rgba(10, 107, 117, 0.35)) !important;
        z-index: 1200 !important;
    }
    .ilmuna-bottomnav::before {
        content: "" !important; position: absolute !important; inset: 0 !important;
        background: linear-gradient(180deg, #0D7A87 0%, #0A6B75 100%) !important;
        border-radius: 12px 12px 0 0 !important;
        -webkit-mask-image: radial-gradient(circle 17.5px at var(--notch-x, 48px) -1px, transparent 16.8px, #000000 17.8px) !important;
        mask-image: radial-gradient(circle 17.5px at var(--notch-x, 48px) -1px, transparent 16.8px, #000000 17.8px) !important;
        z-index: 0 !important; pointer-events: none !important;
    }
    .ilmuna-bnb-pointer {
        position: absolute !important; width: 34px !important; height: 34px !important;
        top: -17px !important; left: var(--notch-x, 48px) !important;
        transform: translateX(-50%) !important; border-radius: 34px !important;
        pointer-events: none !important; z-index: 2 !important;
    }
    .ilmuna-bnb-inner-pointer {
        position: absolute !important; width: 13px !important; height: 13px !important;
        left: 10.5px !important; top: 10.5px !important; background: #52B2DC !important;
        border: 2px solid #FFFFFF !important; border-radius: 34px !important;
        box-shadow: 0 2px 8px rgba(13, 122, 135, 0.55) !important;
    }
    .ilmuna-dock {
        position: relative !important; z-index: 1 !important;
        display: flex !important; justify-content: space-between !important; align-items: flex-end !important;
        width: 100% !important; height: 75px !important; gap: 8px !important;
    }
    .ilmuna-nav-item {
        flex: 1 1 0% !important; display: flex !important; flex-direction: column !important;
        align-items: center !important; justify-content: center !important;
        height: 68px !important; padding: 12px 6px !important; gap: 5px !important;
        color: rgba(255, 255, 255, 0.65) !important; background: transparent !important;
        border: none !important; cursor: pointer !important; text-decoration: none !important;
        font-family: inherit !important;
    }
    .ilmuna-nav-item.active { color: #FFFFFF !important; }
    .ilmuna-nav-item > span { font-size: 11px !important; line-height: 14px !important; font-weight: 500 !important; white-space: nowrap !important; }
    .ilmuna-nav-item.active > span { font-weight: 700 !important; }
    .ilmuna-nav-menu-dots { display: flex; flex-direction: column; gap: 3.5px; align-items: center; transition: transform 0.3s ease; }
    .ilmuna-nav-menu-dots.active { transform: rotate(90deg); }
    .ilmuna-nav-menu-dots > div { width: 4.5px; height: 4.5px; border-radius: 50%; background: currentColor; }
    .ilmuna-overlay {
        position: fixed; inset: 0; background: rgba(15, 29, 47, 0.38);
        backdrop-filter: blur(6px); z-index: 1240; opacity: 0; pointer-events: none; transition: opacity 0.25s ease;
    }
    .ilmuna-overlay.active { opacity: 1; pointer-events: auto; }
    .ilmuna-sheet {
        position: fixed !important; bottom: calc(92px + env(safe-area-inset-bottom, 0px)) !important;
        left: 14px !important; right: 14px !important;
        background: rgba(255, 255, 255, 0.98) !important; border-radius: 26px !important;
        padding: 14px 12px 18px !important; max-height: 70vh !important; overflow-y: auto !important;
        box-shadow: 0 25px 50px -12px rgba(15, 29, 47, 0.3) !important;
        transform: translateY(calc(100% + 120px)) !important; transition: transform 0.32s cubic-bezier(0.22, 1, 0.36, 1) !important;
        z-index: 1250 !important;
    }
    .ilmuna-sheet.active { transform: translateY(0) !important; }
    .ilmuna-sheet-handle { width: 48px; height: 5px; background: #CBD5E1; border-radius: 999px; margin: 0 auto 14px; }
    .ilmuna-sheet-page { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px 6px; }
    .ilmuna-sheet-item {
        display: flex !important; flex-direction: column !important; align-items: center !important; gap: 6px !important;
        background: transparent !important; border: none !important; text-decoration: none !important;
        font-size: 10px !important; font-weight: 600 !important; color: #475569 !important; text-align: center !important; cursor: pointer !important;
    }
    .ilmuna-sheet-icon {
        width: 44px; height: 44px; border-radius: 14px; background: #F8FAFC; border: 1px solid #E2E8F0;
        display: flex; align-items: center; justify-content: center; color: #0D7A87;
    }
    .ilmuna-sheet-item.danger, .ilmuna-sheet-item.danger .ilmuna-sheet-icon { color: #DC2626 !important; }
    @media (min-width: 769px) { .ilmuna-bottomnav, .ilmuna-sheet, .ilmuna-overlay { display: none !important; } }
    </style>

    <div class="ilmuna-bottomnav" id="ilmunaBottomNav">
        <div class="ilmuna-bnb-pointer" id="ilmunaBnbPointer"><div class="ilmuna-bnb-inner-pointer"></div></div>
        <nav class="ilmuna-dock" id="ilmunaDock">
            <?php foreach ($roleNavPrimary as $idx => $item): ?>
                <a class="ilmuna-nav-item <?= $idx === $activeNavIndex ? 'active' : '' ?>" href="<?= siakad_e($item['href']) ?>">
                    <iconify-icon icon="<?= siakad_e($item['icon']) ?>" width="22"></iconify-icon>
                    <span><?= siakad_e($item['label']) ?></span>
                </a>
            <?php endforeach; ?>
            <button class="ilmuna-nav-item" id="ilmunaMenuBtn" onclick="ilmunaToggleSheet()" type="button">
                <div class="ilmuna-nav-menu-dots" id="ilmunaMenuDots"><div></div><div></div><div></div></div>
                <span>Menu</span>
            </button>
        </nav>
    </div>

    <div class="ilmuna-overlay" id="ilmunaOverlay" onclick="ilmunaCloseSheet()"></div>
    <div class="ilmuna-sheet" id="ilmunaSheet">
        <div class="ilmuna-sheet-handle"></div>
        <?php foreach ($sheetPages as $pageItems): ?>
            <div class="ilmuna-sheet-page">
                <?php foreach ($pageItems as $sItem):
                    $cls = 'ilmuna-sheet-item' . (!empty($sItem['danger']) ? ' danger' : '');
                ?>
                    <?php if (!empty($sItem['onclick'])): ?>
                        <button type="button" class="<?= $cls ?>" onclick="<?= siakad_e($sItem['onclick']) ?>">
                            <div class="ilmuna-sheet-icon"><iconify-icon icon="<?= siakad_e($sItem['icon']) ?>" width="20"></iconify-icon></div>
                            <span><?= siakad_e($sItem['label']) ?></span>
                        </button>
                    <?php else: ?>
                        <a class="<?= $cls ?>" href="<?= siakad_e($sItem['href']) ?>">
                            <div class="ilmuna-sheet-icon"><iconify-icon icon="<?= siakad_e($sItem['icon']) ?>" width="20"></iconify-icon></div>
                            <span><?= siakad_e($sItem['label']) ?></span>
                        </a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div><!-- Close .ilmuna-mhs -->

<script src="<?= BASE_URL ?>/assets/js/lumina-lms.js?v=<?= @filemtime(BASE_PATH . '/assets/js/lumina-lms.js') ?: '1' ?>"></script>
<?php require_once BASE_PATH . '/includes/alert.php'; ilmuna_render_alerts(); ?>

<script>
function siakadConfirmLogout() {
    ilmunaCloseSheet();
    var url = '<?= BASE_URL ?>/logout';
    if (window.Ilmuna && typeof window.Ilmuna.logout === 'function') {
        window.Ilmuna.logout({ url: url, title: 'Keluar dari SIAKAD?', message: 'Anda akan keluar dari sesi Ilmuna SIAKAD.', confirmText: 'Ya, Keluar', cancelText: 'Batal', type: 'logout' });
    } else {
        window.location.href = url;
    }
}
function ilmunaToggleSheet() {
    var s = document.getElementById('ilmunaSheet'), o = document.getElementById('ilmunaOverlay'), d = document.getElementById('ilmunaMenuDots');
    if (!s || !o) return;
    var open = s.classList.toggle('active');
    o.classList.toggle('active', open);
    if (d) d.classList.toggle('active', open);
}
function ilmunaCloseSheet() {
    var s = document.getElementById('ilmunaSheet'), o = document.getElementById('ilmunaOverlay'), d = document.getElementById('ilmunaMenuDots');
    if (s) s.classList.remove('active');
    if (o) o.classList.remove('active');
    if (d) d.classList.remove('active');
}
function ilmunaMoveNotch() {
    var nav = document.getElementById('ilmunaBottomNav');
    var active = nav ? nav.querySelector('a.ilmuna-nav-item.active') : null;
    if (!nav || !active) return;
    var nr = nav.getBoundingClientRect(), ar = active.getBoundingClientRect();
    nav.style.setProperty('--notch-x', ((ar.left - nr.left) + ar.width / 2) + 'px');
}
window.addEventListener('load', ilmunaMoveNotch);
window.addEventListener('resize', ilmunaMoveNotch);
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') ilmunaCloseSheet(); });

// Helper global fetch AJAX SIAKAD (otomatis sertakan X-Requested-With & CSRF)
window.siakadFetch = async function (url, options = {}) {
    const opts = Object.assign({ credentials: 'same-origin' }, options);
    opts.headers = Object.assign({
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': window.SIAKAD_CSRF || ''
    }, options.headers || {});
    const res = await fetch(url, opts);
    const text = await res.text();
    try { return JSON.parse(text); } catch (e) { throw new Error('Respon server tidak valid: ' + text.slice(0, 140)); }
};
window.siakadRupiah = function (n) {
    return 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
};

// ============================================================================
// UNIVERSAL SIAKAD LAZY-LOAD & IN-PLACE DOM ENGINE (ZERO RELOAD, ZERO POLLING)
// ============================================================================
(function () {
    'use strict';

    let lazyBusy = false;
    let lazyIo = null;

    function setLoaderProgress(pct) {
        const bar = document.getElementById('ilmunaLoaderBar');
        if (!bar) return;
        if (pct <= 0) {
            bar.style.opacity = '0';
            setTimeout(() => { bar.style.width = '0%'; }, 220);
        } else {
            bar.style.opacity = '1';
            bar.style.width = Math.min(100, pct) + '%';
        }
    }

    // Lazy Hydration untuk Gambar & Baris Tabel via IntersectionObserver
    window.siakadInitLazyMedia = function (root) {
        const scope = root || document;
        scope.querySelectorAll('img').forEach(img => {
            if (!img.getAttribute('loading')) img.setAttribute('loading', 'lazy');
            if (!img.getAttribute('decoding')) img.setAttribute('decoding', 'async');
        });

        if ('IntersectionObserver' in window) {
            if (!lazyIo) {
                lazyIo = new IntersectionObserver((entries, obs) => {
                    entries.forEach(entry => {
                        if (!entry.isIntersecting) return;
                        const el = entry.target;
                        if (el.dataset.lazySrc) {
                            el.src = el.dataset.lazySrc;
                            delete el.dataset.lazySrc;
                        }
                        el.classList.add('is-lazy-visible');
                        obs.unobserve(el);
                    });
                }, { rootMargin: '120px 0px' });
            }
            scope.querySelectorAll('img[data-lazy-src], .siakad-card, .siakad-stat-card').forEach(el => {
                lazyIo.observe(el);
            });
        }

        if (window.IlmunaCalendar && typeof window.IlmunaCalendar.bind === 'function') {
            window.IlmunaCalendar.bind('[data-ilm-calendar="datetime"]', true, 'datetime');
            window.IlmunaCalendar.bind('[data-ilm-calendar="date"]', false, 'date');
            window.IlmunaCalendar.bind('[data-ilm-calendar="time"]', true, 'time');
        }
    };

    function syncNavigationActiveState(targetUrl) {
        try {
            const u = new URL(targetUrl, window.location.origin);
            const cleanPath = u.pathname.replace(/\.php$/i, '').replace(/\/+$/, '');
            document.querySelectorAll('.ilmuna-sidebar a.ilmuna-menu-item').forEach(a => {
                try {
                    const au = new URL(a.href, window.location.origin);
                    const ap = au.pathname.replace(/\.php$/i, '').replace(/\/+$/, '');
                    a.classList.toggle('active', ap === cleanPath);
                } catch (e) {}
            });
            document.querySelectorAll('#ilmunaDock a.ilmuna-nav-item').forEach(a => {
                try {
                    const au = new URL(a.href, window.location.origin);
                    const ap = au.pathname.replace(/\.php$/i, '').replace(/\/+$/, '');
                    a.classList.toggle('active', ap === cleanPath);
                } catch (e) {}
            });
            ilmunaMoveNotch();
        } catch (e) {}
    }

    function captureActiveTabState(mainEl) {
        if (!mainEl) return null;
        const activeBtn = mainEl.querySelector('.siakad-tabs .siakad-tab-btn.is-active');
        if (!activeBtn) return null;
        if (activeBtn.dataset.tab) return { type: 'data-tab', val: activeBtn.dataset.tab };
        const oc = activeBtn.getAttribute('onclick') || '';
        const m = oc.match(/['"]([^'"]+)['"]/);
        if (m) return { type: 'onclick-arg', val: m[1] };
        return null;
    }

    function restoreActiveTabState(mainEl, tabState) {
        if (!mainEl || !tabState) return;
        if (tabState.type === 'data-tab') {
            const btn = mainEl.querySelector(`.siakad-tabs .siakad-tab-btn[data-tab="${tabState.val}"]`);
            if (btn) btn.click();
        } else if (tabState.type === 'onclick-arg') {
            mainEl.querySelectorAll('.siakad-tabs .siakad-tab-btn').forEach(btn => {
                const oc = btn.getAttribute('onclick') || '';
                if (oc.includes(`'${tabState.val}'`) || oc.includes(`"${tabState.val}"`)) {
                    btn.click();
                }
            });
        }
    }

    window.siakadLazyLoad = async function (url, opts = {}) {
        const targetUrl = url || window.location.href;
        const preserveScroll = !!opts.preserveScroll;
        const preserveTab    = opts.preserveTab !== false;
        const pushState      = opts.pushState !== false && !preserveScroll;
        const showScreen     = opts.showLoaderScreen !== undefined ? !!opts.showLoaderScreen : !preserveScroll;

        const currentMain = document.querySelector('main.ilmuna-content-area');
        if (!currentMain) return false;

        const prevScrollY = window.scrollY;
        const prevTab = preserveTab ? captureActiveTabState(currentMain) : null;

        lazyBusy = true;
        setLoaderProgress(38);
        if (showScreen && typeof window.ilmunaShowPageLoader === 'function') {
            window.ilmunaShowPageLoader('Memuat halaman menu SIAKAD...');
        }
        ilmunaCloseSheet();

        try {
            const res = await fetch(targetUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Siakad-Lazy': '1'
                }
            });
            setLoaderProgress(78);
            const html = await res.text();
            const doc  = new DOMParser().parseFromString(html, 'text/html');
            const newMain = doc.querySelector('main.ilmuna-content-area');
            if (!newMain) {
                setLoaderProgress(0);
                if (typeof window.ilmunaHidePageLoader === 'function') window.ilmunaHidePageLoader();
                lazyBusy = false;
                return false;
            }

            if (doc.title) document.title = doc.title;

            // Sinkronkan extra CSS halaman jika ada
            const newExtraCss = doc.getElementById('siakad-page-extra-css');
            let curExtraCss   = document.getElementById('siakad-page-extra-css');
            if (newExtraCss) {
                if (!curExtraCss) {
                    curExtraCss = document.createElement('style');
                    curExtraCss.id = 'siakad-page-extra-css';
                    document.head.appendChild(curExtraCss);
                }
                curExtraCss.textContent = newExtraCss.textContent;
            } else if (curExtraCss) {
                curExtraCss.remove();
            }

            // Tutup modal yang sedang terbuka sebelum swap DOM
            document.querySelectorAll('.ilm-modal-backdrop.is-open, .ilm-modal-backdrop.active').forEach(m => {
                m.classList.remove('is-open', 'active');
            });
            document.body.style.overflow = '';

            // Swap isi main secara in-place tanpa reload shell
            currentMain.innerHTML = newMain.innerHTML;

            // Eksekusi ulang script halaman di dalam main.ilmuna-content-area
            currentMain.querySelectorAll('script').forEach(oldScript => {
                const newScript = document.createElement('script');
                Array.from(oldScript.attributes).forEach(attr => newScript.setAttribute(attr.name, attr.value));
                newScript.textContent = oldScript.textContent;
                oldScript.parentNode.replaceChild(newScript, oldScript);
            });

            if (prevTab) {
                restoreActiveTabState(currentMain, prevTab);
            }

            if (pushState && targetUrl !== window.location.href) {
                window.history.pushState({ siakadLazy: true }, '', targetUrl);
            } else if (opts.replaceState) {
                window.history.replaceState({ siakadLazy: true }, '', targetUrl);
            }

            syncNavigationActiveState(targetUrl);
            window.siakadInitLazyMedia(currentMain);

            if (preserveScroll) {
                window.scrollTo({ top: prevScrollY, behavior: 'instant' });
            } else {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }

            setLoaderProgress(100);
            setTimeout(() => setLoaderProgress(0), 180);
            if (typeof window.ilmunaHidePageLoader === 'function') window.ilmunaHidePageLoader();
            lazyBusy = false;
            return true;
        } catch (err) {
            setLoaderProgress(0);
            if (typeof window.ilmunaHidePageLoader === 'function') window.ilmunaHidePageLoader();
            lazyBusy = false;
            if (window.Ilmuna) Ilmuna.error('Gagal Memuat Data', err.message);
            return false;
        }
    };

    // Segarkan data halaman aktif secara in-place (pengganti location.reload)
    window.siakadRefreshView = async function (customUrl) {
        return await window.siakadLazyLoad(customUrl || window.location.href, {
            preserveScroll: true,
            preserveTab: true,
            pushState: false
        });
    };

    // Submit form filter GET secara lazy-load tanpa reload halaman
    window.siakadLazySubmitForm = async function (form) {
        if (!form) return false;
        const action = form.getAttribute('action') || window.location.pathname;
        const u = new URL(action, window.location.origin);
        const fd = new FormData(form);
        u.search = new URLSearchParams(fd).toString();
        return await window.siakadLazyLoad(u.toString(), {
            preserveScroll: true,
            preserveTab: true,
            pushState: true
        });
    };

    // Patch form.submit() untuk form GET agar onchange="this.form.submit()" otomatis lazy-load
    const nativeFormSubmit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        const method = (this.getAttribute('method') || 'GET').toUpperCase();
        if (method === 'GET' && this.closest('main.ilmuna-content-area')) {
            window.siakadLazySubmitForm(this);
            return;
        }
        return nativeFormSubmit.apply(this, arguments);
    };

    // Intercept event submit pada semua form filter GET di dalam area konten
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) return;
        const method = (form.getAttribute('method') || 'GET').toUpperCase();
        if (method === 'GET' && form.closest('main.ilmuna-content-area')) {
            e.preventDefault();
            window.siakadLazySubmitForm(form);
        }
    });

    // Auto-lazy filter saat select / tanggal di toolbar GET berubah
    document.addEventListener('change', function (e) {
        const t = e.target;
        if (!(t instanceof HTMLElement)) return;
        const form = t.closest('main.ilmuna-content-area .siakad-toolbar form');
        if (!form) return;
        const method = (form.getAttribute('method') || 'GET').toUpperCase();
        if (method === 'GET' && (t.tagName === 'SELECT' || t.dataset.ilmCalendar)) {
            window.siakadLazySubmitForm(form);
        }
    });

    // Intercept klik navigasi internal dashboard (Sidebar, BottomNav, Sheet, Switcher Anak)
    function shouldLazyInterceptLink(a) {
        if (!a || !a.href) return false;
        if (a.target && a.target !== '_self') return false;
        if (a.hasAttribute('download') || a.dataset.noLazy !== undefined) return false;
        const rawHref = a.getAttribute('href') || '';
        if (!rawHref || rawHref.startsWith('#') || rawHref.startsWith('javascript:')) return false;

        try {
            const u = new URL(a.href, window.location.origin);
            if (u.origin !== window.location.origin) return false;
            if (u.searchParams.has('export') || u.searchParams.has('print') || u.searchParams.has('print_rapor') || u.searchParams.has('print_leger') || u.searchParams.has('surat') || u.searchParams.has('download')) {
                return false;
            }
            const p = u.pathname.replace(/\.php$/i, '');
            if (p.includes('/includes/') || p.includes('/api/') || p.endsWith('/scan') || p.endsWith('/logout') || p.endsWith('/gateway') || p.endsWith('/login')) {
                return false;
            }
            return p.includes('/dashboard/');
        } catch (e) {
            return false;
        }
    }

    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest('a');
        if (!shouldLazyInterceptLink(a)) return;
        e.preventDefault();
        window.siakadLazyLoad(a.href, { pushState: true, preserveScroll: false, preserveTab: false });
    });

    window.addEventListener('popstate', function () {
        if (document.querySelector('main.ilmuna-content-area')) {
            window.siakadLazyLoad(window.location.href, { pushState: false, preserveScroll: false });
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => window.siakadInitLazyMedia(document));
    } else {
        window.siakadInitLazyMedia(document);
    }
})();
</script>
</body>
</html>
