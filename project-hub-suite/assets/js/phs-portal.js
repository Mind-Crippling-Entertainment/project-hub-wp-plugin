(function () {
  const cfg = window.PhsPortalConfig || {};
  const PROJECT_ID = Number(cfg.projectId || 0);
  const REST_BASE = cfg.restBase || "/wp-json/project-hub/v1/";
  const CURRENCY = cfg.currency || "USD";
  const MIN_AMOUNT = Number(cfg.minAmount || 1);
  const MAX_AMOUNT = Number(cfg.maxAmount || 10000);
  const MANIFEST_URL = cfg.manifestUrl || "";
  const PAYWALL = cfg.paywall || null;

  let summaryData = null;
  let activeFilter = "all";
  let chartInst = null;

  function fmtMoney(n) {
    return new Intl.NumberFormat(undefined, { style: "currency", currency: CURRENCY }).format(Number(n || 0));
  }

  function fmtBytes(n) {
    const b = Number(n || 0);
    if (!b) return "—";
    if (b < 1024) return b + " B";
    if (b < 1048576) return (b / 1024).toFixed(1) + " KB";
    return (b / 1048576).toFixed(2) + " MB";
  }

  function esc(s) {
    return String(s ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function safeHttpUrl(u) {
    if (!u || typeof u !== "string") return "";
    try {
      const parsed = new URL(u.trim(), window.location.origin);
      if (parsed.protocol === "https:" || parsed.protocol === "http:") {
        return parsed.href;
      }
    } catch (_) {}
    return "";
  }

  function showBanner(id, msg, isErr) {
    const el = document.getElementById(id);
    if (!el) return;
    el.textContent = msg;
    el.className = "phs-banner show " + (isErr ? "phs-err" : "phs-ok");
  }

  async function apiPost(ep, body) {
    const res = await fetch(REST_BASE + ep, {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        "X-WP-Nonce": cfg.nonce || "",
      },
      body: JSON.stringify(body || {}),
    });
    return res.json();
  }

  // 1. Tab switching with ?tab= URL sync
  function activateTab(tabName) {
    const tabBtns = document.querySelectorAll("[data-phs-tab]");
    const panes = document.querySelectorAll("[data-phs-pane]");
    let found = false;
    tabBtns.forEach((b) => {
      const match = b.getAttribute("data-phs-tab") === tabName;
      if (match) found = true;
      b.classList.toggle("is-active", match);
    });
    if (!found) return;
    panes.forEach((p) => {
      p.classList.toggle("is-active", p.getAttribute("data-phs-pane") === tabName);
    });
    try {
      const url = new URL(window.location.href);
      url.searchParams.set("tab", tabName);
      window.history.replaceState({}, "", url.toString());
    } catch (_) {}
  }

  document.querySelectorAll("[data-phs-tab]").forEach((btn) => {
    btn.addEventListener("click", () => activateTab(btn.getAttribute("data-phs-tab")));
  });
  document.querySelectorAll("[data-phs-goto]").forEach((btn) => {
    btn.addEventListener("click", () => activateTab(btn.getAttribute("data-phs-goto")));
  });

  const initialTab = new URLSearchParams(window.location.search).get("tab");
  if (initialTab) activateTab(initialTab);

  // 2. Live Manifest Downloads
  function resolveAsset(manifestUrl, rel) {
    if (!rel) return "";
    if (/^https?:\/\//i.test(rel)) return safeHttpUrl(rel);
    const clean = manifestUrl.split("?")[0];
    const dir = clean.slice(0, clean.lastIndexOf("/") + 1);
    if (dir.toLowerCase().endsWith("/patches/") && /^(patches|releases)\//i.test(rel)) {
      return safeHttpUrl(dir.slice(0, -"patches/".length) + rel);
    }
    return safeHttpUrl(dir + rel);
  }

  const copyBtn = document.getElementById("phsCopyManifest");
  const manInput = document.getElementById("phsManifestInput");
  if (copyBtn && manInput) {
    copyBtn.addEventListener("click", async () => {
      try {
        await navigator.clipboard.writeText(manInput.value);
        copyBtn.textContent = "Copied!";
        setTimeout(() => (copyBtn.textContent = "Copy"), 1500);
      } catch (_) {}
    });
  }

  function platformTitle(key, platObj) {
    if (platObj && (platObj.name || platObj.label || platObj.display_name)) {
      return String(platObj.name || platObj.label || platObj.display_name);
    }
    const map = {
      win64: "Windows (64-bit)",
      win32: "Windows (32-bit)",
      win_arm64: "Windows (ARM64)",
      windows: "Windows",
      linux64: "Linux (x64)",
      linux_x64: "Linux (x64)",
      linux_arm64: "Linux (ARM64)",
      linux: "Linux",
      macos: "macOS (Universal)",
      macos_arm64: "macOS (Apple Silicon)",
      macos_x64: "macOS (Intel)",
      macos_intel: "macOS (Intel)",
      darwin: "macOS",
      android: "Android",
      ios: "iOS",
      steamos: "SteamOS / Steam Deck",
      web: "Web Build",
    };
    const k = String(key || "").toLowerCase();
    if (map[k]) return map[k];
    return String(key || "Download")
      .replace(/[_-]+/g, " ")
      .replace(/\b\w/g, (c) => c.toUpperCase());
  }

  function fileExtHint(url) {
    const clean = String(url || "").split("?")[0];
    if (/\.tar\.gz$/i.test(clean)) return ".tar.gz";
    const m = clean.match(/(\.[a-z0-9]{2,6})$/i);
    return m ? m[1] : "";
  }

  function collectPlatformButtons(manifestUrl, platObj, fallbackLabel) {
    const btns = [];
    const seen = new Set();
    const pushBtn = (rel, label, sizeBytes, variant) => {
      const href = resolveAsset(manifestUrl, rel);
      if (!href || seen.has(href)) return;
      seen.add(href);
      const sizeTxt = sizeBytes ? " (" + fmtBytes(sizeBytes) + ")" : "";
      btns.push({ href, label: label + sizeTxt, variant: variant || "" });
    };

    if (!platObj || typeof platObj !== "object") return btns;

    if (platObj.installer_download_url) {
      const ext = fileExtHint(platObj.installer_download_url);
      pushBtn(
        platObj.installer_download_url,
        platObj.installer_label || ("Download Installer" + (ext ? " (" + ext + ")" : "")),
        platObj.installer_size_bytes,
        "phs-btn-primary"
      );
    }
    if (platObj.full_download_url) {
      const ext = fileExtHint(platObj.full_download_url);
      const defaultLbl = platObj.installer_download_url
        ? ("Portable" + (ext ? " (" + ext + ")" : ""))
        : ((fallbackLabel || "Download") + (ext ? " (" + ext + ")" : ""));
      pushBtn(
        platObj.full_download_url,
        platObj.full_label || defaultLbl,
        platObj.full_size_bytes,
        platObj.installer_download_url ? "" : "phs-btn-primary"
      );
    }
    if (platObj.portable_download_url) {
      const ext = fileExtHint(platObj.portable_download_url);
      pushBtn(
        platObj.portable_download_url,
        platObj.portable_label || ("Portable" + (ext ? " (" + ext + ")" : "")),
        platObj.portable_size_bytes,
        ""
      );
    }
    if (platObj.download_url || platObj.url) {
      const u = platObj.download_url || platObj.url;
      const ext = fileExtHint(u);
      pushBtn(
        u,
        platObj.download_label || ((fallbackLabel || "Download") + (ext ? " (" + ext + ")" : "")),
        platObj.size_bytes,
        btns.length === 0 ? "phs-btn-primary" : ""
      );
    }

    const extraList = Array.isArray(platObj.downloads)
      ? platObj.downloads
      : (Array.isArray(platObj.files) ? platObj.files : (Array.isArray(platObj.builds) ? platObj.builds : []));
    extraList.forEach((item, idx) => {
      if (!item || typeof item !== "object") return;
      const u = item.url || item.download_url || item.file || "";
      if (!u) return;
      const ext = fileExtHint(u);
      const lbl = item.label || item.name || item.title || ("Download" + (ext ? " (" + ext + ")" : ""));
      pushBtn(u, lbl, item.size_bytes || item.size, btns.length === 0 && idx === 0 ? "phs-btn-primary" : "");
    });

    const patches = Array.isArray(platObj.xdelta_patches)
      ? platObj.xdelta_patches
      : (Array.isArray(platObj.patches) ? platObj.patches : []);
    if (patches[0]) {
      const xp = patches[0];
      const lbl = xp.from_version && xp.to_version
        ? ("Patch v" + xp.from_version + "→" + xp.to_version)
        : "Latest xdelta3 Patch";
      pushBtn(xp.url || xp.file, lbl, xp.size_bytes, "phs-btn-accent");
    }

    return btns;
  }

  function renderPlatformCardHtml(card) {
    const metaLines = [];
    if (card.version || card.channel) {
      metaLines.push(`<div>Version: <strong>${esc(card.version || "Latest")}</strong>${card.channel ? ` | Channel: <strong>${esc(card.channel)}</strong>` : ""}</div>`);
    }
    if (card.size || card.minBase) {
      metaLines.push(`<div>${card.size ? `Size: <strong>${esc(fmtBytes(card.size))}</strong>` : ""}${card.size && card.minBase ? " | " : ""}${card.minBase ? `Min Base: <strong>${esc(card.minBase)}</strong>` : ""}</div>`);
    }
    if (card.releasedAt) {
      metaLines.push(`<div>Released: <strong>${esc(card.releasedAt)}</strong></div>`);
    }
    if (card.sha) {
      metaLines.push(`<div>SHA-256: <code>${esc(card.sha.slice(0, 16))}…</code></div>`);
    }

    const btnsHtml = card.buttons.length
      ? card.buttons.map((b) => `<a class="phs-btn ${esc(b.variant)}" href="${esc(b.href)}" rel="noopener">${esc(b.label)}</a>`).join("")
      : '<span class="phs-sub" style="margin:0;">No files published for this platform yet.</span>';

    return `
      <div class="phs-card">
        <h2>${esc(card.title)}</h2>
        ${card.description ? `<p class="phs-sub">${esc(card.description)}</p>` : ""}
        ${metaLines.length ? `<div class="phs-meta">${metaLines.join("")}</div>` : ""}
        <div class="phs-btn-row">${btnsHtml}</div>
      </div>
    `;
  }

  async function loadManifest(overrideUrl, targetContainerId) {
    const targetUrl = overrideUrl || MANIFEST_URL;
    if (!targetUrl) return;
    try {
      const sep = targetUrl.includes("?") ? "&" : "?";
      const fetchOpts = { cache: "no-store" };
      if (REST_BASE && targetUrl.startsWith(REST_BASE) && cfg.nonce) {
        fetchOpts.headers = { "X-WP-Nonce": cfg.nonce };
      }
      const res = await fetch(targetUrl + sep + "t=" + Date.now(), fetchOpts);
      if (!res.ok) {
        let detail = "HTTP " + res.status;
        try {
          const errJson = await res.json();
          if (errJson && errJson.error) detail += " — " + errJson.error;
        } catch (_) {}
        throw new Error(detail);
      }
      const m = await res.json();
      const ver = m.latest_version ? "v" + m.latest_version : "Latest";
      const pill = document.getElementById("phsVersionPill");
      if (pill) {
        const baseText = pill.textContent.trim();
        pill.textContent = baseText && !baseText.startsWith("Latest Release:")
          ? "Latest Release: " + ver + " • " + baseText
          : "Latest Release: " + ver;
      }

      const notesEl = document.getElementById("phsReleaseNotes");
      if (notesEl) notesEl.textContent = m.release_notes || "No release notes provided.";

      const channel = m.channel || "stable";
      const minBase = m.min_base_version ? "v" + m.min_base_version : "";
      const releasedAt = m.released_at ? new Date(m.released_at).toLocaleDateString() : "";

      const cards = [];
      const patchRows = [];
      const plats = m.platforms && typeof m.platforms === "object" && !Array.isArray(m.platforms) ? m.platforms : null;

      if (plats && Object.keys(plats).length > 0) {
        for (const [key, platObj] of Object.entries(plats)) {
          if (!platObj || typeof platObj !== "object") continue;
          const title = platformTitle(key, platObj);
          const buttons = collectPlatformButtons(targetUrl, platObj, "Download " + title);
          const pVer = platObj.latest_version ? "v" + platObj.latest_version : ver;
          const pSize = platObj.installer_size_bytes || platObj.full_size_bytes || platObj.size_bytes || 0;
          const pSha = platObj.installer_sha256 || platObj.full_sha256 || platObj.sha256 || "";

          cards.push({
            title,
            description: platObj.description || "",
            version: pVer,
            channel,
            size: pSize,
            minBase,
            releasedAt: platObj.released_at ? new Date(platObj.released_at).toLocaleDateString() : releasedAt,
            sha: pSha,
            buttons,
          });

          const pList = Array.isArray(platObj.xdelta_patches)
            ? platObj.xdelta_patches
            : (Array.isArray(platObj.patches) ? platObj.patches : []);
          for (const xp of pList) {
            patchRows.push({
              ver: "v" + (xp.from_version || "?") + " → v" + (xp.to_version || "?"),
              kind: "XDELTA3 (" + key.toUpperCase() + ")",
              size: xp.size_bytes,
              notes: xp.notes || m.release_notes || "—",
              sha: xp.sha256 || "",
              dl: resolveAsset(targetUrl, xp.url || xp.file || ""),
            });
          }
        }
      } else if (Array.isArray(m.downloads) || Array.isArray(m.builds) || Array.isArray(m.files)) {
        const list = m.downloads || m.builds || m.files;
        list.forEach((item, idx) => {
          if (!item || typeof item !== "object") return;
          const title = platformTitle(item.platform || item.os || ("Build " + (idx + 1)), item);
          const buttons = collectPlatformButtons(targetUrl, item, "Download " + title);
          cards.push({
            title,
            description: item.description || "",
            version: item.version ? "v" + item.version : ver,
            channel,
            size: item.size_bytes || item.size || 0,
            minBase,
            releasedAt,
            sha: item.sha256 || "",
            buttons,
          });
        });
      }

      // Fallback to top-level schema v1 fields if no platform cards were found
      if (!cards.length && (m.installer_download_url || m.full_download_url || m.download_url)) {
        const buttons = collectPlatformButtons(targetUrl, m, "Download");
        cards.push({
          title: m.product || "Latest Release",
          description: "",
          version: ver,
          channel,
          size: m.installer_size_bytes || m.full_size_bytes || m.size_bytes || 0,
          minBase,
          releasedAt,
          sha: m.installer_sha256 || m.full_sha256 || m.sha256 || "",
          buttons,
        });
      }

      // Include any top-level patches array
      if (Array.isArray(m.patches)) {
        for (const xp of m.patches) {
          patchRows.push({
            ver: "v" + (xp.from_version || "?") + " → v" + (xp.to_version || "?"),
            kind: (xp.type || "PATCH").toUpperCase(),
            size: xp.size_bytes,
            notes: xp.notes || m.release_notes || "—",
            sha: xp.sha256 || "",
            dl: resolveAsset(targetUrl, xp.url || xp.file || ""),
          });
        }
      }

      const cardsEl = document.getElementById(targetContainerId || "phsPlatformCards");
      if (cardsEl) {
        if (!cards.length) {
          cardsEl.innerHTML = '<div class="phs-card"><h2>No Downloads Found</h2><p class="phs-sub">The manifest loaded, but did not list any downloadable builds.</p></div>';
        } else {
          cardsEl.innerHTML = cards.map(renderPlatformCardHtml).join("");
        }
      }

      const tbody = document.getElementById("phsPatchTbody");
      if (tbody) {
        if (!patchRows.length) {
          tbody.innerHTML = '<tr><td colspan="5" style="color:var(--phs-muted);">No delta patches published yet.</td></tr>';
        } else {
          tbody.innerHTML = patchRows.map((r) => `
            <tr>
              <td><strong>${esc(r.ver)}</strong></td>
              <td><code>${esc(r.kind)}</code></td>
              <td>${fmtBytes(r.size)}</td>
              <td>${esc(r.notes)}</td>
              <td>${r.sha ? `<code>${esc(r.sha.slice(0, 16))}…</code> ` : ""}${r.dl ? `<a class="phs-btn" style="padding:4px 10px; font-size:0.8rem;" href="${esc(r.dl)}">Download</a>` : ""}</td>
            </tr>
          `).join("");
        }
      }
    } catch (err) {
      const msg = "Could not load manifest.json (" + err.message + ").";
      showBanner("phsDlError", msg, true);
      const cardsEl = document.getElementById(targetContainerId || "phsPlatformCards");
      if (cardsEl && !document.getElementById("phsDlError")) {
        cardsEl.innerHTML = `<div class="phs-card"><h2>Download Manifest Error</h2><p class="phs-sub" style="color:#fecaca;">${esc(msg)}</p></div>`;
      }
    }
  }

  // 3. Tracker & Donations State
  const donateAmtInput = document.getElementById("phsDonateAmount");
  const donateTypeSel = document.getElementById("phsDonateType");
  const targetWrap = document.getElementById("phsTargetItemWrap");
  const targetSel = document.getElementById("phsDonateTargetItem");
  const chkAnonDonate = document.getElementById("phsDonateAnon");
  const donorNameWrap = document.getElementById("phsDonorNameWrap");
  const chkAnonItem = document.getElementById("phsItemAnon");
  const itemAuthorWrap = document.getElementById("phsItemAuthorWrap");

  document.querySelectorAll(".phs-preset-row .phs-preset-btn").forEach((b) => {
    b.addEventListener("click", () => {
      document.querySelectorAll(".phs-preset-row .phs-preset-btn").forEach((x) => x.classList.remove("active"));
      b.classList.add("active");
      if (donateAmtInput) donateAmtInput.value = Number(b.dataset.amt).toFixed(2);
    });
  });

  if (chkAnonDonate && donorNameWrap) {
    chkAnonDonate.addEventListener("change", () => {
      donorNameWrap.style.display = chkAnonDonate.checked ? "none" : "block";
    });
  }
  if (chkAnonItem && itemAuthorWrap) {
    chkAnonItem.addEventListener("change", () => {
      itemAuthorWrap.style.display = chkAnonItem.checked ? "none" : "block";
    });
  }

  function refreshSponsorDropdown() {
    if (!donateTypeSel || !targetWrap || !targetSel) return;
    const dtype = donateTypeSel.value;
    if (dtype === "general") {
      targetWrap.style.display = "none";
      return;
    }
    targetWrap.style.display = "block";
    const wantType = dtype === "bug_fix" ? "bug" : "feature";
    const items = (summaryData && summaryData.tracker_items ? summaryData.tracker_items : [])
      .filter((i) => i.item_type === wantType);
    const prev = targetSel.value;
    targetSel.innerHTML = '<option value="">— Choose an item —</option>' +
      items.map((i) => `<option value="${i.id}">#${i.id}: ${esc(i.title)} (${esc(i.status)})</option>`).join("");
    if (prev) targetSel.value = prev;
  }

  if (donateTypeSel) {
    donateTypeSel.addEventListener("change", refreshSponsorDropdown);
  }

  document.querySelectorAll("[data-phs-filter]").forEach((btn) => {
    btn.addEventListener("click", () => {
      document.querySelectorAll("[data-phs-filter]").forEach((b) => b.classList.remove("active"));
      btn.classList.add("active");
      activeFilter = btn.getAttribute("data-phs-filter") || "all";
      renderTrackerList();
    });
  });

  function renderTrackerList() {
    const listEl = document.getElementById("phsTrackerList");
    if (!listEl || !summaryData) return;
    const all = summaryData.tracker_items || [];
    const filtered = activeFilter === "all" ? all : all.filter((i) => i.item_type === activeFilter);
    if (!filtered.length) {
      listEl.innerHTML = '<div style="color:var(--phs-muted);">No matching bugs or feature requests yet.</div>';
      return;
    }
    listEl.innerHTML = filtered.map((it) => {
      const isBug = it.item_type === "bug";
      return `
        <div class="phs-tracker-item">
          <button type="button" class="phs-vote-box" data-vote="${it.id}">
            <span class="phs-vote-num">&uarr; ${Number(it.votes || 0)}</span>
            <span style="font-size:0.7rem; color:var(--phs-muted);">VOTE</span>
          </button>
          <div style="flex:1; min-width:0;">
            <div style="display:flex; justify-content:space-between; gap:8px; flex-wrap:wrap; align-items:center;">
              <strong style="color:#f8fbff;">#${it.id} ${esc(it.title)}</strong>
              <button type="button" class="phs-btn" style="padding:4px 10px; font-size:0.78rem;" data-sponsor-id="${it.id}" data-sponsor-type="${isBug ? "bug_fix" : "feature"}">
                Sponsor ${isBug ? "Fix" : "Feature"}
              </button>
            </div>
            <p style="margin:6px 0 0; color:var(--phs-muted); font-size:0.88rem;">${esc(it.description)}</p>
            <div class="phs-pill-row">
              <span class="phs-pill ${isBug ? "bug" : "feature"}">${isBug ? "Bug / Issue" : "Feature"}</span>
              <span class="phs-pill">${esc(it.status || "Open")}</span>
              <span class="phs-pill">${esc(it.priority || "Normal")}</span>
              <span class="phs-pill">${esc(it.category || "General")}</span>
              <span class="phs-pill">By ${esc(it.author_name || "Anonymous")}</span>
              ${Number(it.backed_amount || 0) > 0 ? `<span class="phs-pill backed">Backed ${fmtMoney(it.backed_amount)}</span>` : ""}
            </div>
          </div>
        </div>
      `;
    }).join("");

    listEl.querySelectorAll("[data-vote]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const res = await apiPost("vote-item", { project_id: PROJECT_ID, item_id: Number(btn.getAttribute("data-vote")) });
        if (res.summary) renderSummary(res.summary);
      });
    });

    listEl.querySelectorAll("[data-sponsor-id]").forEach((btn) => {
      btn.addEventListener("click", () => {
        const itemId = btn.getAttribute("data-sponsor-id");
        const dtype = btn.getAttribute("data-sponsor-type");
        if (donateTypeSel) donateTypeSel.value = dtype;
        refreshSponsorDropdown();
        if (targetSel) targetSel.value = itemId;
        activateTab("donate");
      });
    });
  }

  function renderChart(contributors) {
    const chk = document.getElementById("phsShowAnonChart");
    const incAnon = chk ? chk.checked : true;
    const filtered = contributors.filter((c) => incAnon || !c.is_anonymous).slice(0, 12);

    const canvas = document.getElementById("phsContribChart");
    if (canvas && window.Chart) {
      if (chartInst) chartInst.destroy();
      chartInst = new window.Chart(canvas.getContext("2d"), {
        type: "bar",
        data: {
          labels: filtered.length ? filtered.map((c) => c.name) : ["No contributions yet"],
          datasets: [{
            label: "Total (" + CURRENCY + ")",
            data: filtered.length ? filtered.map((c) => c.total_amount) : [0],
            backgroundColor: filtered.length ? filtered.map((c, idx) => c.is_anonymous ? "rgba(148,163,184,0.7)" : `hsla(${195 + idx * 14},85%,60%,0.85)`) : ["rgba(56,189,248,0.25)"],
            borderRadius: 6,
          }],
        },
        options: {
          indexAxis: "y",
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false } },
          scales: {
            x: { beginAtZero: true, ticks: { color: "#93a7c6" }, grid: { color: "rgba(36,54,86,0.5)" } },
            y: { ticks: { color: "#e6eefb" }, grid: { display: false } },
          },
        },
      });
    }

    const tbody = document.getElementById("phsContribTbody");
    if (!tbody) return;
    tbody.innerHTML = filtered.length
      ? filtered.map((c, i) => `<tr><td>${i + 1}</td><td><strong>${esc(c.name)}</strong></td><td>${c.donation_count}</td><td style="color:#86efac; font-weight:600;">${fmtMoney(c.total_amount)}</td></tr>`).join("")
      : '<tr><td colspan="4" style="color:var(--phs-muted);">No contributions yet.</td></tr>';
  }

  const chkShowAnon = document.getElementById("phsShowAnonChart");
  if (chkShowAnon) {
    chkShowAnon.addEventListener("change", () => {
      if (summaryData) renderChart(summaryData.contributors || []);
    });
  }

  function renderSummary(data) {
    summaryData = data;
    const raised = Number(data.total_raised || 0);
    const pct = Number(data.goal_percent || 0);

    document.querySelectorAll(".phs-js-raised").forEach((el) => (el.textContent = fmtMoney(raised)));
    document.querySelectorAll(".phs-js-pct").forEach((el) => (el.textContent = String(pct)));
    document.querySelectorAll(".phs-js-bar").forEach((el) => (el.style.width = pct + "%"));

    const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = String(v); };
    setTxt("phsTabRaisedBadge", fmtMoney(raised));
    setTxt("phsTabTrackerCount", (data.tracker_items || []).length);
    setTxt("phsStatBugs", data.bug_count || 0);
    setTxt("phsStatFeats", data.feature_count || 0);
    setTxt("phsStatDonations", data.donation_count || 0);

    renderTrackerList();
    refreshSponsorDropdown();
    renderChart(data.contributors || []);

    const feed = document.getElementById("phsRecentFeed");
    const recent = data.recent_donations || [];
    if (feed) {
      feed.innerHTML = recent.length
        ? recent.map((d) => `
            <div class="phs-feed-item">
              <div style="display:flex; justify-content:space-between; gap:8px; font-weight:600;">
                <span>${esc(d.display_name)} <small style="color:var(--phs-accent);">(${esc(d.donation_type)})</small></span>
                <span style="color:#86efac;">${fmtMoney(d.amount)}</span>
              </div>
              ${d.message ? `<div style="color:var(--phs-muted); font-size:0.84rem; margin-top:4px;">${esc(d.message)}</div>` : ""}
            </div>
          `).join("")
        : '<div style="color:var(--phs-muted);">No donations recorded yet.</div>';
    }
  }

  const trackerForm = document.getElementById("phsTrackerForm");
  if (trackerForm) {
    trackerForm.addEventListener("submit", async (e) => {
      e.preventDefault();
      try {
        const res = await apiPost("submit-item", {
          project_id: PROJECT_ID,
          website: document.getElementById("phsWebsiteHp").value,
          item_type: document.getElementById("phsItemType").value,
          title: document.getElementById("phsItemTitle").value,
          category: document.getElementById("phsItemCategory").value,
          priority: document.getElementById("phsItemPriority").value,
          description: document.getElementById("phsItemDesc").value,
          is_anonymous: chkAnonItem.checked,
          author_name: document.getElementById("phsItemAuthor").value,
        });
        if (!res.ok) {
          showBanner("phsTrackerBanner", res.error || "Could not submit item.", true);
          return;
        }
        trackerForm.reset();
        if (itemAuthorWrap) itemAuthorWrap.style.display = "block";
        showBanner("phsTrackerBanner", "Submitted! Thank you.", false);
        if (res.summary) renderSummary(res.summary);
      } catch (_) {
        showBanner("phsTrackerBanner", "Network error submitting item.", true);
      }
    });
  }

  // 4. PayPal Smart Buttons
  if (window.paypal && document.getElementById("phsPaypalButtons")) {
    window.paypal.Buttons({
      style: { layout: "vertical", color: "gold", shape: "rect", label: "donate" },
      createOrder: async () => {
        const amount = Number(donateAmtInput.value);
        if (!amount || amount < MIN_AMOUNT || amount > MAX_AMOUNT) {
          showBanner("phsDonateBanner", `Enter a valid amount between ${fmtMoney(MIN_AMOUNT)} and ${fmtMoney(MAX_AMOUNT)}.`, true);
          throw new Error("Invalid amount");
        }
        const dtype = donateTypeSel ? donateTypeSel.value : "general";
        if (dtype !== "general" && (!targetSel || !targetSel.value)) {
          showBanner("phsDonateBanner", "Please select a specific bug or feature to sponsor (or switch to Basic Donation).", true);
          throw new Error("Missing sponsor target");
        }
        const res = await apiPost("create-order", {
          project_id: PROJECT_ID,
          amount,
          donation_type: dtype,
        });
        if (!res.ok || !res.order_id) {
          showBanner("phsDonateBanner", res.error || "Could not start PayPal checkout.", true);
          throw new Error(res.error || "create-order failed");
        }
        return res.order_id;
      },
      onApprove: async (data) => {
        const res = await apiPost("capture-order", {
          project_id: PROJECT_ID,
          order_id: data.orderID,
          donation_type: donateTypeSel ? donateTypeSel.value : "general",
          tracker_item_id: targetSel && targetSel.value ? Number(targetSel.value) : null,
          is_anonymous: chkAnonDonate.checked,
          display_name: document.getElementById("phsDonorName").value,
          message: document.getElementById("phsDonorMsg").value,
        });
        if (!res.ok) {
          showBanner("phsDonateBanner", res.error || "Could not verify payment.", true);
          return;
        }
        showBanner("phsDonateBanner", `Thank you, ${res.display_name}! Your ${fmtMoney(res.amount)} contribution is recorded.`, false);
        document.getElementById("phsDonorMsg").value = "";
        if (res.summary) renderSummary(res.summary);
      },
      onError: () => showBanner("phsDonateBanner", "PayPal checkout cancelled or failed.", true),
    }).render("#phsPaypalButtons");
  }

  // 5. Paywall Gated Downloads (Set Price, PWYW, Sales & Discount Codes)
  let appliedDiscount = null;

  function getPaywallBaseAmount() {
    if (!PAYWALL) return 0;
    if (PAYWALL.mode === "pwyw") {
      const inp = document.getElementById("phsPayCustomAmount");
      const v = inp ? Number(inp.value) : Number(PAYWALL.effective_price || 0);
      return Number.isFinite(v) && v >= 0 ? Math.round(v * 100) / 100 : 0;
    }
    return Number(PAYWALL.effective_price || 0);
  }

  function updatePaywallSummaryUI() {
    if (!PAYWALL || !PAYWALL.enabled) return;
    const base = getPaywallBaseAmount();
    let discAmt = 0;

    if (appliedDiscount) {
      if (appliedDiscount.discount_type === "free") {
        discAmt = base;
      } else if (appliedDiscount.discount_type === "percent") {
        const pct = Math.min(100, Math.max(0, Number(appliedDiscount.discount_value || 0)));
        discAmt = Math.round(base * (pct / 100) * 100) / 100;
      } else {
        discAmt = Math.min(base, Math.max(0, Number(appliedDiscount.discount_value || 0)));
      }
    }

    const finalAmt = Math.max(0, Math.round((base - discAmt) * 100) / 100);
    const subEl = document.getElementById("phsPaySubtotal");
    const discRow = document.getElementById("phsPayDiscountRow");
    const discLbl = document.getElementById("phsPayDiscountLabel");
    const discAmtEl = document.getElementById("phsPayDiscountAmt");
    const totalEl = document.getElementById("phsPayTotal");
    const freeWrap = document.getElementById("phsPayFreeWrap");
    const paidWrap = document.getElementById("phsPayPaidWrap");

    if (subEl) subEl.textContent = fmtMoney(base);
    if (discRow) discRow.style.display = appliedDiscount ? "flex" : "none";
    if (discLbl && appliedDiscount) discLbl.textContent = `Discount (${appliedDiscount.code} — ${appliedDiscount.discount_label})`;
    if (discAmtEl) discAmtEl.textContent = "-" + fmtMoney(discAmt);
    if (totalEl) totalEl.textContent = finalAmt <= 0 ? "FREE" : fmtMoney(finalAmt);

    if (freeWrap) freeWrap.style.display = finalAmt <= 0 ? "block" : "none";
    if (paidWrap) paidWrap.style.display = finalAmt <= 0 ? "none" : "block";
  }

  function applyUnlockedPayload(payload) {
    if (!payload || !payload.unlocked) return;
    if (payload.unlock_token && PROJECT_ID) {
      try {
        window.localStorage.setItem("phs_unlock_" + PROJECT_ID, payload.unlock_token);
      } catch (_) {}
    }

    const gate = document.getElementById("phsPaywallGate");
    const unlockedBox = document.getElementById("phsUnlockedBox");
    const directWrap = document.getElementById("phsUnlockedDirectWrap");
    const directLink = document.getElementById("phsUnlockedDirectLink");
    const noteEl = document.getElementById("phsUnlockedNote");

    if (gate) gate.style.display = "none";
    if (unlockedBox) unlockedBox.style.display = "block";

    const safeDlUrl = safeHttpUrl(payload.download_url);
    const safeManUrl = safeHttpUrl(payload.manifest_url);
    const safeProjUrl = safeHttpUrl(payload.project_url);

    if (safeDlUrl && directLink && directWrap) {
      directLink.href = safeDlUrl;
      if (payload.download_label) directLink.textContent = payload.download_label;
      directWrap.style.display = "flex";
    }

    if (noteEl) {
      if (payload.expires_at) {
        noteEl.textContent = "Your download access is unlocked in this browser until " + new Date(payload.expires_at).toLocaleString() + ".";
      } else {
        noteEl.textContent = "Lifetime download access unlocked in this browser (never expires).";
      }
    }

    if (safeManUrl) {
      const mWrap = document.getElementById("phsManifestWrap");
      const mInput = document.getElementById("phsManifestInput");
      const mRaw = document.getElementById("phsManifestRawLink");
      const compactGrid = document.getElementById("phsUnlockedManifestGrid");
      if (mWrap) {
        mWrap.style.display = "block";
        if (mInput) mInput.value = safeManUrl;
        if (mRaw) mRaw.href = safeManUrl;
        loadManifest(safeManUrl, "phsPlatformCards");
      } else if (compactGrid) {
        compactGrid.style.display = "grid";
        compactGrid.innerHTML = '<div class="phs-card"><h2>Loading Releases…</h2><p class="phs-sub">Fetching available OS builds…</p></div>';
        loadManifest(safeManUrl, "phsUnlockedManifestGrid");
      } else if (!safeDlUrl && directLink && directWrap) {
        directLink.href = safeProjUrl || safeManUrl;
        directLink.textContent = safeProjUrl ? "Open Unlocked Downloads →" : "Open Release Manifest →";
        directWrap.style.display = "flex";
      }
    }
  }

  function initPaywall() {
    if (!PAYWALL || !PAYWALL.enabled) return;

    const pwywInput = document.getElementById("phsPayCustomAmount");
    const pwywBtns = document.querySelectorAll(".phs-pwyw-presets [data-pwyw-amt]");
    pwywBtns.forEach((btn) => {
      btn.addEventListener("click", () => {
        pwywBtns.forEach((b) => b.classList.remove("active"));
        btn.classList.add("active");
        if (pwywInput) pwywInput.value = Number(btn.getAttribute("data-pwyw-amt") || 0).toFixed(2);
        updatePaywallSummaryUI();
      });
    });
    if (pwywInput) {
      pwywInput.addEventListener("input", () => {
        pwywBtns.forEach((b) => b.classList.remove("active"));
        updatePaywallSummaryUI();
      });
    }

    const discInput = document.getElementById("phsDiscountInput");
    const applyBtn = document.getElementById("phsApplyDiscountBtn");
    const removeBtn = document.getElementById("phsRemoveDiscountBtn");
    const appliedWrap = document.getElementById("phsDiscountAppliedWrap");
    const appliedText = document.getElementById("phsDiscountAppliedText");

    async function validateAndApplyCode() {
      if (!discInput) return;
      const code = discInput.value.trim();
      if (!code) {
        showBanner("phsPaywallBanner", "Please enter a discount code.", true);
        return;
      }
      try {
        const res = await apiPost("paywall/validate-code", {
          project_id: PROJECT_ID,
          code,
          custom_amount: PAYWALL.mode === "pwyw" ? getPaywallBaseAmount() : null,
        });
        if (!res.ok) {
          showBanner("phsPaywallBanner", res.error || "Invalid discount code.", true);
          return;
        }
        appliedDiscount = {
          code: res.discount_code,
          discount_type: res.discount_type,
          discount_value: res.discount_value,
          discount_label: res.discount_label,
          discount_amount: res.discount_amount,
        };
        if (appliedText) {
          appliedText.textContent = `${res.discount_code} applied (${res.discount_label})`;
        }
        if (appliedWrap) appliedWrap.style.display = "inline-flex";
        showBanner("phsPaywallBanner", `Discount code ${res.discount_code} applied!`, false);
        updatePaywallSummaryUI();
      } catch (_) {
        showBanner("phsPaywallBanner", "Network error validating discount code.", true);
      }
    }

    if (applyBtn) applyBtn.addEventListener("click", validateAndApplyCode);
    if (discInput) {
      discInput.addEventListener("keydown", (e) => {
        if (e.key === "Enter") {
          e.preventDefault();
          validateAndApplyCode();
        }
      });
    }
    if (removeBtn) {
      removeBtn.addEventListener("click", () => {
        appliedDiscount = null;
        if (discInput) discInput.value = "";
        if (appliedWrap) appliedWrap.style.display = "none";
        const banner = document.getElementById("phsPaywallBanner");
        if (banner) banner.className = "phs-banner";
        updatePaywallSummaryUI();
      });
    }

    const freeBtn = document.getElementById("phsUnlockFreeBtn");
    if (freeBtn) {
      freeBtn.addEventListener("click", async () => {
        freeBtn.disabled = true;
        try {
          const res = await apiPost("paywall/unlock-free", {
            project_id: PROJECT_ID,
            custom_amount: PAYWALL.mode === "pwyw" ? getPaywallBaseAmount() : null,
            discount_code: appliedDiscount ? appliedDiscount.code : "",
          });
          if (!res.ok) {
            showBanner("phsPaywallBanner", res.error || "Could not unlock download.", true);
            return;
          }
          applyUnlockedPayload(res);
        } catch (_) {
          showBanner("phsPaywallBanner", "Network error unlocking download.", true);
        } finally {
          freeBtn.disabled = false;
        }
      });
    }

    const ppContainer = document.getElementById("phsPaywallPaypalButtons");
    let lastPaywallClaimSecret = "";
    if (window.paypal && ppContainer) {
      window.paypal.Buttons({
        style: {
          layout: "vertical",
          color: PAYWALL.paypal_color || "gold",
          shape: "rect",
          label: PAYWALL.paypal_label || "pay",
        },
        createOrder: async () => {
          const base = getPaywallBaseAmount();
          if (PAYWALL.mode === "pwyw" && base < Number(PAYWALL.effective_min_price || 0)) {
            showBanner("phsPaywallBanner", `Minimum amount is ${fmtMoney(PAYWALL.effective_min_price)}.`, true);
            throw new Error("Below minimum");
          }
          const res = await apiPost("paywall/create-order", {
            project_id: PROJECT_ID,
            custom_amount: PAYWALL.mode === "pwyw" ? base : null,
            discount_code: appliedDiscount ? appliedDiscount.code : "",
          });
          if (!res.ok || !res.order_id) {
            showBanner("phsPaywallBanner", res.error || "Could not start PayPal checkout.", true);
            throw new Error(res.error || "create-order failed");
          }
          lastPaywallClaimSecret = res.claim_secret || "";
          return res.order_id;
        },
        onApprove: async (data) => {
          const res = await apiPost("paywall/capture-order", {
            project_id: PROJECT_ID,
            order_id: data.orderID,
            claim_secret: lastPaywallClaimSecret,
          });
          if (!res.ok) {
            showBanner("phsPaywallBanner", res.error || "Could not verify PayPal payment.", true);
            return;
          }
          applyUnlockedPayload(res);
        },
        onError: () => showBanner("phsPaywallBanner", "PayPal checkout cancelled or failed.", true),
      }).render("#phsPaywallPaypalButtons");
    }

    updatePaywallSummaryUI();
  }

  async function checkSavedUnlock() {
    if (!PAYWALL || !PAYWALL.enabled || !PROJECT_ID) return;
    let savedToken = "";
    try {
      savedToken = window.localStorage.getItem("phs_unlock_" + PROJECT_ID) || "";
    } catch (_) {}
    if (!savedToken) return;
    try {
      const json = await apiPost("paywall/access", {
        project_id: PROJECT_ID,
        token: savedToken,
      });
      if (json && json.ok && json.unlocked) {
        applyUnlockedPayload(json);
      } else {
        try { window.localStorage.removeItem("phs_unlock_" + PROJECT_ID); } catch (_) {}
      }
    } catch (_) {}
  }

  async function init() {
    initPaywall();
    checkSavedUnlock();
    if (MANIFEST_URL) {
      loadManifest(MANIFEST_URL);
    }
    if (!PROJECT_ID) return;
    if (!document.getElementById("phsTrackerList") && !document.getElementById("phsContribChart")) return;
    try {
      const res = await fetch(REST_BASE + "summary?project_id=" + PROJECT_ID + "&t=" + Date.now(), {
        cache: "no-store",
        headers: { "X-WP-Nonce": cfg.nonce || "" },
      });
      if (res.ok) {
        const json = await res.json();
        if (json.ok) renderSummary(json);
      }
    } catch (_) {}
  }

  init();
})();
