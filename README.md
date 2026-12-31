# Project Hub Suite (WordPress 7.2+ Plugin)

Standalone, reusable WordPress 7.2+ plugin (AGPL-3.0-or-later) that turns any WordPress site into a multi-project software portal with:

- **Project Portal Pages (`phs_project` CPT + `[project_hub]` shortcode):** Tabbed dark-workstation UI (**Overview | Downloads & Patches | Issues & Features | Donate & Goals**) with shareable `?tab=` URLs that works on any WordPress theme.
- **Live Update Manifest Downloads & Paywalled Downloads:** Drop in any `manifest.json` URL (e.g. Cloudflare R2) per project, and optionally hide a direct download link (and/or manifest downloads) behind a configurable **Pay Button** (`[project_hub]` Downloads tab or standalone `[project_hub_paywall id="123"]`) supporting **Set Price**, **Pay What You Want**, scheduled **Sales**, and admin-managed **Discount Codes** (percentage off, fixed amount off, or 100% free, with per-code max uses).
- **Per-Project Issue Tracker & Feature Requests:** Anyone can report bugs or submit feature requests (named or anonymous), upvote items, and sponsor specific bug fixes or features.
- **PayPal Orders v2 Donations & Goals:** Supports General Donations, Bug Fix Bounties, and Feature Request Sponsorships with Anonymous or Named public display, per-project Goal Progress Bars, and Chart.js All-Time Contributor leaderboards.
- **WP Admin Donations & Goals Status Dashboard:** Master overview of every project's raised funds, goals, and open bugs/features—click any project to drill down into full PayPal transaction records (with CSV Export) and inline Issue/Feature status management.

## Packaging
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\package_plugin.ps1
```
Creates `dist/project-hub-suite.zip` (with POSIX `/` paths for Linux WordPress hosts).
