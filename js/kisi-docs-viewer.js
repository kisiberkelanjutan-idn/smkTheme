(function () {
    "use strict";

    var cfg = window.KisiDocsViewerConfig || null;
    if (!cfg || !cfg.endpoints) {
        return;
    }

    var STAGE_SUB = Number(cfg.stageSubmissionId || 1);
    var STAGE_REV = Number(cfg.stageReviewId || 3);

    var state = {
        submissionId: 0,
        stageId: 0,
        contextKey: "",
        files: [],
        activeFileId: 0,
        modalOpen: false,
        fontScale: 100,
        searchHits: [],
        searchIdx: -1,
        baseDocHtml: "",
        cacheByFileKey: {}
    };

    function escapeHtml(str) {
        return String(str == null ? "" : str)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#39;");
    }

    function parseContextFromLocation() {
        var submissionId = 0;
        var stageId = 0;

        try {
            var url = new URL(window.location.href);
            var params = url.searchParams;

            submissionId = Number(
                params.get("workflowSubmissionId") ||
                params.get("submissionId") ||
                params.get("id") ||
                0
            );
            stageId = Number(params.get("stageId") || 0);

            var menuKey = String(params.get("workflowMenuKey") || "").toLowerCase();
            if (!stageId && menuKey) {
                var mStage = menuKey.match(/workflow[_-](\d+)/);
                if (mStage) {
                    stageId = Number(mStage[1]);
                } else if (menuKey.indexOf("review") !== -1) {
                    stageId = STAGE_REV;
                } else if (menuKey.indexOf("submission") !== -1) {
                    stageId = STAGE_SUB;
                }
            }

            if (!submissionId) {
                var pMatch = url.pathname.match(/\/workflow\/(?:index|access|submission|review)\/(\d+)(?:\/(\d+))?/i);
                if (pMatch) {
                    submissionId = Number(pMatch[1]);
                    if (!stageId && pMatch[2]) {
                        stageId = Number(pMatch[2]);
                    }
                }
            }
        } catch (e) {
            return null;
        }

        if (!submissionId) {
            return null;
        }

        if (!stageId) {
            var activeNav = document.querySelector('[data-cy="workflow-menu"] [aria-current="page"], .pkpWorkflow__menu .router-link-active, nav [aria-current="true"]');
            if (activeNav) {
                var txt = (activeNav.textContent || "").toLowerCase();
                if (txt.indexOf("review") !== -1) {
                    stageId = STAGE_REV;
                } else if (txt.indexOf("submission") !== -1) {
                    stageId = STAGE_SUB;
                }
            }
        }

        if (!stageId) {
            stageId = STAGE_SUB;
        }

        if (stageId !== STAGE_SUB && stageId !== STAGE_REV) {
            return null;
        }

        return {
            submissionId: submissionId,
            stageId: stageId
        };
    }

    function isInsideKdvOverlay(node) {
        if (!node || !node.closest) {
            return false;
        }
        return !!node.closest("#kdv-backdrop, #kdv-modal, .kdv-row-btn");
    }

    function installKdvIsolationShield() {
        if (window._kdvShieldInstalled) {
            return;
        }
        window._kdvShieldInstalled = true;

        ["pointerdown", "mousedown", "focusin", "focus"].forEach(function (evtName) {
            window.addEventListener(evtName, function (ev) {
                if (isInsideKdvOverlay(ev.target)) {
                    ev.stopPropagation();
                }
            }, true);
        });

        ["focusout", "blur"].forEach(function (evtName) {
            window.addEventListener(evtName, function (ev) {
                if (state.modalOpen || isInsideKdvOverlay(ev.target) || isInsideKdvOverlay(ev.relatedTarget)) {
                    ev.stopPropagation();
                }
            }, true);
        });

        ["wheel", "touchmove"].forEach(function (evtName) {
            window.addEventListener(evtName, function (ev) {
                if (!state.modalOpen) {
                    return;
                }
                if (ev.target && ev.target.closest && ev.target.closest("#kdv-backdrop") && !ev.target.closest("#kdv-modal")) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    return;
                }
                if (ev.target && ev.target.closest && ev.target.closest("#kdv-modal")) {
                    ev.stopPropagation();
                }
            }, { capture: true, passive: false });
        });

        var bubbleRoot = document.body || document.documentElement;
        if (bubbleRoot) {
            ["keydown", "keyup", "keypress", "input"].forEach(function (evtName) {
                bubbleRoot.addEventListener(evtName, function (ev) {
                    if (isInsideKdvOverlay(ev.target)) {
                        ev.stopPropagation();
                    }
                }, false);
            });
        }

        window.addEventListener("keydown", function (ev) {
            if (state.modalOpen && ev.key === "Escape") {
                ev.preventDefault();
                ev.stopPropagation();
                closeDocsViewer();
            }
        }, true);
    }

    function removeInlineFileButtons() {
        document.querySelectorAll("[data-kdv-row-btn]").forEach(function (btn) {
            if (btn.parentNode) {
                btn.parentNode.removeChild(btn);
            }
        });
    }

    function parseFileLinkParams(href) {
        if (!href) {
            return null;
        }
        try {
            var u = new URL(href, window.location.origin);
            var submissionFileId = Number(u.searchParams.get("submissionFileId") || 0);
            var submissionId = Number(u.searchParams.get("submissionId") || state.submissionId || 0);
            var stageId = Number(u.searchParams.get("stageId") || state.stageId || 0);
            if (!submissionFileId || !submissionId) {
                return null;
            }
            return {
                submissionFileId: submissionFileId,
                submissionId: submissionId,
                stageId: stageId
            };
        } catch (e) {
            return null;
        }
    }

    function isViewableDocFilename(name) {
        var clean = String(name || "").trim();
        if (!clean) {
            return true;
        }
        if (/\.(docx?|pdf|odt|txt|csv|md|rtf)$/i.test(clean)) {
            return true;
        }
        // Hide only obvious non-document binaries/archives/media
        if (/\.(png|jpe?g|gif|webp|bmp|tiff?|svg|zip|rar|7z|mp4|mp3|wav|xlsx?|pptx?)$/i.test(clean)) {
            return false;
        }
        return true;
    }

    function injectFileRowButtons() {
        if (!state.submissionId) {
            return;
        }

        var scopeRoot = document.querySelector('[data-cy="workflow-primary-items"]') || document.querySelector('[role="dialog"]') || document;
        var links = scopeRoot.querySelectorAll('a[href*="download-file"][href*="submissionFileId="]');

        links.forEach(function (anchor) {
            var row = anchor.closest("tr");
            if (!row || row.querySelector("[data-kdv-row-btn]")) {
                return;
            }

            var fileName = (anchor.textContent || "").trim();
            if (!isViewableDocFilename(fileName)) {
                return;
            }

            var meta = parseFileLinkParams(anchor.getAttribute("href"));
            if (!meta) {
                return;
            }

            var cells = row.querySelectorAll("td");
            var actionCell = cells.length > 0 ? cells[cells.length - 1] : null;

            var btn = document.createElement("button");
            btn.type = "button";
            btn.className = "kdv-row-btn";
            btn.setAttribute("data-kdv-row-btn", String(meta.submissionFileId));
            btn.setAttribute("title", "Buka isi naskah di Docs Viewer (" + fileName + ")");
            btn.innerHTML = '<span>👁️</span><span>Docs Viewer</span>';

            btn.addEventListener("click", function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                openDocsViewerForFile(meta.submissionId, meta.stageId || state.stageId, meta.submissionFileId);
            });

            if (actionCell) {
                var existingFlex = actionCell.querySelector(".kdv-row-actions-wrap");
                if (!existingFlex) {
                    existingFlex = document.createElement("div");
                    existingFlex.className = "kdv-row-actions-wrap";
                    while (actionCell.firstChild) {
                        existingFlex.appendChild(actionCell.firstChild);
                    }
                    actionCell.appendChild(existingFlex);
                }
                existingFlex.insertBefore(btn, existingFlex.firstChild);
            } else {
                var thCell = anchor.closest("th, td");
                if (thCell) {
                    btn.style.marginLeft = "8px";
                    thCell.appendChild(btn);
                }
            }
        });
    }

    function ensureModalDom() {
        var backdrop = document.getElementById("kdv-backdrop");
        if (backdrop) {
            return backdrop;
        }

        backdrop = document.createElement("div");
        backdrop.id = "kdv-backdrop";
        backdrop.className = "kdv-backdrop";
        backdrop.innerHTML =
            '<div id="kdv-modal" class="kdv-modal" role="dialog" aria-modal="true" aria-label="Docs Viewer Isi Naskah" tabindex="-1">' +
            '  <div class="kdv-header">' +
            '    <div>' +
            '      <h3 class="kdv-header-title">📄 Docs Viewer Naskah</h3>' +
            '      <div class="kdv-header-sub" id="kdv-modal-sub">Memuat daftar file...</div>' +
            '    </div>' +
            '    <button type="button" class="kdv-close-btn" id="kdv-close-btn" aria-label="Tutup">&times;</button>' +
            '  </div>' +
            '  <div class="kdv-filebar" id="kdv-filebar"></div>' +
            '  <div class="kdv-toolbar" id="kdv-toolbar">' +
            '    <div class="kdv-toolbar-group" id="kdv-doc-stats">Pilih file naskah di atas untuk membaca isinya.</div>' +
            '    <div class="kdv-toolbar-group">' +
            '      <input type="text" id="kdv-search-input" class="kdv-search-input" placeholder="Cari teks di naskah..." aria-label="Cari teks di naskah" />' +
            '      <button type="button" class="kdv-btn-mini" id="kdv-search-prev" title="Hasil sebelumnya">&#9650;</button>' +
            '      <button type="button" class="kdv-btn-mini" id="kdv-search-next" title="Hasil berikutnya">&#9660;</button>' +
            '      <span id="kdv-search-count" style="font-size:11px;min-width:44px;text-align:center;"></span>' +
            '      <button type="button" class="kdv-btn-mini" id="kdv-zoom-out" title="Perkecil huruf">A-</button>' +
            '      <button type="button" class="kdv-btn-mini" id="kdv-zoom-in" title="Perbesar huruf">A+</button>' +
            '    </div>' +
            '  </div>' +
            '  <div class="kdv-reader-body" id="kdv-reader-body"></div>' +
            '</div>';

        document.body.appendChild(backdrop);

        backdrop.addEventListener("click", function (ev) {
            if (ev.target === backdrop) {
                closeDocsViewer();
            }
        });

        var closeBtn = backdrop.querySelector("#kdv-close-btn");
        if (closeBtn) {
            closeBtn.addEventListener("click", closeDocsViewer);
        }

        var zoomOutBtn = backdrop.querySelector("#kdv-zoom-out");
        var zoomInBtn = backdrop.querySelector("#kdv-zoom-in");
        if (zoomOutBtn) {
            zoomOutBtn.addEventListener("click", function () { adjustZoom(-10); });
        }
        if (zoomInBtn) {
            zoomInBtn.addEventListener("click", function () { adjustZoom(10); });
        }

        var searchInp = backdrop.querySelector("#kdv-search-input");
        var searchPrev = backdrop.querySelector("#kdv-search-prev");
        var searchNext = backdrop.querySelector("#kdv-search-next");
        if (searchInp) {
            searchInp.addEventListener("input", function () {
                applySearchHighlight(searchInp.value);
            });
            searchInp.addEventListener("keydown", function (ev) {
                if (ev.key === "Enter") {
                    ev.preventDefault();
                    jumpSearchHit(ev.shiftKey ? -1 : 1);
                }
            });
        }
        if (searchPrev) {
            searchPrev.addEventListener("click", function () { jumpSearchHit(-1); });
        }
        if (searchNext) {
            searchNext.addEventListener("click", function () { jumpSearchHit(1); });
        }

        return backdrop;
    }

    function adjustZoom(delta) {
        state.fontScale = Math.max(80, Math.min(150, state.fontScale + delta));
        var paper = document.querySelector("#kdv-reader-body .kdv-paper");
        if (paper) {
            paper.style.fontSize = Math.round((14 * state.fontScale) / 100) + "px";
        }
    }

    function applySearchHighlight(rawQuery) {
        var paper = document.querySelector("#kdv-reader-body .kdv-paper");
        var countEl = document.getElementById("kdv-search-count");
        if (!paper || !state.baseDocHtml) {
            if (countEl) countEl.textContent = "";
            return;
        }

        paper.innerHTML = state.baseDocHtml;
        state.searchHits = [];
        state.searchIdx = -1;

        var query = String(rawQuery || "").trim();
        if (query.length < 2) {
            if (countEl) countEl.textContent = "";
            return;
        }

        var escapedRx = query.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
        var rx = new RegExp(escapedRx, "gi");

        var walker = document.createTreeWalker(paper, NodeFilter.SHOW_TEXT, null);
        var textNodes = [];
        var node;
        while ((node = walker.nextNode())) {
            if (!node.nodeValue || !node.parentNode) continue;
            var tag = node.parentNode.nodeName;
            if (tag === "SCRIPT" || tag === "STYLE" || tag === "MARK") continue;
            if (rx.test(node.nodeValue)) {
                rx.lastIndex = 0;
                textNodes.push(node);
            }
        }

        textNodes.forEach(function (tNode) {
            var val = tNode.nodeValue;
            var frag = document.createDocumentFragment();
            var lastIdx = 0;
            var m;
            rx.lastIndex = 0;
            while ((m = rx.exec(val)) !== null) {
                if (m.index > lastIdx) {
                    frag.appendChild(document.createTextNode(val.slice(lastIdx, m.index)));
                }
                var mark = document.createElement("mark");
                mark.className = "kdv-hit";
                mark.textContent = m[0];
                frag.appendChild(mark);
                state.searchHits.push(mark);
                lastIdx = m.index + m[0].length;
            }
            if (lastIdx < val.length) {
                frag.appendChild(document.createTextNode(val.slice(lastIdx)));
            }
            tNode.parentNode.replaceChild(frag, tNode);
        });

        if (state.searchHits.length > 0) {
            jumpSearchHit(1);
        } else if (countEl) {
            countEl.textContent = "0";
        }
    }

    function jumpSearchHit(step) {
        var countEl = document.getElementById("kdv-search-count");
        if (!state.searchHits || state.searchHits.length === 0) {
            if (countEl) countEl.textContent = "0";
            return;
        }
        if (state.searchIdx >= 0 && state.searchHits[state.searchIdx]) {
            state.searchHits[state.searchIdx].classList.remove("kdv-hit-active");
        }
        if (state.searchIdx < 0) {
            state.searchIdx = 0;
        } else {
            state.searchIdx = (state.searchIdx + step + state.searchHits.length) % state.searchHits.length;
        }
        var active = state.searchHits[state.searchIdx];
        if (active) {
            active.classList.add("kdv-hit-active");
            active.scrollIntoView({ behavior: "smooth", block: "center" });
        }
        if (countEl) {
            countEl.textContent = (state.searchIdx + 1) + "/" + state.searchHits.length;
        }
    }

    function openDocsViewerForFile(submissionId, stageId, submissionFileId) {
        if (submissionId) {
            state.submissionId = Number(submissionId);
        }
        if (stageId) {
            state.stageId = Number(stageId);
        }
        if (submissionFileId) {
            state.activeFileId = Number(submissionFileId);
        }
        openDocsViewer();
    }

    function openDocsViewer() {
        var backdrop = ensureModalDom();
        state.modalOpen = true;
        backdrop.classList.add("kdv-open");

        var subLabel = (state.stageId === STAGE_REV) ? "Tahap Review" : "Tahap Submission";
        var subEl = document.getElementById("kdv-modal-sub");
        if (subEl) {
            subEl.textContent = "Naskah #" + state.submissionId + " · " + subLabel + " · Mode Baca Saja";
        }

        renderFileTabs();

        var hasInList = state.activeFileId && state.files.some(function (f) {
            return Number(f.id) === Number(state.activeFileId);
        });
        if (!state.files.length || (state.activeFileId && !hasInList)) {
            loadFilesList(!state.activeFileId);
        }
        if (state.activeFileId) {
            loadFilePreview(state.activeFileId);
        } else if (state.files.length > 0) {
            loadFilePreview(state.files[0].id);
        }

        var modal = document.getElementById("kdv-modal");
        if (modal) {
            try {
                modal.focus({ preventScroll: true });
            } catch (e) {
                modal.focus();
            }
        }
    }

    function closeDocsViewer() {
        state.modalOpen = false;
        var backdrop = document.getElementById("kdv-backdrop");
        if (backdrop) {
            backdrop.classList.remove("kdv-open");
        }
    }

    function renderFileTabs() {
        var bar = document.getElementById("kdv-filebar");
        if (!bar) {
            return;
        }
        if (!state.files || state.files.length === 0) {
            bar.innerHTML = '<span style="font-size:12px;color:#64748b;">Belum ada file naskah yang dapat ditampilkan pada tahap Submission/Review.</span>';
            return;
        }

        var html = "";
        state.files.forEach(function (f) {
            var isAct = Number(f.id) === Number(state.activeFileId);
            html += '<button type="button" class="kdv-file-tab' + (isAct ? ' kdv-active' : '') + '" data-kdv-file-id="' + Number(f.id) + '">' +
                '<span class="kdv-stage-tag">' + escapeHtml(f.stageLabel || "File") + '</span>' +
                '<span>' + escapeHtml(f.name || ("File #" + f.id)) + '</span>' +
                '</button>';
        });
        bar.innerHTML = html;

        bar.querySelectorAll("[data-kdv-file-id]").forEach(function (btn) {
            btn.addEventListener("click", function () {
                var fid = Number(btn.getAttribute("data-kdv-file-id"));
                if (fid) {
                    loadFilePreview(fid);
                }
            });
        });
    }

    function buildUrl(base, params) {
        var sep = base.indexOf("?") === -1 ? "?" : "&";
        var pairs = [];
        Object.keys(params).forEach(function (k) {
            pairs.push(encodeURIComponent(k) + "=" + encodeURIComponent(String(params[k])));
        });
        return base + sep + pairs.join("&");
    }

    function loadFilesList(autoOpenFirst) {
        if (!state.submissionId) {
            return;
        }
        var url = buildUrl(cfg.endpoints.listFiles, {
            submissionId: state.submissionId,
            stageId: state.stageId
        });

        fetch(url, { credentials: "same-origin" })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data || !data.ok) {
                    return;
                }
                state.files = Array.isArray(data.files) ? data.files : [];
                if (state.modalOpen) {
                    renderFileTabs();
                    if (autoOpenFirst && state.files.length > 0) {
                        var chosenId = state.activeFileId || state.files[0].id;
                        loadFilePreview(chosenId);
                    } else if (state.files.length === 0) {
                        renderEmptyState("Belum ada file naskah (.docx / .pdf / .odt / .txt) pada tahap Submission atau Review untuk naskah #" + state.submissionId + ".");
                    }
                }
            })
            .catch(function () {});
    }

    function renderEmptyState(message) {
        var body = document.getElementById("kdv-reader-body");
        var stats = document.getElementById("kdv-doc-stats");
        state.baseDocHtml = "";
        if (stats) {
            stats.textContent = "Tampilan Baca Saja";
        }
        if (body) {
            body.innerHTML = '<div class="kdv-empty-state">' + escapeHtml(message) + '</div>';
        }
    }

    function renderPreviewPayload(data) {
        var body = document.getElementById("kdv-reader-body");
        var stats = document.getElementById("kdv-doc-stats");
        var searchInp = document.getElementById("kdv-search-input");
        var countEl = document.getElementById("kdv-search-count");
        if (!body) {
            return;
        }

        if (searchInp) searchInp.value = "";
        if (countEl) countEl.textContent = "";
        state.searchHits = [];
        state.searchIdx = -1;

        if (!data || !data.ok) {
            renderEmptyState((data && data.error) ? data.error : "Gagal memuat pratinjau file naskah.");
            return;
        }

        if (data.kind === "pdf" && data.streamUrl) {
            state.baseDocHtml = "";
            if (stats) {
                stats.innerHTML = '<strong>PDF Viewer</strong> &middot; ' + escapeHtml(data.name || "");
            }
            body.innerHTML = '<iframe class="kdv-pdf-frame" src="' + escapeHtml(data.streamUrl) + '" title="' + escapeHtml(data.name || "PDF Naskah") + '"></iframe>';
            return;
        }

        if (data.kind === "html" && data.html) {
            var meta = data.meta || {};
            if (stats) {
                stats.innerHTML =
                    '<strong>' + Number(meta.words || 0) + ' kata</strong> &middot; ' +
                    Number(meta.paragraphs || 0) + ' paragraf &middot; ' +
                    Number(meta.tables || 0) + ' tabel &middot; ' +
                    Number(meta.images || 0) + ' gambar';
            }
            state.baseDocHtml = data.html;
            body.innerHTML = '<article class="kdv-paper" style="font-size:' + Math.round((14 * state.fontScale) / 100) + 'px;">' + data.html + '</article>';
            body.scrollTop = 0;
            return;
        }

        if (data.kind === "text") {
            var safeText = '<pre class="kdv-plain-text">' + escapeHtml(data.text || "") + '</pre>';
            state.baseDocHtml = safeText;
            if (stats) {
                stats.textContent = "Dokumen Teks · " + (data.name || "");
            }
            body.innerHTML = '<article class="kdv-paper">' + safeText + '</article>';
            return;
        }

        renderEmptyState(data.message || "Format file ini belum dapat dirender langsung di browser (gunakan file .docx, .odt, .txt, atau .pdf).");
    }

    function loadFilePreview(fileId) {
        state.activeFileId = Number(fileId);
        renderFileTabs();

        var body = document.getElementById("kdv-reader-body");
        var cacheKey = state.submissionId + ":" + state.activeFileId;
        if (state.cacheByFileKey[cacheKey]) {
            renderPreviewPayload(state.cacheByFileKey[cacheKey]);
            return;
        }

        if (body) {
            body.innerHTML = '<div class="kdv-empty-state">⏳ Membaca dan merender isi file naskah...</div>';
        }

        var url = buildUrl(cfg.endpoints.viewFile, {
            submissionId: state.submissionId,
            submissionFileId: state.activeFileId
        });

        fetch(url, { credentials: "same-origin" })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data && data.ok) {
                    state.cacheByFileKey[cacheKey] = data;
                }
                if (state.activeFileId === Number(fileId)) {
                    renderPreviewPayload(data);
                }
            })
            .catch(function () {
                renderEmptyState("Terjadi kesalahan jaringan saat membaca isi file naskah.");
            });
    }

    function syncContext() {
        var ctx = parseContextFromLocation();
        if (!ctx) {
            if (state.contextKey !== "") {
                state.contextKey = "";
                state.submissionId = 0;
                state.stageId = 0;
                state.files = [];
                state.activeFileId = 0;
                removeInlineFileButtons();
                closeDocsViewer();
            }
            return;
        }

        var nextKey = ctx.submissionId + ":" + ctx.stageId;
        if (nextKey !== state.contextKey) {
            state.contextKey = nextKey;
            state.submissionId = ctx.submissionId;
            state.stageId = ctx.stageId;
            state.files = [];
            state.activeFileId = 0;
            loadFilesList(false);
        }

        injectFileRowButtons();
    }

    function boot() {
        installKdvIsolationShield();
        syncContext();

        var observer = new MutationObserver(function () {
            clearTimeout(observer._kdvTimer);
            observer._kdvTimer = setTimeout(syncContext, 250);
        });
        if (document.body) {
            observer.observe(document.body, { childList: true, subtree: true });
        }

        window.addEventListener("popstate", syncContext);
        setInterval(syncContext, 1500);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", boot);
    } else {
        boot();
    }
})();
