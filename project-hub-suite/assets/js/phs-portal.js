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

  async function loadManifest(overrideUrl) {
    const targetUrl = overrideUrl || MANIFEST_URL;
    if (!targetUrl) return;
    try {
      const res = await fetch(targetUrl + "?t=" + Date.now(), { cache: "no-store" });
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
        const href = resolveAsset(targetUrl, rel);
        if (!href) return;
        el.href = href;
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
            dl: resolveAsset(targetUrl, xp.url || xp.file || ""),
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

    if (noteEl && payload.expires_at) {
      noteEl.textContent = "Your download access is unlocked in this browser until " + new Date(payload.expires_at).toLocaleString() + ".";
    }

    if (safeManUrl) {
      const mWrap = document.getElementById("phsManifestWrap");
      const mInput = document.getElementById("phsManifestInput");
      const mRaw = document.getElementById("phsManifestRawLink");
      if (mWrap) {
        mWrap.style.display = "block";
        if (mInput) mInput.value = safeManUrl;
        if (mRaw) mRaw.href = safeManUrl;
        loadManifest(safeManUrl);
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
          return res.order_id;
        },
        onApprove: async (data) => {
          const res = await apiPost("paywall/capture-order", {
            project_id: PROJECT_ID,
            order_id: data.orderID,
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
      const url = REST_BASE + "paywall/access?project_id=" + PROJECT_ID + "&token=" + encodeURIComponent(savedToken) + "&t=" + Date.now();
      const res = await fetch(url, { cache: "no-store" });
      if (res.ok) {
        const json = await res.json();
        if (json.ok && json.unlocked) {
          applyUnlockedPayload(json);
        } else {
          try { window.localStorage.removeItem("phs_unlock_" + PROJECT_ID); } catch (_) {}
        }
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
      const res = await fetch(REST_BASE + "summary?project_id=" + PROJECT_ID + "&t=" + Date.now(), { cache: "no-store" });
      if (res.ok) {
        const json = await res.json();
        if (json.ok) renderSummary(json);
      }
    } catch (_) {}
  }

  init();
})();
