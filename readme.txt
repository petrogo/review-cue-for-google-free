=== Review Cue for Google ===
Contributors: petrochang
Tags: google reviews, review funnel, feedback, booking, customer reviews
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Invite every customer to review you on Google after their visit, with private feedback and low-rating alerts. No review gating.

== Description ==

Review Cue sends the same review invitation to every customer after their visit or appointment is completed:

* **Automatic invitations** – When the BookCue booking plugin is installed on the same site, an invite is created automatically when a booking is marked completed. Cross-site setups can use the signed webhook or the REST API.
* **Compliant by design** – The landing page always shows the "Share your experience on Google" button next to an optional private feedback form. There is no star-rating gating, no incentive for reviews, and no selective solicitation, in line with Google's review policies.
* **Private feedback** – Customers can leave a star rating and a message that only the business sees. Ratings of 3 stars or below trigger an immediate email alert (optionally alert on all feedback), and can be pushed to your own system via webhook.
* **No spamming** – Delayed sending (default 2 hours after the visit), a single reminder, a per-customer cooldown (default 90 days), unsubscribe links and expiring invite links.
* **Tracking** – Dashboard statistics for invites sent, opened, Google clicks, click rate, private feedback, low ratings and average rating.
* **Email + API** – Automatic email invites, a REST API that returns the invite link for your own systems, a public link for counter QR codes, and a `[reviewcue]` shortcode.
* **Review wall** – Display reviews you add in the dashboard on your site with the `[reviewcue_wall]` shortcode or block (grid or list layout).
* **Printable QR stand** – Generate a counter stand / poster with a QR code (generated locally, no external service) linking to your review landing page or directly to Google.
* **Privacy** – Customer data stays in your own WordPress database. WordPress personal data export and erasure are supported.

Note: the admin interface and default customer messages are currently in Traditional Chinese (zh-TW) and can be edited in the settings. Contributions for other languages are welcome.

== Installation ==

1. Upload and activate the plugin.
2. Go to "Review Cue" in the admin menu and paste your Google review link (Google Business Profile → Read reviews → Get more reviews → Copy), or enter your Place ID.
3. Set your business name and the feedback notification email, then save.
4. Send yourself a test invite from the quick-start wizard and check the landing page and Google button.

== Frequently Asked Questions ==

= Why is there no option to send only happy customers to Google? =

Sending 4-5 star customers to Google while routing unhappy customers to a private form is review gating. It violates Google's policies (selectively soliciting positive reviews and discouraging negative ones) and can lead to reviews being removed or the Business Profile being restricted. Review Cue shows every customer the same page: the Google button is always there, and private feedback is an additional option.

= Where is customer data stored? =

In your own site's database tables (`wp_reviewcue_*`). Customer contact name, email and phone are stored encrypted (AES-256-GCM) with keyed hashes for exact-match lookup. Nothing is sent to the plugin author or any third party, except the optional webhook you configure yourself.

= Does it work without BookCue? =

Yes. Use manual invites, the REST API, the public QR link or the shortcode. BookCue only adds the automatic trigger on completed bookings.

== External Services ==

This plugin connects to the following external services only as described:

* **Google (review link)** – When a customer clicks the review button, they are redirected to the Google review page for your business (a `g.page` link, a `search.google.com/local/writereview` link built from your Place ID, or a Google Maps link you configured). No customer data is sent to Google by this plugin; the customer interacts with Google directly under Google's terms. Google Terms of Service: https://policies.google.com/terms – Privacy Policy: https://policies.google.com/privacy
* **Your own webhook endpoint (optional)** – If you configure a feedback webhook URL, private feedback events (rating, message, booking reference) are POSTed to that URL with an HMAC signature. This is disabled by default and only sends data to the endpoint you specify.
* **BookCue (optional, same site)** – If the BookCue booking plugin is installed on the same site, Review Cue reads the customer name, email, phone and service name from BookCue's tables when a booking is completed. No data leaves your site.

== Screenshots ==

1. Customer landing page with the Google review button and private feedback form (mobile).
2. Admin overview with funnel statistics and integration health.
3. Quick-start wizard: confirm the Google link and send a test invite.
4. Invites list with delivery status, cooldown and opt-out state.
5. Settings with brand colours, delivery and privacy options.

== Upgrade Notice ==

= 1.3.1 =
First WordPress.org release of the Free edition (invites, email delivery, landing page, QR stand and basic review wall). No migration needed from 1.3.0.

= 1.3.0 =
Reliability/security release. Back up your database first. Schema expands additively; existing invite links and opt-outs stay valid. Run the guided, gated migration in admin (ReviewCue 評價 → 設定). Do not downgrade after the plaintext-clearing step.

== Changelog ==

= 1.3.1 =
* First WordPress.org release of the Free edition: single-store invites, email delivery, customer landing page, printable QR stand and basic review wall (grid/list). Advanced channels and review sync are not part of the Free edition.

= 1.3.0 =
* Tenant isolation (where available) on every entry point (REST, webhook, worker, admin, export, cache); caller-supplied tenant IDs are never trusted.
* PII encryption: email, phone, LINE uid (where available) and contact name stored as AES-256-GCM ciphertext plus HMAC hashes with key-version dual compare; admin search is exact-match only, with role-based masking.
* Refund handling: any refund suppresses unsent invites and stops reminders; already-sent invites stay neutral on the landing page.
* Customer pages: no personal data output, security headers, unified error page, JS-beacon open tracking (preview bots do not count), Google redirect allowlist, opt-out requires a confirmation action and supports line (where available)/email/global scopes.
* Admin: six zones (overview, invites, reconciliation, reputation inbox, display, settings), brand colours/font settings (body text at least 17px), integration health and queue backlog alerts, package Build ID display.
* Privacy: personal-data export/erasure covers all plugin tables; opt-outs are retained as minimised hashes on erasure and on default uninstall (graded uninstall modes).
* Migration 1.2.3 to 1.3.0: additive schema expansion, old invite links and opt-outs preserved, reconciliation must pass before the gated cutover and plaintext-clearing steps (backup verification required, irreversible after clearing).

= 1.2.1 =
* external_uid namespacing now matches BookCue exactly (source:uid rule); push payload includes raw uid; opt-out callback matches raw or namespaced uid.

= 1.1.0 =
* Review wall shortcode and block with grid/list/badge layouts and optional schema.
* Printable QR stand generator (locally generated QR codes, no external service).

= 1.0.0 =
* Initial release: automatic invites on completed bookings, delayed sending and reminder, cooldown and unsubscribe, landing page with Google click tracking, private feedback with low-rating alerts, REST API, signed BookCue webhook, statistics dashboard.
