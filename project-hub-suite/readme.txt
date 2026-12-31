=== Project Hub Suite ===
Contributors: mindcripplingentertainment
Tags: projects, downloads, issue-tracker, feature-requests, paypal, donations
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.3.1
License: AGPLv3 or later
License URI: https://www.gnu.org/licenses/agpl-3.0.html

Create dark-workstation Project Portals with live Update Manifest downloads, per-project Bug/Issue Tracker & Feature Requests, PayPal Orders v2 donations & bounties, funding goals, and an Admin Donations & Goals dashboard.

== Description ==

**Project Hub Suite** adds a complete **Projects** Custom Post Type (`phs_project`) to WordPress 7.2+ with a sleek, self-contained tabbed portal on every project page (and via `[project_hub id="123"]` on any page/theme):

* **Overview Tab:** Hero badge & subtitle, live Funding Goal progress bar, About cards, Screenshots Gallery, Core Capabilities grid, WordPress editor content, and License Notice.
* **Downloads & Patches Tab & Paywall:** Drop in any update `manifest.json` URL (such as Cloudflare R2) to auto-populate Windows/Linux/macOS downloads and xdelta3 patches, or hide any download link (and manifest) behind a configurable **Pay Button** supporting **Set Price**, **Pay What You Want**, scheduled **Sales**, and admin-managed **Discount Codes** (percentage off, fixed amount off, or 100% free, with per-code max use limits). Also embeddable standalone via `[project_hub_paywall id="123"]`.
* **Issue Tracker & Feature Requests Tab:** Public visitors and logged-in users can submit Bug Reports or Feature Requests (named or anonymous), upvote items, filter Bugs vs Features, and click **Sponsor Fix / Feature** to back an item with PayPal.
* **Donate & Goals Tab (PayPal Orders v2):** Per-project donation tracker supporting Basic Project Donations, Bug Fix Bounties, and Feature Sponsorships — with Anonymous or Named public display, live Chart.js Contributors chart, and Recent Supporters feed.
* **Admin Donations & Goals Status Dashboard:** View all projects' funding goals, progress bars, donation breakdowns, open bugs, and open features in one dashboard—click any project to drill down into verified PayPal transactions (with CSV Export) and inline Issue/Feature status management.

== Installation ==

1. Upload `project-hub-suite.zip` via **Plugins → Add New → Upload Plugin** and activate.
2. Go to **Project Hub → PayPal Settings** to enter your PayPal REST Client ID & Secret (`Sandbox` or `Live`).
3. Go to **Project Hub → Add New Project**, fill in the Project Portal fields (including your `manifest.json` URL and Donation Goal), and publish.
4. Track all projects' donations, goals, and bugs under **Project Hub → Donations & Goals**.
