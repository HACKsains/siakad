<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — BASE TEMPLATE SIDEBAR (100% IDENTIK ILMUNA LEARN)
 * ==============================================================================
 */
if (!defined('BASE_PATH')) {
    exit;
}

$activeRole    = $GLOBALS['activeRole'] ?? $activeRole ?? getActiveRole();
$currentScript = basename($_SERVER['PHP_SELF']);
$currentRoute  = preg_replace('/\.php$/i', '', $currentScript);
?>
<style id="ilmuna-sidebar-styles">
.ilmuna-sidebar {
    position: fixed;
    top: 0; left: 0; bottom: 0;
    width: 265px;
    background: var(--lumina-bg-sidebar, rgba(255, 255, 255, 0.96));
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    border-right: 1px solid var(--lumina-border, #E2E8F0);
    display: flex;
    flex-direction: column;
    z-index: 1000;
    box-shadow: 4px 0 24px rgba(29, 59, 94, 0.04);
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}
.ilmuna-sidebar-menu {
    flex: 1;
    overflow-y: auto;
    overflow-x: hidden;
    padding: 20px 14px 24px;
    scrollbar-width: thin;
    scrollbar-color: rgba(13, 122, 135, 0.2) transparent;
}
.ilmuna-sidebar-menu::-webkit-scrollbar { width: 4px; }
.ilmuna-sidebar-menu::-webkit-scrollbar-thumb { background: rgba(13, 122, 135, 0.2); border-radius: 10px; }
.ilmuna-menu-category {
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: #94A3B8;
    padding-left: 16px;
    margin: 20px 0 8px;
    display: block;
}
.ilmuna-menu-category:first-child { margin-top: 4px; }
.ilmuna-menu-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 9px 14px;
    border-radius: 12px;
    color: #475569;
    text-decoration: none !important;
    font-size: 13px;
    font-weight: 500;
    margin-bottom: 2px;
    cursor: pointer;
    transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
    position: relative;
    overflow: hidden;
}
.ilmuna-menu-item:hover { background: rgba(13, 122, 135, 0.08); color: var(--lumina-teal, #0D7A87); }
.ilmuna-menu-item:hover .ilmuna-menu-icon-box { background: rgba(13, 122, 135, 0.12); color: var(--lumina-teal, #0D7A87); }
.ilmuna-menu-item:hover .ilmuna-menu-label { transform: translateX(3px); }
.ilmuna-menu-item.active {
    background: linear-gradient(90deg, #0D7A87 0%, #0A6B75 100%);
    color: #FFFFFF !important;
    box-shadow: 0 10px 20px -6px rgba(13, 122, 135, 0.3);
}
.ilmuna-menu-item.active .ilmuna-menu-icon-box { background: rgba(255, 255, 255, 0.2); color: #FFFFFF; }
.ilmuna-menu-item.active .ilmuna-menu-label { font-weight: 600; transform: translateX(0); }
.ilmuna-menu-item.active .ilmuna-menu-badge { background: rgba(255, 255, 255, 0.25) !important; color: #FFFFFF !important; box-shadow: none; }
.ilmuna-menu-icon-box {
    width: 32px; height: 32px; border-radius: 8px;
    background: #F1F5F9; display: flex; align-items: center; justify-content: center;
    color: #64748B; flex-shrink: 0; transition: all 0.25s ease;
}
.ilmuna-menu-label { flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; transition: transform 0.25s ease; }
.ilmuna-menu-badge {
    font-size: 9px; font-weight: 800; padding: 2px 7px; border-radius: 999px;
    background: linear-gradient(135deg, #52B2DC, #0D7A87); color: #FFFFFF;
    letter-spacing: 0.04em; text-transform: uppercase; box-shadow: 0 2px 6px rgba(82, 178, 220, 0.3); flex-shrink: 0;
}
@media (max-width: 768px) { .ilmuna-sidebar { display: none !important; } }
</style>

<?php require_once __DIR__ . '/loader.php'; ?>

<aside class="ilmuna-sidebar">
    <div class="ilmuna-sidebar-menu" id="ilmunaSidebarMenu">
        <?php
        require_once __DIR__ . '/menu.php';
        $menuItems = $sidebarMenus[$activeRole] ?? $sidebarMenus['admin'];
        foreach ($menuItems as $item):
            if (($item['type'] ?? '') === 'category'):
        ?>
            <div class="ilmuna-menu-category"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></div>
        <?php
            elseif (($item['type'] ?? '') === 'item'):
                $isActive  = !empty($item['route']) && $currentRoute === $item['route'];
                $extraCls  = isset($item['class']) ? ' ' . $item['class'] : '';
                $onclickAt = isset($item['onclick']) ? ' onclick="' . htmlspecialchars($item['onclick'], ENT_QUOTES, 'UTF-8') . '"' : '';
                $href      = $item['href'] ?? '#';
        ?>
            <a class="ilmuna-menu-item<?= $extraCls ?><?= $isActive ? ' active' : '' ?>"
               href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>"<?= $onclickAt ?>>
                <span class="ilmuna-menu-icon-box">
                    <iconify-icon icon="<?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?>" width="16"></iconify-icon>
                </span>
                <span class="ilmuna-menu-label"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php if (!empty($item['badge'])): ?>
                    <span class="ilmuna-menu-badge"<?= !empty($item['badge']['style']) ? ' style="' . htmlspecialchars($item['badge']['style'], ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
                        <?= htmlspecialchars($item['badge']['text'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                <?php endif; ?>
            </a>
        <?php
            endif;
        endforeach;
        ?>
    </div>
</aside>

<script>
(function () {
    var menu = document.getElementById('ilmunaSidebarMenu');
    if (!menu) return;
    var STORAGE_KEY = 'ilmuna_siakad_sidebar_scroll_v1';
    function saveScroll() { try { sessionStorage.setItem(STORAGE_KEY, String(menu.scrollTop)); } catch (e) {} }
    function restoreScroll() {
        try { var s = sessionStorage.getItem(STORAGE_KEY); if (s !== null) menu.scrollTop = parseInt(s, 10) || 0; } catch (e) {}
        var active = menu.querySelector('.ilmuna-menu-item.active');
        if (active) {
            var mr = menu.getBoundingClientRect(), ar = active.getBoundingClientRect();
            if (ar.top < mr.top || ar.bottom > mr.bottom) {
                menu.scrollTop = Math.max(0, active.offsetTop - (menu.clientHeight / 2) + (active.offsetHeight / 2));
            }
        }
    }
    restoreScroll();
    window.addEventListener('beforeunload', saveScroll);
    menu.addEventListener('click', function (e) { if (e.target.closest('a')) saveScroll(); });
})();
</script>
