<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PAGE LOADER COMPONENT (MURNI NAVY #1D3B5E, TEAL #0D7A87, SKY #52B2DC)
 * ==============================================================================
 */
if (!defined('BASE_PATH')) {
    exit;
}
?>
<style id="ilmuna-loader-styles">
.ilmuna-page-loader {
    position: fixed;
    inset: 0;
    z-index: 999999;
    display: flex;
    align-items: center;
    justify-content: center;
    background:
        radial-gradient(circle at 20% 25%, rgba(13, 122, 135, 0.08) 0%, transparent 55%),
        radial-gradient(circle at 80% 75%, rgba(82, 178, 220, 0.10) 0%, transparent 55%),
        #FFFFFF;
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
    opacity: 1;
    visibility: visible;
    transition: opacity 0.32s cubic-bezier(0.4, 0, 0.2, 1), visibility 0.32s cubic-bezier(0.4, 0, 0.2, 1);
    will-change: opacity;
}
.ilmuna-page-loader.is-hidden { opacity: 0; visibility: hidden; pointer-events: none; }
.ilmuna-loader-bar-top { position: absolute; top: 0; left: 0; right: 0; height: 5px; overflow: hidden; background: rgba(13, 122, 135, 0.08); }
.ilmuna-loader-bar-top span {
    display: block; height: 100%; width: 40%;
    background: linear-gradient(90deg, transparent, #1D3B5E, #0D7A87, #52B2DC, #0D7A87, transparent);
    animation: ilmunaBarSlide 1.25s cubic-bezier(0.4, 0, 0.2, 1) infinite;
    border-radius: 5px;
}
@keyframes ilmunaBarSlide { 0% { transform: translateX(-110%); } 100% { transform: translateX(310%); } }
.ilmuna-loader-inner { display: flex; flex-direction: column; align-items: center; text-align: center; padding: 0 24px; }
.ilmuna-loader-rings { position: relative; width: 156px; height: 156px; display: flex; align-items: center; justify-content: center; }
.ilmuna-ring { position: absolute; border-radius: 50%; border: 5px solid transparent; }
.ilmuna-ring-a { inset: 0; border-top-color: #1D3B5E; border-right-color: rgba(29, 59, 94, 0.16); animation: ilmunaSpin 1.7s cubic-bezier(0.5, 0.2, 0.5, 0.8) infinite; }
.ilmuna-ring-b { inset: 20px; border-bottom-color: #0D7A87; border-left-color: rgba(13, 122, 135, 0.18); animation: ilmunaSpin 1.3s cubic-bezier(0.5, 0.2, 0.5, 0.8) infinite reverse; }
.ilmuna-ring-c { inset: 40px; border-top-color: #52B2DC; border-right-color: rgba(82, 178, 220, 0.22); animation: ilmunaSpin 0.95s cubic-bezier(0.5, 0.2, 0.5, 0.8) infinite; }
@keyframes ilmunaSpin { to { transform: rotate(360deg); } }
.ilmuna-loader-logo { position: relative; width: 78px; height: 78px; display: flex; align-items: center; justify-content: center; z-index: 1; animation: ilmunaPulse 1.7s ease-in-out infinite; }
.ilmuna-loader-logo img { width: 100%; height: 100%; object-fit: contain; display: block; pointer-events: none; user-select: none; -webkit-user-drag: none; filter: drop-shadow(0 6px 18px rgba(13, 122, 135, 0.28)); }
@keyframes ilmunaPulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.07); } }
.ilmuna-loader-brand { margin-top: 32px; font-family: 'Outfit', sans-serif; font-size: 20px; font-weight: 800; letter-spacing: 0.18em; color: #1D3B5E; text-transform: uppercase; }
.ilmuna-loader-brand em { font-style: normal; color: #0D7A87; }
.ilmuna-loader-text { margin-top: 8px; font-size: 13.5px; font-weight: 600; color: #52B2DC; }
html.ilmuna-is-loading, html.ilmuna-is-loading body { overflow: hidden !important; }
@media (max-width: 480px) {
    .ilmuna-loader-rings { width: 128px; height: 128px; }
    .ilmuna-loader-logo { width: 62px; height: 62px; }
    .ilmuna-loader-brand { font-size: 16px; margin-top: 24px; }
}
</style>
<script>try { document.documentElement.classList.add('ilmuna-is-loading'); } catch (e) {}</script>
<noscript><style>#ilmunaPageLoader { display: none !important; }</style></noscript>
<div id="ilmunaPageLoader" class="ilmuna-page-loader" role="status" aria-live="polite" aria-label="Memuat halaman">
    <div class="ilmuna-loader-bar-top"><span></span></div>
    <div class="ilmuna-loader-inner">
        <div class="ilmuna-loader-rings">
            <span class="ilmuna-ring ilmuna-ring-a"></span>
            <span class="ilmuna-ring ilmuna-ring-b"></span>
            <span class="ilmuna-ring ilmuna-ring-c"></span>
            <span class="ilmuna-loader-logo">
                <img src="<?= BASE_URL ?>/assets/images/icon.png" alt="Ilmuna SIAKAD" draggable="false" oncontextmenu="return false">
            </span>
        </div>
        <div class="ilmuna-loader-brand">ILMUNA <em>SIAKAD</em></div>
        <div class="ilmuna-loader-text" id="ilmunaLoaderText">Menyiapkan data akademik &amp; GSM...</div>
    </div>
</div>
<script>
(function () {
    'use strict';
    var loader = document.getElementById('ilmunaPageLoader');
    var txtEl  = document.getElementById('ilmunaLoaderText');
    if (!loader) return;
    var MIN_SHOW_MS = 240, MAX_WAIT_MS = 3500, start = Date.now(), hidden = false;

    window.ilmunaShowPageLoader = function (customText) {
        start = Date.now();
        hidden = false;
        if (txtEl && customText) txtEl.textContent = customText;
        loader.classList.remove('is-hidden');
        document.documentElement.classList.add('ilmuna-is-loading');
    };

    window.ilmunaHidePageLoader = function () {
        if (hidden) return;
        hidden = true;
        var wait = Math.max(0, MIN_SHOW_MS - (Date.now() - start));
        setTimeout(function () {
            loader.classList.add('is-hidden');
            document.documentElement.classList.remove('ilmuna-is-loading');
        }, wait);
    };

    if (document.readyState === 'complete') window.ilmunaHidePageLoader();
    else { window.addEventListener('load', window.ilmunaHidePageLoader, { once: true }); setTimeout(window.ilmunaHidePageLoader, MAX_WAIT_MS); }
    window.addEventListener('pageshow', function (e) {
        if (e.persisted) { hidden = true; loader.classList.add('is-hidden'); document.documentElement.classList.remove('ilmuna-is-loading'); }
    });
})();
</script>
