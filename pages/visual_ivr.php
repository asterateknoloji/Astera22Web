<?php
declare(strict_types=1);

$designerMode = defined('ASTERA_VISUAL_IVR_DESIGNER') && ASTERA_VISUAL_IVR_DESIGNER === true;
$designerProjectId = $designerMode ? max(0, (int) ($_GET['project_id'] ?? 0)) : 0;
$designerVersionId = $designerMode ? max(0, (int) ($_GET['version_id'] ?? 0)) : 0;
$designerContextKey = $designerMode
    ? mb_substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_GET['context_key'] ?? '')), 0, 64)
    : '';

if (current_dept_id() === null): ?>
<article class="card">
    <p class="muted">Görsel IVR tasarlamak için üst menüden bir firma seçin.</p>
</article>
<?php else: ?>
<link rel="stylesheet" href="assets/css/visual-ivr.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/css/visual-ivr.css') ?>">
<div class="visual-ivr-shell<?= $designerMode ? ' visual-ivr-designer-shell' : '' ?>" id="visualIvr"
     data-designer-mode="<?= $designerMode ? '1' : '0' ?>"
     data-project-id="<?= $designerProjectId ?>"
     data-version-id="<?= $designerVersionId ?>"
     data-context-key="<?= htmlspecialchars($designerContextKey, ENT_QUOTES, 'UTF-8') ?>">
    <?php if (!$designerMode): ?>
    <nav class="visual-ivr-module-rail" aria-label="Visual IVR modülleri">
        <button type="button" class="active" data-vivr-module="contexts"><span>⌘</span><strong>Context'ler</strong><small>Contexts</small></button>
        <button type="button" data-vivr-module="variables"><span>𝑥</span><strong>Değişkenler</strong><small>Variables</small></button>
        <button type="button" data-vivr-module="macros"><span>↪</span><strong>Makrolar</strong><small>Subroutines</small></button>
        <button type="button" data-vivr-module="config"><span>⚙</span><strong>Asterisk Yapısı</strong><small>Asterisk Config</small></button>
        <button type="button" data-vivr-module="asr"><span>◖</span><strong>ASR Gramerleri</strong><small>ASR Grammars</small></button>
        <button type="button" data-vivr-module="integration"><span>⇄</span><strong>Entegrasyon</strong><small>Integration Server</small></button>
    </nav>
    <?php endif; ?>
    <main class="visual-ivr-module-content">
    <section class="visual-ivr visual-ivr-module-view active" data-vivr-view="contexts">
    <?php if ($designerMode): ?>
    <div class="visual-ivr-toolbar visual-ivr-designer-toolbar">
        <a class="btn" href="index.php?p=visual_ivr">← Context listesi</a>
        <div class="visual-ivr-breadcrumb"><strong id="vivrDesignerProject">Visual IVR</strong><span>/</span><span id="vivrDesignerContext">Context yükleniyor…</span></div>
        <select id="vivrProject" hidden><option value="">Proje</option></select>
        <select id="vivrVersion" hidden><option value="">Sürüm</option></select>
        <button class="btn primary" type="button" id="vivrSave">Yeni sürüm kaydet</button>
        <button class="btn" type="button" id="vivrValidate">Doğrula</button>
        <label>Hedef
            <select id="vivrTarget"><option value="asterisk22">Asterisk 22</option><option value="asterisk13">Asterisk 13</option></select>
        </label>
        <button class="btn" type="button" id="vivrPreview">Önizle</button>
        <button class="btn primary" type="button" id="vivrPublish">Test artifact yayınla</button>
    </div>
    <?php else: ?>
    <div class="visual-ivr-toolbar">
        <label>Proje
            <select id="vivrProject"><option value="">Proje seçin</option></select>
        </label>
        <button class="btn" type="button" id="vivrNewProject">Yeni proje</button>
        <label>Sürüm
            <select id="vivrVersion"><option value="">Yeni çalışma</option></select>
        </label>
        <button class="btn primary" type="button" id="vivrSave">Yeni sürüm kaydet</button>
        <button class="btn" type="button" id="vivrValidate">Doğrula</button>
        <label>Hedef
            <select id="vivrTarget">
                <option value="asterisk22">Asterisk 22</option>
                <option value="asterisk13">Asterisk 13</option>
            </select>
        </label>
        <button class="btn" type="button" id="vivrPreview">Önizle</button>
        <button class="btn primary" type="button" id="vivrPublish">Test artifact yayınla</button>
    </div>
    <?php endif; ?>

    <div class="visual-ivr-workspace">
        <?php if (!$designerMode): ?>
        <aside class="visual-ivr-contexts" aria-label="Context listesi">
            <div class="visual-ivr-panel-head">
                <h3>Context'ler</h3>
                <div class="visual-ivr-context-actions">
                    <button class="btn sm" type="button" id="vivrNewContext">+ Ekle</button>
                    <button class="btn sm" type="button" id="vivrRenameContext">Düzenle</button>
                    <button class="btn sm" type="button" id="vivrDuplicateContext">Kopyala</button>
                    <button class="btn sm danger" type="button" id="vivrDeleteContext">Sil</button>
                </div>
            </div>
            <div id="vivrContexts" class="visual-ivr-context-list"></div>
        </aside>
        <?php else: ?>

        <aside class="visual-ivr-palette" aria-label="Düğüm paleti">
            <h3>Düğümler</h3>
            <button draggable="true" data-node-type="start">Başlangıç</button>
            <button draggable="true" data-node-type="audio">Ses</button>
            <button draggable="true" data-node-type="dtmf">DTMF Menü</button>
            <button draggable="true" data-node-type="read_dtmf">DTMF Oku (Read)</button>
            <button draggable="true" data-node-type="time_condition">Zaman Koşulu</button>
            <button draggable="true" data-node-type="extension">Dahiliye Yönlendir</button>
            <button draggable="true" data-node-type="queue">Kuyruğa Yönlendir</button>
            <button draggable="true" data-node-type="set_variable">Değişken Ata (Set)</button>
            <button draggable="true" data-node-type="http_request">HTTP İsteği</button>
            <button draggable="true" data-node-type="db_query">Veritabanı Sorgusu</button>
            <button draggable="true" data-node-type="goto_context">Goto Context</button>
            <button draggable="true" data-node-type="gosub_context">Gosub Context</button>
            <button draggable="true" data-node-type="return">Return</button>
            <button draggable="true" data-node-type="hangup">Kapat</button>
            <p class="muted">Sürükleyip alana bırakın. Bağlamak için önce kaynak, sonra hedef düğümdeki “Bağla” düğmesine basın.</p>
        </aside>

        <section class="visual-ivr-canvas-wrap">
            <div class="visual-ivr-canvas-title">
                <div><strong id="vivrContextTitle">Context seçin</strong><span id="vivrContextMeta" class="muted"></span></div>
            </div>
            <div class="visual-ivr-zoom">
                <button class="btn sm" type="button" id="vivrZoomOut">−</button>
                <button class="btn sm" type="button" id="vivrZoomReset">100%</button>
                <button class="btn sm" type="button" id="vivrZoomIn">+</button>
            </div>
            <div class="visual-ivr-canvas" id="vivrCanvas" tabindex="0">
                <svg id="vivrEdges" aria-hidden="true"></svg>
                <div id="vivrNodes"></div>
                <p class="visual-ivr-empty" id="vivrEmpty">Bir proje seçin veya oluşturun.</p>
            </div>
        </section>

        <aside class="visual-ivr-properties">
            <h3>Özellikler</h3>
            <form id="vivrProperties"><p class="muted">Düzenlemek için bir düğüm seçin.</p></form>
            <section class="visual-ivr-history">
                <h3>Sürüm geçmişi</h3>
                <div id="vivrHistory" class="muted">Henüz sürüm yok.</div>
            </section>
        </aside>
        <?php endif; ?>
    </div>
    <section class="visual-ivr-result" id="vivrResult" hidden>
        <div class="visual-ivr-result-head">
            <strong id="vivrResultTitle">Sonuç</strong>
            <button class="btn sm" type="button" id="vivrResultClose">Kapat</button>
        </div>
        <pre id="vivrResultBody"></pre>
    </section>
    </section>

    <?php if (!$designerMode): ?>
    <section class="visual-ivr-module-view" data-vivr-view="variables">
        <div class="visual-ivr-module-head visual-ivr-grid-toolbar">
            <div><h2>Değişkenler</h2><p>Variables · proje sürümüne bağlı tipli tanımlar</p></div>
            <div class="visual-ivr-toolbar-actions">
                <span id="vivrVariableDirtyState" class="visual-ivr-dirty-state">Değişiklik yok</span>
                <button class="btn" type="button" id="vivrPasteVariables">Panodan yapıştır</button>
                <button class="btn" type="button" id="vivrAddVariable">+ Satır</button>
                <button class="btn primary" type="button" id="vivrSaveVariables">Değişiklikleri kaydet</button>
            </div>
        </div>
        <div class="visual-ivr-module-notice visual-ivr-compact-notice">Hücreleri doğrudan düzenleyin. Tab/Enter sonraki hücreye geçer; Excel satırlarını seçili hücreye yapıştırabilirsiniz. Hassas değerlerde yalnız secret referansı saklanır.</div>
        <div id="vivrVariableList" class="visual-ivr-data-grid"></div>
    </section>

    <section class="visual-ivr-module-view" data-vivr-view="macros">
        <div class="visual-ivr-module-head"><div><h2>Makrolar / Alt Yordamlar</h2><p>Macros / Subroutines · Gosub ve Return</p></div><button class="btn primary" type="button" id="vivrAddSubroutine">Alt yordam oluştur</button></div>
        <div id="vivrSubroutineList" class="visual-ivr-data-grid"></div>
    </section>

    <section class="visual-ivr-module-view" data-vivr-view="config">
        <div class="visual-ivr-module-head"><div><h2>Asterisk Yapı Kataloğu</h2><p>Asterisk Config · salt okunur PBX kaynak modeli</p></div><button class="btn" type="button" id="vivrRefreshCatalog">Güncel modeli oku</button></div>
        <label class="visual-ivr-search">Katalogda ara<input id="vivrCatalogSearch" type="search" placeholder="Dahili, kuyruk, trunk, kayıt, rota…"></label>
        <div id="vivrCatalogStatus" class="visual-ivr-module-notice">Katalog yüklenmedi.</div>
        <div id="vivrCatalog" class="visual-ivr-catalog"></div>
    </section>

    <section class="visual-ivr-module-view" data-vivr-view="asr">
        <div class="visual-ivr-module-head"><div><h2>ASR Gramerleri</h2><p>ASR Grammars</p></div></div>
        <div id="vivrAsrState" class="visual-ivr-empty-state"><strong>Yapılandırılmadı</strong><p>ASR çalışma zamanı desteği etkin değil. Bu ekran destek varmış gibi davranmaz.</p></div>
    </section>

    <section class="visual-ivr-module-view" data-vivr-view="integration">
        <div class="visual-ivr-module-head"><div><h2>Entegrasyon Sunucusu</h2><p>Integration Server · HTTP ve güvenli kayıtlı DB operasyonları</p></div><button class="btn" type="button" id="vivrRefreshIntegration">Durumu yenile</button></div>
        <div id="vivrIntegrationStatus" class="visual-ivr-module-notice">Runtime durumu yüklenmedi.</div>
        <div class="visual-ivr-toolbar">
            <button class="btn" type="button" id="vivrAddDbConnection">+ DB bağlantısı</button>
            <button class="btn" type="button" id="vivrAddDbOperation">+ DB operasyonu</button>
        </div>
        <div id="vivrIntegrationList" class="visual-ivr-data-grid"></div>
        <div id="vivrDbIntegrationList" class="visual-ivr-data-grid"></div>
        <dialog id="vivrDbConnectionDialog" class="visual-ivr-dialog">
            <form method="dialog" id="vivrDbConnectionForm">
                <input type="hidden" name="connection_id">
                <h3>DB Connection</h3>
                <label>Alias<input name="connection_key" required maxlength="64"></label>
                <label>Görünen ad<input name="display_name" required maxlength="160"></label>
                <label>Driver<select name="driver" id="vivrDbDriver"></select></label>
                <div id="vivrDbNetworkFields">
                    <label>Host<input name="host" maxlength="253"></label>
                    <label>Port<input name="port" type="number" min="1" max="65535"></label>
                    <label>Database / service<input name="database_name" maxlength="128"></label>
                    <label>Schema<input name="schema_name" maxlength="128"></label>
                </div>
                <label id="vivrDbDsnField" hidden>Onaylı system DSN<input name="dsn_name" maxlength="128"></label>
                <label id="vivrDbTlsField">TLS<select name="tls_mode">
                    <option value="disable">Kapalı</option>
                    <option value="prefer">Tercih et</option>
                    <option value="require">Zorunlu</option>
                    <option value="verify_ca">CA doğrula</option>
                    <option value="verify_full">CA + host doğrula</option>
                </select></label>
                <label>TLS CA env ref<input name="tls_ca_provider_ref" placeholder="env:ASTERA_IVR_DB_..._TLS_CA"></label>
                <label>Kullanıcı env ref<input name="username_provider_ref" required placeholder="env:ASTERA_IVR_DB_..._USER"></label>
                <label>Parola env ref<input name="password_provider_ref" required placeholder="env:ASTERA_IVR_DB_..._PASSWORD"></label>
                <label><input name="allow_private" type="checkbox"> Özel ağ hostuna açıkça izin ver</label>
                <p id="vivrDbDriverCapability" class="muted"></p>
                <div class="visual-ivr-card-actions">
                    <button class="btn" value="cancel">İptal</button>
                    <button class="btn primary" type="button" id="vivrSaveDbConnection">Kaydet</button>
                </div>
            </form>
        </dialog>
    </section>
    <?php endif; ?>
    </main>
</div>
<script src="assets/js/visual-ivr.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/js/visual-ivr.js') ?>"></script>
<script>document.addEventListener('DOMContentLoaded', () => AsteraVisualIvr.init());</script>
<?php endif; ?>
