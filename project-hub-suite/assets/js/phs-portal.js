(function () {
  const cfg = window.PhsPortalConfig || {};
  const PROJECT_ID = Number(cfg.projectId || 0);
  const REST_BASE = cfg.restBase || "/wp-json/project-hub/v1/";
  const CURRENCY = cfg.currency || "USD";
  const MIN_AMOUNT = Number(cfg.minAmount || 1);
  const MAX_AMOUNT = Number(cfg.maxAmount || 10000);
  const MANIFEST_URL = cfg.manifestUrl || "";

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
    if (/^https?:\/\//i.test(rel)) return rel;
    const clean = manifestUrl.split("?")[0];
    const dir = clean.slice(0, clean.lastIndexOf("/") + 1);
    if (dir.toLowerCase().endsWith("/patches/") && /^(patches|releases)\//i.test(rel)) {
      return dir.slice(0, -"patches/".length) + rel;
    }
    return dir + rel;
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

  async function loadManifest() {
    if (!MANIFEST_URL) return;
    try {
      const res = await fetch(MANIFEST_URL + "?t=" + Date.now(), { cache: "no-store" });
      if (!res.ok) throw new Error("HTTP " + res.status);
      const m = await res.json();
      const ver = m.latest_version ? "v" + m.latest_version : "Latest";
      const pill = document.getElementById("phsVersionPill");
      if (pill) {
        const baseText = pill.textContent.trim();
        pill.textContent = baseText && !baseText.startsWith("Latest Release:")
          ? "Latest Release: " + ver + " • " + baseText
          : "Latest Release: " + ver;
      }

      const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
      setTxt("phsWinVer", ver);
      setTxt("phsChannel", m.channel || "stable");
      setTxt("phsMinBase", m.min_base_version ? "v" + m.min_base_version : "Any");
      const hasInst = Boolean(m.installer_download_url);
      setTxt("phsWinSize", fmtBytes(hasInst ? m.installer_size_bytes : m.full_size_bytes));
      setTxt("phsWinDate", m.released_at ? new Date(m.released_at).toLocaleDateString() : "—");
      const sha = hasInst ? m.installer_sha256 : m.full_sha256;
      setTxt("phsWinSha", sha ? sha.slice(0, 16) + "…" : "—");
      setTxt("phsReleaseNotes", m.release_notes || "No release notes provided.");

      const setLink = (id, rel, label) => {
        const el = document.getElementById(id);
        if (!el || !rel) return;
        el.href = resolveAsset(MANIFEST_URL, rel);
        if (label) el.textContent = label;
        el.classList.remove("phs-disabled");
      };

      if (hasInst) setLink("phsBtnWinInst", m.installer_download_url, "Download Installer (" + fmtBytes(m.installer_size_bytes) + ")");
      if (m.full_download_url) setLink("phsBtnWinZip", m.full_download_url, "Portable .zip (" + fmtBytes(m.full_size_bytes) + ")");

      const plats = m.platforms && typeof m.platforms === "object" ? m.platforms : {};
      const winP = plats.win64 || {};
      const linP = plats.linux64 || {};
      const macP = plats.macos || {};

      if (linP.full_download_url) setLink("phsBtnLinuxFull", linP.full_download_url, "Download Linux (" + fmtBytes(linP.full_size_bytes) + ")");
      if (macP.full_download_url) setLink("phsBtnMacFull", macP.full_download_url, "Download macOS (" + fmtBytes(macP.full_size_bytes) + ")");

      const winX = Array.isArray(winP.xdelta_patches) ? winP.xdelta_patches : [];
      const linX = Array.isArray(linP.xdelta_patches) ? linP.xdelta_patches : [];
      const macX = Array.isArray(macP.xdelta_patches) ? macP.xdelta_patches : [];
      if (winX[0]) setLink("phsBtnWinPatch", winX[0].url || winX[0].file, "Patch v" + winX[0].from_version + "→" + winX[0].to_version);
      if (linX[0]) setLink("phsBtnLinuxPatch", linX[0].url || linX[0].file, "xdelta3 Patch (" + fmtBytes(linX[0].size_bytes) + ")");
      if (macX[0]) setLink("phsBtnMacPatch", macX[0].url || macX[0].file, "xdelta3 Patch (" + fmtBytes(macX[0].size_bytes) + ")");

      const rows = [];
      for (const [pn, list] of [["WIN64", winX], ["LINUX64", linX], ["MACOS", macX]]) {
        for (const xp of list) {
          rows.push({
            ver: "v" + (xp.from_version || "?") + " → v" + (xp.to_version || "?"),
            kind: "XDELTA3 (" + pn + ")",
            size: xp.size_bytes,
            notes: xp.notes || m.release_notes || "—",
            sha: xp.sha256 || "",
            dl: resolveAsset(MANIFEST_URL, xp.url || xp.file || ""),
          });
        }
      }
      const tbody = document.getElementById("phsPatchTbody");
      if (tbody) {
        if (!rows.length) {
          tbody.innerHTML = '<tr><td colspan="5" style="color:var(--phs-muted);">No delta patches published yet.</td></tr>';
        } else {
          tbody.innerHTML = rows.map((r) => `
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
      showBanner("phsDlError", "Could not load manifest.json (" + err.message + ").", true);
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

  async function init() {
    loadManifest();
    if (!PROJECT_ID) return;
    try {
      const res = await fetch(REST_BASE + "summary?project_id=" + PROJECT_ID + "&t=" + Date.now(), { cache: "no-store" });
      if (res.ok) {
        const json = await res.json();
        if (json.ok) renderSummary(json);
      }
    } catch (_) {}
  }

  init();
})();
