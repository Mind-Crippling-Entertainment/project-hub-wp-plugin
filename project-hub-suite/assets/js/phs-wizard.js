(function () {
  function initWizard() {
  const overlay = document.getElementById("phsWizardOverlay");
  const reopenBtn = document.getElementById("phsWizardReopenBtn");
  const form = document.getElementById("phsWizardForm");
  if (!overlay || !form) return;

  const cfg = window.PhsWizardConfig || {};
  const CURRENCY = cfg.currency || "USD";
  const TOTAL_STEPS = 5;
  let currentStep = 1;

  const prevBtn = document.getElementById("phsWizPrevBtn");
  const nextBtn = document.getElementById("phsWizNextBtn");
  const finalActions = document.getElementById("phsWizFinalActions");
  const errorBanner = document.getElementById("phsWizErrorBanner");
  const skipBtn = document.getElementById("phsWizardSkipBtn");

  function esc(s) {
    return String(s ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function cleanPipe(s) {
    return String(s ?? "").replace(/\|/g, " - ").replace(/[\r\n]+/g, " ").trim();
  }

  function showError(msg) {
    if (!errorBanner) return;
    if (!msg) {
      errorBanner.style.display = "none";
      errorBanner.textContent = "";
      return;
    }
    errorBanner.textContent = msg;
    errorBanner.style.display = "block";
    errorBanner.scrollIntoView({ behavior: "smooth", block: "nearest" });
  }

  function closeWizard() {
    overlay.style.display = "none";
    document.body.classList.remove("phs-wiz-open");
    if (reopenBtn) reopenBtn.style.display = "inline-flex";
  }

  function openWizard() {
    overlay.style.display = "flex";
    document.body.classList.add("phs-wiz-open");
    if (reopenBtn) reopenBtn.style.display = "none";
  }

  if (cfg.autoOpen !== false) {
    document.body.classList.add("phs-wiz-open");
  }

  if (skipBtn) skipBtn.addEventListener("click", closeWizard);
  if (reopenBtn) reopenBtn.addEventListener("click", openWizard);

  // Markdown file upload helpers (README.md & HELP.md)
  function bindMarkdownUploader(fileId, textareaId, statusId, clearId) {
    const fileInput = document.getElementById(fileId);
    const textarea = document.getElementById(textareaId);
    const statusEl = document.getElementById(statusId);
    const clearBtn = document.getElementById(clearId);
    if (!fileInput || !textarea) return;

    fileInput.addEventListener("change", () => {
      const file = fileInput.files && fileInput.files[0];
      if (!file) return;
      if (file.size > 1024 * 1024) {
        showError("Markdown file must be 1 MB or smaller.");
        fileInput.value = "";
        return;
      }
      const reader = new FileReader();
      reader.onload = () => {
        textarea.value = String(reader.result || "");
        if (statusEl) statusEl.textContent = `${file.name} (${(file.size / 1024).toFixed(1)} KB)`;
        if (clearBtn) clearBtn.style.display = "inline";
        showError("");
      };
      reader.onerror = () => showError("Could not read the selected Markdown file.");
      reader.readAsText(file);
    });

    if (clearBtn) {
      clearBtn.addEventListener("click", () => {
        textarea.value = "";
        fileInput.value = "";
        if (statusEl) statusEl.textContent = "No file uploaded";
        clearBtn.style.display = "none";
      });
    }
  }

  bindMarkdownUploader("phsWizReadmeFile", "phsWizReadmeMd", "phsWizReadmeStatus", "phsWizReadmeClear");
  bindMarkdownUploader("phsWizHelpFile", "phsWizHelpMd", "phsWizHelpStatus", "phsWizHelpClear");

  // Step 3 live preview of Step 2 download structure
  function renderStep2DownloadsPreview() {
    const box = document.getElementById("phsWizStep2DownloadsPreview");
    if (!box) return;
    const manifest = (document.getElementById("phsWizManifest")?.value || "").trim();
    const directUrl = (document.getElementById("phsWizPayUrl")?.value || "").trim();
    const directLbl = (document.getElementById("phsWizPayDlLabel")?.value || "").trim() || "Direct Download";

    if (!manifest && !directUrl) {
      box.innerHTML = `
        <div class="phs-wiz-dl-empty">
          <strong>No download source configured yet in Step 2.</strong>
          <span>Go back to Step 2 to add your Update Manifest JSON URL and/or Direct Download URL, then return here to put it behind a Pay Button.</span>
          <button type="button" class="button button-small" id="phsWizBackToStep2">&larr; Configure Downloads in Step 2</button>
        </div>
      `;
      const btn = document.getElementById("phsWizBackToStep2");
      if (btn) btn.addEventListener("click", () => goToStep(2));
      return;
    }

    const items = [];
    if (manifest) {
      items.push(`<li><strong>Update Manifest:</strong> <code>${esc(manifest)}</code></li>`);
    }
    if (directUrl) {
      items.push(`<li><strong>${esc(directLbl)}:</strong> <code>${esc(directUrl)}</code></li>`);
    }
    box.innerHTML = `
      <div class="phs-wiz-dl-linked">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
          <strong>Download Structure Linked from Step 2</strong>
          <button type="button" class="button button-small" id="phsWizEditStep2">Edit in Step 2</button>
        </div>
        <ul>${items.join("")}</ul>
      </div>
    `;
    const editBtn = document.getElementById("phsWizEditStep2");
    if (editBtn) editBtn.addEventListener("click", () => goToStep(2));
  }

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && overlay.style.display !== "none") {
      // Do not close if WP Media modal is open on top
      if (document.querySelector(".media-modal")) return;
      closeWizard();
    }
  });

  // Hero badge preset chips
  document.querySelectorAll("[data-chip-target]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const target = document.getElementById(btn.getAttribute("data-chip-target"));
      if (target) {
        target.value = btn.getAttribute("data-chip-val") || "";
        target.focus();
      }
    });
  });

  // Paywall & Sale toggles
  const payToggle = document.getElementById("phsWizPayEnabled");
  const payFields = document.getElementById("phsWizPayFields");
  const minPriceWrap = document.getElementById("phsWizMinPriceWrap");
  const saleToggle = document.getElementById("phsWizSaleEnabled");
  const saleFields = document.getElementById("phsWizSaleFields");
  const durModeSel = document.getElementById("phsWizDurMode");
  const durRelWrap = document.getElementById("phsWizDurRelativeWrap");
  const durFixWrap = document.getElementById("phsWizDurFixedWrap");

  function syncPaywallVisibility() {
    if (payToggle && payFields) {
      payFields.style.display = payToggle.checked ? "block" : "none";
    }
    const modeRadio = form.querySelector('input[name="phs_pay_mode"]:checked');
    const isPwyw = modeRadio && modeRadio.value === "pwyw";
    if (minPriceWrap) minPriceWrap.style.display = isPwyw ? "block" : "none";

    form.querySelectorAll(".phs-wiz-radio-card").forEach((card) => {
      const radio = card.querySelector('input[type="radio"]');
      card.classList.toggle("is-selected", Boolean(radio && radio.checked));
    });

    if (saleToggle && saleFields) {
      saleFields.style.display = saleToggle.checked ? "grid" : "none";
    }
    if (durModeSel) {
      const dm = durModeSel.value;
      if (durRelWrap) durRelWrap.style.display = dm === "relative" ? "block" : "none";
      if (durFixWrap) durFixWrap.style.display = dm === "fixed_date" ? "block" : "none";
    }
  }

  if (payToggle) payToggle.addEventListener("change", syncPaywallVisibility);
  if (saleToggle) saleToggle.addEventListener("change", syncPaywallVisibility);
  if (durModeSel) durModeSel.addEventListener("change", syncPaywallVisibility);
  form.querySelectorAll('input[name="phs_pay_mode"]').forEach((r) => {
    r.addEventListener("change", syncPaywallVisibility);
  });
  syncPaywallVisibility();

  // Dynamic Repeaters: Capabilities & Screenshots
  const capList = document.getElementById("phsWizCapList");
  const shotList = document.getElementById("phsWizShotList");

  function addCapabilityRow(title, desc) {
    if (!capList) return;
    const row = document.createElement("div");
    row.className = "phs-wiz-rep-row phs-wiz-rep-cap";
    row.innerHTML = `
      <input type="text" class="phs-cap-title" placeholder="Capability title (e.g. Real-Time 3D Preview)" value="${esc(title || "")}" />
      <input type="text" class="phs-cap-desc" placeholder="Short description of what it does..." value="${esc(desc || "")}" />
      <button type="button" class="button phs-wiz-rep-del" title="Remove">&times;</button>
    `;
    row.querySelector(".phs-wiz-rep-del").addEventListener("click", () => row.remove());
    capList.appendChild(row);
  }

  function addScreenshotRow(url, title, caption) {
    if (!shotList) return;
    const row = document.createElement("div");
    row.className = "phs-wiz-rep-row phs-wiz-rep-shot";
    row.innerHTML = `
      <div class="phs-shot-url-group">
        <input type="url" class="phs-shot-url" placeholder="https://.../screenshot.png" value="${esc(url || "")}" />
        <button type="button" class="button phs-shot-pick">Choose Image</button>
      </div>
      <input type="text" class="phs-shot-title" placeholder="Screenshot title" value="${esc(title || "")}" />
      <input type="text" class="phs-shot-caption" placeholder="Short caption (optional)" value="${esc(caption || "")}" />
      <button type="button" class="button phs-wiz-rep-del" title="Remove">&times;</button>
    `;
    row.querySelector(".phs-wiz-rep-del").addEventListener("click", () => row.remove());
    row.querySelector(".phs-shot-pick").addEventListener("click", () => {
      if (!window.wp || !window.wp.media) return;
      const frame = window.wp.media({
        title: "Select Project Screenshot",
        button: { text: "Use Screenshot" },
        multiple: false,
        library: { type: "image" },
      });
      frame.on("select", () => {
        const att = frame.state().get("selection").first().toJSON();
        if (att && att.url) {
          row.querySelector(".phs-shot-url").value = att.url;
          const tInp = row.querySelector(".phs-shot-title");
          if (tInp && !tInp.value && att.title) tInp.value = att.title;
        }
      });
      frame.open();
    });
    shotList.appendChild(row);
  }

  const addCapBtn = document.getElementById("phsWizAddCap");
  const addShotBtn = document.getElementById("phsWizAddShot");
  if (addCapBtn) addCapBtn.addEventListener("click", () => addCapabilityRow("", ""));
  if (addShotBtn) addShotBtn.addEventListener("click", () => addScreenshotRow("", "", ""));

  // Hydrate repeaters from existing project when editing, or start with 1 blank row
  const initCaps = Array.isArray(cfg.initialCapabilities) ? cfg.initialCapabilities : [];
  const initShots = Array.isArray(cfg.initialScreenshots) ? cfg.initialScreenshots : [];

  if (initCaps.length) {
    initCaps.forEach((c) => addCapabilityRow(c[0] || "", c[1] || ""));
  } else {
    addCapabilityRow("", "");
  }

  if (initShots.length) {
    initShots.forEach((s) => addScreenshotRow(s[0] || "", s[1] || "", s[2] || ""));
  } else {
    addScreenshotRow("", "", "");
  }

  function serializeRepeaters() {
    const capLines = [];
    if (capList) {
      capList.querySelectorAll(".phs-wiz-rep-cap").forEach((row) => {
        const t = cleanPipe(row.querySelector(".phs-cap-title")?.value);
        const d = cleanPipe(row.querySelector(".phs-cap-desc")?.value);
        if (t || d) capLines.push(`${t} | ${d}`);
      });
    }
    const shotLines = [];
    if (shotList) {
      shotList.querySelectorAll(".phs-wiz-rep-shot").forEach((row) => {
        const u = cleanPipe(row.querySelector(".phs-shot-url")?.value);
        const t = cleanPipe(row.querySelector(".phs-shot-title")?.value);
        const c = cleanPipe(row.querySelector(".phs-shot-caption")?.value);
        if (u) shotLines.push(`${u} | ${t || "Preview"} | ${c}`);
      });
    }
    const capHidden = document.getElementById("phsWizCapabilitiesHidden");
    const shotHidden = document.getElementById("phsWizScreenshotsHidden");
    if (capHidden) capHidden.value = capLines.join("\n");
    if (shotHidden) shotHidden.value = shotLines.join("\n");
    return { capLines, shotLines };
  }

  // Review Summary Renderer (Step 5)
  function renderSummary() {
    const box = document.getElementById("phsWizSummary");
    if (!box) return;
    const { capLines, shotLines } = serializeRepeaters();

    const title = (document.getElementById("phsWizTitle")?.value || "").trim() || "(No title yet)";
    const badge = (document.getElementById("phsWizBadge")?.value || "").trim();
    const subtitle = (document.getElementById("phsWizSubtitle")?.value || "").trim();
    const manifest = (document.getElementById("phsWizManifest")?.value || "").trim();
    const goal = Number(document.getElementById("phsWizGoal")?.value || 0);
    const payOn = Boolean(payToggle && payToggle.checked);
    const payUrl = (document.getElementById("phsWizPayUrl")?.value || "").trim();
    const payMode = form.querySelector('input[name="phs_pay_mode"]:checked')?.value || "fixed";
    const payPrice = Number(document.getElementById("phsWizPayPrice")?.value || 0);
    const payMin = Number(document.getElementById("phsWizPayMinPrice")?.value || 0);
    const saleOn = Boolean(saleToggle && saleToggle.checked);
    const salePrice = document.getElementById("phsWizSalePrice")?.value || "";

    const about1 = (document.getElementById("phsWizAbout1Title")?.value || "").trim();
    const about2 = (document.getElementById("phsWizAbout2Title")?.value || "").trim();
    const aboutCount = (about1 ? 1 : 0) + (about2 ? 1 : 0);
    const hasReadme = Boolean((document.getElementById("phsWizReadmeMd")?.value || "").trim());
    const hasHelpMd = Boolean((document.getElementById("phsWizHelpMd")?.value || "").trim());
    const docsUrl = (document.getElementById("phsWizDocs")?.value || "").trim();

    const tabs = ["Overview"];
    if (manifest || payUrl || payOn) tabs.push("Downloads & Patches");
    if (hasHelpMd) tabs.push("Help & Docs");
    tabs.push("Issues & Features", "Donate & Goals");

    const docsSummary = [
      hasReadme ? "README.md uploaded" : null,
      hasHelpMd ? "HELP.md uploaded" : null,
      docsUrl ? "Help URL set" : null,
    ].filter(Boolean).join(" • ") || "None";

    const warnings = [];
    if (!(document.getElementById("phsWizTitle")?.value || "").trim()) {
      warnings.push("Project Title is empty — go back to Step 1 to add a title.");
    }
    if (payOn && !payUrl && !manifest) {
      warnings.push("Paywall is enabled, but neither a Protected Download URL nor a Manifest URL is set yet.");
    }

    let paySummary = "Disabled (free / open downloads)";
    if (payOn) {
      const modeText = payMode === "pwyw"
        ? `Pay What You Want (Suggested ${payPrice.toFixed(2)} ${CURRENCY}, Min ${payMin.toFixed(2)} ${CURRENCY})`
        : `Set Price (${payPrice.toFixed(2)} ${CURRENCY})`;
      const dm = durModeSel ? durModeSel.value : "global";
      let durText = "Global Default";
      if (dm === "forever") durText = "Lifetime (Own Forever)";
      else if (dm === "relative") {
        const dv = Number(document.getElementById("phsWizDurVal")?.value || 72);
        const du = document.getElementById("phsWizDurUnit")?.value || "hours";
        durText = `${dv} ${du}`;
      } else if (dm === "fixed_date") {
        const df = (document.getElementById("phsWizDurFixed")?.value || "").trim();
        durText = df ? `Until ${df}` : "Fixed Date (not set)";
      }
      paySummary = modeText + (saleOn && salePrice !== "" ? ` • Sale: ${Number(salePrice).toFixed(2)} ${CURRENCY}` : "") + ` • Access: ${durText}`;
    }

    box.innerHTML = `
      <div class="phs-wiz-preview-hero">
        ${badge ? `<div class="phs-wiz-preview-badge">${esc(badge)}</div>` : ""}
        <h2>${esc(title)}</h2>
        ${subtitle ? `<p>${esc(subtitle)}</p>` : '<p style="opacity:0.65;">No subtitle set</p>'}
      </div>
      ${warnings.length ? `<div class="phs-wiz-warn-box"><strong>Heads up:</strong><ul>${warnings.map((w) => `<li>${esc(w)}</li>`).join("")}</ul></div>` : ""}
      <div class="phs-wiz-summary-grid">
        <div class="phs-wiz-summary-item"><span>Portal Tabs</span><strong>${esc(tabs.join(" • "))}</strong></div>
        <div class="phs-wiz-summary-item"><span>Pay Button / Paywall</span><strong>${esc(paySummary)}</strong></div>
        <div class="phs-wiz-summary-item"><span>Update Manifest</span><strong>${manifest ? esc(manifest) : "Not set"}</strong></div>
        <div class="phs-wiz-summary-item"><span>Direct Download</span><strong>${payUrl ? esc(payUrl) : "Not set"}</strong></div>
        <div class="phs-wiz-summary-item"><span>README &amp; Help</span><strong>${esc(docsSummary)}</strong></div>
        <div class="phs-wiz-summary-item"><span>Donation Goal</span><strong>${goal > 0 ? esc(goal.toFixed(2) + " " + CURRENCY) : "No goal bar"}</strong></div>
        <div class="phs-wiz-summary-item"><span>Showcase Content</span><strong>${aboutCount} About Cards • ${capLines.length} Capabilities • ${shotLines.length} Screenshots</strong></div>
      </div>
    `;
  }

  // Step Navigation
  function goToStep(step) {
    if (step > 1 && currentStep === 1) {
      const titleVal = (document.getElementById("phsWizTitle")?.value || "").trim();
      if (!titleVal) {
        showError("Please enter a Project Title before continuing.");
        document.getElementById("phsWizTitle")?.focus();
        return;
      }
    }
    showError("");
    currentStep = Math.max(1, Math.min(TOTAL_STEPS, step));

    form.querySelectorAll(".phs-wiz-pane").forEach((p) => {
      p.classList.toggle("is-active", Number(p.getAttribute("data-wiz-step")) === currentStep);
    });
    overlay.querySelectorAll(".phs-wiz-step").forEach((btn) => {
      const n = Number(btn.getAttribute("data-wiz-jump"));
      btn.classList.toggle("is-active", n === currentStep);
      btn.classList.toggle("is-done", n < currentStep);
    });

    if (prevBtn) prevBtn.style.visibility = currentStep > 1 ? "visible" : "hidden";
    if (nextBtn) nextBtn.style.display = currentStep < TOTAL_STEPS ? "inline-flex" : "none";
    if (finalActions) finalActions.style.display = currentStep === TOTAL_STEPS ? "flex" : "none";

    if (currentStep === 3) renderStep2DownloadsPreview();
    if (currentStep === TOTAL_STEPS) renderSummary();

    const bodyEl = overlay.querySelector(".phs-wiz-body");
    if (bodyEl) bodyEl.scrollTop = 0;
  }

  if (prevBtn) prevBtn.addEventListener("click", () => goToStep(currentStep - 1));
  if (nextBtn) nextBtn.addEventListener("click", () => goToStep(currentStep + 1));
  overlay.querySelectorAll("[data-wiz-jump]").forEach((btn) => {
    btn.addEventListener("click", () => goToStep(Number(btn.getAttribute("data-wiz-jump"))));
  });

  // Prevent accidental Enter submission on steps 1-4; advance to next step instead
  form.addEventListener("keydown", (e) => {
    if (e.key === "Enter" && e.target && e.target.tagName === "INPUT" && currentStep < TOTAL_STEPS) {
      e.preventDefault();
      goToStep(currentStep + 1);
    }
  });

  // Direct Submit (Publish or Save as Draft)
  function submitWizard(mode) {
    const titleVal = (document.getElementById("phsWizTitle")?.value || "").trim();
    if (!titleVal) {
      goToStep(1);
      showError("Please enter a Project Title.");
      return;
    }
    serializeRepeaters();
    const modeInput = document.getElementById("phsWizPublishMode");
    if (modeInput) modeInput.value = mode;
    form.submit();
  }

  const draftBtn = document.getElementById("phsWizDraftBtn");
  const publishBtn = document.getElementById("phsWizPublishBtn");
  if (draftBtn) draftBtn.addEventListener("click", () => submitWizard("draft"));
  if (publishBtn) publishBtn.addEventListener("click", () => submitWizard("publish"));

  // Fill Standard Editor & Close Wizard
  const fillBtn = document.getElementById("phsWizFillEditorBtn");
  if (fillBtn) {
    fillBtn.addEventListener("click", () => {
      serializeRepeaters();
      const titleVal = (document.getElementById("phsWizTitle")?.value || "").trim();
      const contentVal = document.getElementById("phsWizContent")?.value || "";

      // Gutenberg (Block Editor)
      if (window.wp && window.wp.data && window.wp.data.dispatch) {
        try {
          const ed = window.wp.data.dispatch("core/editor");
          if (ed && typeof ed.editPost === "function") {
            const patch = {};
            if (titleVal) patch.title = titleVal;
            if (contentVal) patch.content = contentVal;
            if (Object.keys(patch).length) ed.editPost(patch);
          }
        } catch (_) {}
      }

      // Classic Editor fallback
      const classicTitle = document.getElementById("title");
      if (classicTitle && titleVal) classicTitle.value = titleVal;
      const classicContent = document.getElementById("content");
      if (classicContent && contentVal) classicContent.value = contentVal;

      // Sync every meta box field by name
      const pairs = [
        ["phs_badge_text", "phs_badge_text"],
        ["phs_subtitle", "phs_subtitle"],
        ["phs_donation_goal", "phs_donation_goal"],
        ["phs_license_notice", "phs_license_notice"],
        ["phs_manifest_url", "phs_manifest_url"],
        ["phs_github_url", "phs_github_url"],
        ["phs_docs_url", "phs_docs_url"],
        ["phs_companion_name", "phs_companion_name"],
        ["phs_companion_url", "phs_companion_url"],
        ["phs_about_1_title", "phs_about_1_title"],
        ["phs_about_1_body", "phs_about_1_body"],
        ["phs_about_2_title", "phs_about_2_title"],
        ["phs_about_2_body", "phs_about_2_body"],
        ["phs_capabilities", "phs_capabilities"],
        ["phs_screenshots", "phs_screenshots"],
        ["phs_readme_md", "phs_readme_md"],
        ["phs_help_md", "phs_help_md"],
        ["phs_pay_download_url", "phs_pay_download_url"],
        ["phs_pay_download_label", "phs_pay_download_label"],
        ["phs_pay_button_label", "phs_pay_button_label"],
        ["phs_pay_description", "phs_pay_description"],
        ["phs_pay_price", "phs_pay_price"],
        ["phs_pay_min_price", "phs_pay_min_price"],
        ["phs_sale_price", "phs_sale_price"],
        ["phs_sale_label", "phs_sale_label"],
        ["phs_sale_start", "phs_sale_start"],
        ["phs_sale_end", "phs_sale_end"],
        ["phs_unlock_duration_mode", "phs_unlock_duration_mode"],
        ["phs_unlock_duration_value", "phs_unlock_duration_value"],
        ["phs_unlock_duration_unit", "phs_unlock_duration_unit"],
        ["phs_unlock_expires_at", "phs_unlock_expires_at"],
      ];

      pairs.forEach(([wizName, metaId]) => {
        const src = form.querySelector(`[name="${wizName}"]`);
        const dst = document.getElementById(metaId);
        if (src && dst) dst.value = src.value;
      });

      const modeVal = form.querySelector('input[name="phs_pay_mode"]:checked')?.value || "fixed";
      const dstMode = document.getElementById("phs_pay_mode");
      if (dstMode) dstMode.value = modeVal;

      const checkPairs = [
        ["phsWizPayEnabled", 'input[name="phs_pay_enabled"]'],
        ["phsWizGateManifest", 'input[name="phs_pay_gate_manifest"]'],
        ["phsWizAllowDisc", 'input[name="phs_allow_discounts"]'],
        ["phsWizSaleEnabled", 'input[name="phs_sale_enabled"]'],
      ];
      checkPairs.forEach(([srcId, dstSel]) => {
        const src = document.getElementById(srcId);
        // Find the meta box checkbox (outside the wizard overlay)
        document.querySelectorAll(dstSel).forEach((el) => {
          if (!overlay.contains(el) && src) el.checked = src.checked;
        });
      });

      closeWizard();
    });
  }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initWizard);
  } else {
    initWizard();
  }
})();
