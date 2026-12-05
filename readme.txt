=== Kubo Forms ===
Contributors: simpledata
Tags: contact form, form builder, forms, gdpr, spam
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.10.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Forms for WordPress that keep every submission, stop spam without Google reCAPTCHA and connect to Kubo CRM, Kubo Mail and Kubo Analytics.

== Description ==

Kubo Forms is a form builder for WordPress made of blocks. Drag ready-made fields from the side panel, or start from a template, and put the form on any page with the "Kubo Form" block or a shortcode. Every submission is saved in your WordPress database, even if the notification email fails.

= Build forms =

* Ready-made fields in the editor's side panel: name, email, phone, company, website, number, date, message, dropdown, radio buttons, checkboxes, file upload, privacy acceptance and newsletter checkbox.
* Eleven templates to start from: contact, quote request, call me back, booking, job application, feedback, newsletter, a quiz with a score, a survey in sections, an event registration and a rating with NPS.
* Conditional logic: show a field only when the answers above it say so (is, is not, contains, does not contain, filled in, empty). A hidden field is not sent and not required.
* Sections: split a form into pages with the "New section" block, with Back, Next and a progress bar. In a radio or dropdown question, each answer can go to a later section or submit the form, as in Google Forms. Without JavaScript the whole form shows on one page and the server follows the same path: what is in a skipped section is not required and not saved.
* Response validation: minimum and maximum length, a number range, and fixed formats (digits only, letters only, letters and digits, Spanish postcode, Spanish DNI or NIE), checked by the browser and again by the server.
* Shuffle the questions within each section and the options of each question, pre-fill answers from the link (`?kf_name=Ana`), close a form now or on a date with your own message, and send respondents who ask for it a copy of their answers.
* Quiz mode: correct answers, points and a message for right and wrong answers in radio, checkbox, dropdown and short-answer questions. The server grades each submission and the answers never reach the page; respondents see their grade on submitting, or you send it later by email.
* File uploads checked by their content, not by their name, with a maximum size. Files are saved with a random name and can only be downloaded from the admin.
* Accessible HTML that works without JavaScript. With JavaScript, forms send without reloading the page.
* No jQuery, and the form's scripts and styles load only on pages with a form.

= Emails and what happens after sending =

* A notification email for each submission, to one or more addresses, with the form's values in the subject and text ({name}, {email}, {all_fields}…).
* An optional automatic reply to the person who wrote, off by default, never to spam and at most three an hour to the same address.
* After sending, show a message or go to a page of your site (a thank-you page) or to another address.

= Submissions =

* Kubo Forms › Home, the first item of the menu: your published forms and drafts, the submissions of the last 30 days (without spam), the latest five with their form, date and status, and your Kubo Forms account with this month's use.
* Under Kubo Forms › Submissions: search, filter by form, read, mark as spam, delete and export to CSV.
* Each submission shows whether its notification email and its Kubo CRM delivery were sent, and how (through WordPress or through a Kubo Forms account).
* Only administrators can see submissions.

= Spam protection without Google reCAPTCHA =

A hidden honeypot field, a minimum time, a signed form token instead of WordPress nonces (so forms keep working on cached pages), and a limit of submissions per IP address. Spam is kept apart for 14 days and then deleted.

= Data protection tools =

* A block with the basic data protection information (controller, purpose, legal basis, recipients, rights and a link to your privacy policy), with suggested texts you adapt to your case.
* A privacy acceptance checkbox and a separate newsletter checkbox that is never pre-ticked and never required.
* The text each person accepted and when, saved with their submission.
* Each form deletes its submissions after the period you choose (12 months by default).
* WordPress's personal data export and erase tools find the submissions of an email address.

= Better email delivery with a free Kubo Forms account (optional) =

Many hosts do not deliver WordPress's emails reliably. If you want, create a free Kubo Forms account from Kubo Forms › Settings and your form notifications go out through Kubo's mail server instead. 100 notifications a month are free, 5,000 with Kubo Forms Pro. If they run out, if an address is not verified yet or if Kubo Forms does not answer, the notification goes out through WordPress as always, and the submission says why. Automatic replies to visitors always go out through WordPress. Everything else in the plugin works the same with or without an account.

Kubo Forms Pro is a plan of that account for the Kubo Forms cloud (forms with a link, hosted by Kubo): more cloud forms and responses, more notifications through Kubo's mail server, no "Created with Kubo Forms" footer on cloud pages and quizzes in cloud forms. Kubo Forms › Home shows Free and Pro side by side. In WordPress nothing is limited, with or without Pro, and there is no license key: Pro goes with the account.

= Connections with Kubo (optional) =

Kubo Forms works on its own. If you use other Kubo tools, it can also:

* Turn each valid submission into a lead in Kubo CRM, with a queue that retries if Kubo CRM does not answer. Off by default: nothing is sent until you tick "Send submissions to Kubo CRM" in Kubo Forms › Settings, and Kubo CRM is connected, either with your Kubo CRM connection key pasted in Settings or with the Kubo CRM plugin (1.2.0 or later) installed and connected, which then sends them instead, with no key to paste here. Connecting the Kubo CRM plugin alone does not send anything.
* Count each submission as a conversion in Kubo Analytics, if you turn it on in Settings (it is off by default) and its tracker is already on the page.
* Add people who tick the newsletter checkbox to your Kubo Mail list, through the Kubo Mail plugin, with double opt-in. Off by default: nothing is handed to Kubo Mail until you tick "Send newsletter sign-ups to Kubo Mail" in Kubo Forms › Settings, even if the Kubo Mail plugin is connected. Each form can use a different list (with Kubo Mail 1.2.4 or later).

Each connection is off until you turn it on in Kubo Forms › Settings, also after updating from an earlier version. See "External services" below for what is sent and when.

= Planned =

Not in this version yet, without a date:

* Cloudflare Turnstile as an optional extra spam check.
* Multi-step forms.
* Choosing which Kubo CRM field each form field goes to.

== Installation ==

1. In WordPress, go to Plugins › Add New and search for "Kubo Forms".
2. Install and activate it.
3. Go to Kubo Forms › Add new form, pick a template or start blank, and publish the form.
4. Insert it on any page with the "Kubo Form" block, or with the shortcode shown in the form's settings, such as `[kubo_form id="123"]`.

== Frequently Asked Questions ==

= Does Kubo Forms send data to other services? =

Not unless you turn it on. Every connection is off by default, also on sites updated from an earlier version, and installing or connecting another Kubo plugin does not turn any of them on. With a Kubo Forms account, the notifications go through Kubo's mail server. Kubo Forms sends submissions to Kubo CRM only after you tick "Send submissions to Kubo CRM" in Kubo Forms › Settings, and then through the Kubo CRM plugin if it is installed and connected, or else with the Kubo CRM connection key you pasted there; each form can stay out. If you turn on the Kubo Analytics conversion in Settings and the Kubo Analytics tracker is already on your pages, the visitor's browser tells it that a form was sent (the form's name, never what was written). If you tick "Send newsletter sign-ups to Kubo Mail" in Settings and the Kubo Mail plugin is installed and connected, Kubo Forms hands it the subscriptions of people who tick the newsletter checkbox, and that plugin sends them to Kubo Mail. Untick any of them and save to stop it. The details are in "External services".

= Where are submissions stored? =

In your WordPress database, in Kubo Forms' own tables. Uploaded files are stored in a kubo-forms folder inside your uploads folder, with random names, and deleted with their submission.

= What if the notification email does not arrive? =

The submission is saved anyway, and its page under Kubo Forms › Submissions shows that the email failed. Many hosts do not deliver WordPress's emails reliably: a free Kubo Forms account (Kubo Forms › Settings) sends the notifications through Kubo's mail server, and an SMTP plugin also usually fixes it.

= What is the Kubo Forms account and what does it cost? =

An optional account that sends your form notifications through Kubo's mail server. It is created from Kubo Forms › Settings with an email address you confirm, and it includes 100 notifications a month for free. Notifications go only to addresses you have confirmed. When the month's notifications are used up, or if anything fails, they go out through WordPress as before: the plugin never stops sending because of the account. News from Kubo by email only if you tick its own checkbox. You can disconnect the site at any time from the same card, or delete the whole account: Kubo Forms emails a link to the account email, and the account and its data are deleted when it is confirmed. Kubo keeps the log of notifications (who, when and whether delivered, never their text) for 90 days.

= What does Kubo Forms Pro add? =

Only things that run in the Kubo Forms cloud, never in WordPress: more forms and responses a month in the cloud, more notifications a month through Kubo's mail server, cloud pages without the "Created with Kubo Forms" footer and quiz mode in cloud forms. Kubo Forms › Home compares Free and Pro. Everything in this plugin, quizzes included, is free and has no limits. Pro is bought and managed in the Kubo Forms app and goes with your Kubo Forms account: there is no license key to paste and nothing else to install.

= Does it work with page caching? =

Yes. The form does not use WordPress nonces for visitors, which expire on cached pages; each form carries a signed token instead, and if a cached copy is too old, the form's script gets a fresh one and sends again.

= Does it help with data protection? =

It gives you the pieces: a separate newsletter checkbox that is never pre-ticked or required, a block with the basic data protection information, the proof of what each person accepted, automatic deletion, and WordPress's personal data export and erase tools. Whether your forms comply with the law depends on how you use them; adapt the texts to your case.

= My site is behind Cloudflare or another proxy. Does the per-IP limit still work? =

The limit (10 submissions every 10 minutes) counts the IP address your server sees, never headers that the sender can write. Behind a proxy or a CDN, every visitor may arrive with the proxy's address and share that limit. A developer can tell Kubo Forms which header to trust with the `kubo_forms_client_ip` filter, for example `CF-Connecting-IP` behind Cloudflare, and raise the limit with `kubo_forms_rate_limit`. Only do it if all traffic goes through that proxy: otherwise anyone can write that header. IPv6 addresses count by their /64 network.

`add_filter( 'kubo_forms_client_ip', function ( $ip ) { return isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : $ip; } );`

= What happens to my forms and submissions if I delete the plugin? =

They stay in your database. To delete them too, tick "Also delete all forms and submissions" in Kubo Forms › Settings before deleting the plugin.

== Screenshots ==

1. The form builder: drag fields from the side panel and change each one's label, name and type.
2. Start a new form from a template, or blank.
3. A published contact form, with the basic data protection information under the fields.
4. Submissions: the figures of the last 30 days, search, filters, CSV export and the status of each notification.
5. A submission, with the delivery of its email and its Kubo CRM lead, an uploaded file and the proof of consent.
6. The form's emails: notification subject and text with the form's values, and the optional automatic reply.
7. Conditional logic: show a field only when an earlier answer says so.
8. Settings: default notification address, Kubo CRM, Kubo Analytics, Kubo Mail and what happens to your data.
9. Home: your forms, the submissions of the last 30 days and the latest ones, your Kubo Forms account and what Kubo Forms Pro adds in the cloud.

== External services ==

Kubo Forms works on its own. It only talks to an external service if you connect it yourself:

* **Kubo Forms account** (https://kuboforms.com), to deliver form notifications through Kubo's mail server. Nothing is sent until you click "Create account and connect this site" in Kubo Forms → Settings. Then it sends to `api.kuboforms.com` the account email you typed, this site's address, the language of your WordPress user and, only if you tick it, that you want news from Kubo by email with the text of that checkbox. While the account is waiting for confirmation or connected: when you open Kubo Forms → Settings (at most every 5 minutes) or press "I have clicked it", it asks for the account's status, this month's notification count and its limit (100, or 5,000 with Pro), its recipients and its Kubo Forms plan (Free or Pro, until when and whether it renews, and the use of the forms hosted in the Kubo Forms cloud, only if the account email has an account in the Kubo Forms app), and what the Free and Pro plans include, which Settings and Kubo Forms › Home only show (Home asks nothing: it shows what Settings last received): nothing in WordPress is limited by it; and with each notification to the site's team it sends its recipients, subject and text (the form's values as in the email) and the visitor's email as reply-to address. Kubo delivers it and does not keep its subject or text, only who it went to, when and whether it was delivered, for 90 days. If an address bounces for good or marks a notification as spam, Kubo stops sending to it, Settings shows it as paused and its notifications go out through WordPress; adding it again sends it a new confirmation link. Automatic replies to visitors are never sent through Kubo. Disconnecting, or deleting the plugin, tells `api.kuboforms.com` to stop accepting this site's key. "Create your app password" sends this site's key to `api.kuboforms.com`, which emails the account email a one-time link to choose the password of the Kubo Forms app (the same account). "Delete my Kubo Forms account" sends this site's key to `api.kuboforms.com`, which emails a link to the account email; the account, its sites, its recipients and its notification log are deleted only when that link is opened and confirmed. Kubo Forms terms: https://kuboforms.com/aviso-legal (English: https://kuboforms.com/en/legal-notice) — privacy policy: https://kuboforms.com/privacidad (English: https://kuboforms.com/en/privacy)
* **Kubo CRM** (https://kubocrm.com), to turn each submission into a lead. Off by default: nothing is sent until you tick "Send submissions to Kubo CRM" in Kubo Forms → Settings and save, also on sites updated from an earlier version, and connecting the Kubo CRM plugin does not tick it. When you paste your Kubo CRM connection key in Kubo Forms → Settings and save, Kubo Forms sends `app.kubocrm.com` a test request with the site's address and plugin version to check the key (it creates no lead). With that setting on and the key saved, for each valid submission of the forms you have not left out, it sends to `app.kubocrm.com` the fields that were written (not the files nor the newsletter checkbox), the form's name, the page it was sent from (its address without the query, and its `utm_*` parameters as fields), the text of the privacy checkbox that was accepted, and the site's address and plugin version. It never sends the visitor's IP address. Spam is not sent. With the Kubo CRM plugin (1.2.0 or later) installed and connected, Kubo Forms does not contact Kubo CRM itself: it hands the same data, for the same submissions, to that plugin, which sends it to Kubo CRM with its own connection, and a key pasted here is not used for new submissions (submissions already waiting in its queue still go out through it); this also happens only with "Send submissions to Kubo CRM" ticked. If you untick it, nothing more is sent, by either way: submissions waiting in the queue stay waiting until you tick it again. Kubo CRM terms: https://kubocrm.com/aviso-legal — privacy policy: https://kubocrm.com/privacidad
* **Kubo Analytics** (https://kuboanalytics.com), cookieless web analytics, to count each submission as a conversion. Off by default: nothing is sent until you tick "Count each submission as a conversion in Kubo Analytics" in Kubo Forms → Settings and save. Kubo Forms itself never connects to Kubo Analytics: when that setting is on and the Kubo Analytics tracker is already on the page (added with the Kubo Analytics plugin or its script), each submission accepted by the server makes the visitor's browser send that tracker the event "kubo_forms_submit" with the form's name, never what was written, and the tracker sends it to Kubo Analytics with the rest of what it measures. Without the tracker on the page, nothing is sent. Kubo Analytics terms: https://kuboanalytics.com/aviso-legal (English: https://kuboanalytics.com/en/legal-notice) — privacy policy: https://kuboanalytics.com/privacidad (English: https://kuboanalytics.com/en/privacy)
* **Kubo Mail** (https://kubomail.app): Kubo Forms does not connect to it either. Off by default: only if you tick "Send newsletter sign-ups to Kubo Mail" in Kubo Forms → Settings and save, and the Kubo Mail plugin is installed and connected on this site, Kubo Forms hands that plugin, inside your WordPress, the email and name of whoever ticks the newsletter checkbox of a form, the text they accepted, the page and the chosen list, and that plugin sends it to Kubo Mail under its own terms. Nothing else from the form is handed over, and nothing at all for people who do not tick the checkbox.

Kubo Forms makes no other requests and hands submissions to no other plugin: nothing when it is activated or updated, nothing when you open its screens without a connected service, and no telemetry. Translations come from translate.wordpress.org, through WordPress itself.

== Changelog ==

= 0.10.3 =
* Form editor: the form's settings panels and the section and conditional logic options of each question no longer re-render on every change in the editor. With SCRIPT_DEBUG on, WordPress no longer warns that `useSelect` returns different values for the same state.

= 0.10.2 =
* Privacy: sending submissions to Kubo CRM is now opt-in and off by default, also on sites that were already sending them. Tick "Send submissions to Kubo CRM" in Kubo Forms › Settings to turn it on. It applies to both ways: the Kubo CRM plugin and the connection key. Connecting the Kubo CRM plugin no longer sends anything by itself.
* Privacy: handing newsletter sign-ups to the Kubo Mail plugin is now opt-in and off by default too ("Send newsletter sign-ups to Kubo Mail" in Settings).
* Compatibility with WordPress 6.5: the form editor and the blocks load again on WordPress 6.5 (they needed a script that WordPress ships since 6.6), and the plugin no longer uses functions newer than its minimum version.

= 0.10.1 =
* Security: the `[kubo_form]` shortcode now returns the form escaped with the same allowed tags as the block, and the admin screens escape every piece of HTML where they print it.
* Security: actions on submissions check the user's capability before the nonce, and the public submission endpoints document what protects them (signed token, honeypot, per-IP limit) instead of a nonce, which would break cached pages.
* Privacy: the Kubo Analytics conversion is now opt-in and off by default, also on sites that had it on before (it came pre-ticked). Turn it on in Kubo Forms › Settings if you want it.
* Translations are no longer bundled: they come from translate.wordpress.org.

= 0.10.0 =
* Four new templates when you create a form, built on the Google Forms style features: a quiz with a score (questions that mark themselves, with points, a message for right and wrong answers and the score when sending), a survey in sections (a progress bar, and the answer to "Have you used our product?" leads to the questions that fit), an event registration (session, workshops, dietary and accessibility needs, consent, a copy for whoever asks and a message ready for when you set a closing date) and a rating with NPS (0 to 10, a score out of 5, why, and the email only if they let you contact them).
* Choosing one of them in the template picker also sets its form settings: the quiz is switched on, and the copy and the closing message are ready in the event registration. The same templates are patterns in the inserter.

= 0.9.0 =
* New Home page, the first item of the Kubo Forms menu: your published forms and drafts, the submissions of the last 30 days without spam, the latest five (form, date and status, with a link to each, and nothing the person wrote), the state of your Kubo Forms account and this month's use of its notifications and of the Kubo Forms cloud.
* "What Pro includes": Free and Pro side by side, only on the Home page. In WordPress Kubo Forms has no limits; Pro is for the Kubo Forms cloud and goes with your account, with no license key. With Pro, the card shows until when and "Manage plan".
* Home asks nothing from Kubo when it opens: it shows what Settings last received, and says how old it is.

= 0.8.0 =
* One account for the plugin and the Kubo Forms app: confirming the account email also gives you your account in the app, with the same email. Settings shows "Sign in to the app", or "Create your app password", which emails a one-time link to the account email (never to whoever presses the button).

= 0.7.0 =
* Kubo Forms Pro raises the notifications sent through Kubo's mail server from 100 to 5,000 a month. Settings shows this month's count with a bar, and from 80% a quiet note with "Upgrade to Pro" or "Manage plan". When they run out, notifications go out through WordPress as always: none are lost, and nothing in WordPress is limited.

= 0.6.0 =
* Settings shows your Kubo Forms plan in the account card: Free, or Pro until a date and whether it renews, the use of your forms hosted in the Kubo Forms cloud against the plan's limits, a quiet note when you get close to one, and "Manage plan", which opens Settings → Plan in the Kubo Forms app.
* Nothing changes in WordPress: forms, fields and submissions on your site have no limits, with or without a plan. The plan only counts the forms you host in the Kubo Forms cloud.
* No new request: the plan comes with the account status the plugin already asks for when you open Settings.
* Kubo Forms Pro needs no license key: Pro goes with your Kubo Forms account, the one with the email you paid with. Settings says so, and pasting the Freemius license key into the Kubo CRM key or the account email now explains what it is instead of a generic error.

= 0.5.0 =
* Quiz mode: turn a form into a quiz in the new Quiz panel, and give each radio, checkbox, dropdown or short-answer question its correct answer (several accepted answers for short answers, ignoring case and extra spaces), its points and a message for right and wrong answers.
* The server grades each submission: the correct answers and the messages are never in the page. Respondents see their grade right after submitting, or you send it later by email from Submissions ("Send grades by email"), and you choose whether they see the questions they missed, the correct answers and the points.
* Each submission keeps its grade: in the list, in the submission and as two columns of the CSV. Questions in a skipped section or hidden by conditional logic do not count.

= 0.4.0 =
* Responses panel in the form editor: shuffle the questions (within each section; questions with conditional logic and the privacy and newsletter checkboxes stay put) and the options, pre-fill from the link, close the form now or on a date with your own message, and a copy of their answers for respondents who tick the box.
* Response validation on text, paragraph and number fields: minimum and maximum length, a minimum and maximum number, and fixed formats (digits only, letters only, letters and digits, Spanish postcode, Spanish DNI or NIE with its check letter). The server checks everything; the browser checks what HTML can express.
* The copy to respondents goes through WordPress, never through the Kubo Forms account, and shares the auto-reply limit of three an hour per address.

= 0.3.0 =
* Sections: the "New section" block splits a form into pages, one at a time, with Back, Next, a progress bar and "Section 2 of 4". Each section can have a title and a description, and choose where the previous one goes when it ends: the next section, a later one or submitting the form.
* Go to a section based on the answer: in a radio or dropdown question, each option can lead to a later section or submit the form. The server follows the same path when it validates: what is in a skipped section is not required, not checked and not saved.
* Without JavaScript the form still works: every section shows on one page and it sends as a whole. The steps script loads only on forms with sections.

= 0.2.6 =
* Kubo CRM: when the Kubo CRM plugin is receiving too many submissions and asks to wait (or answers something this version does not know), the submission stays pending with a note and is handed to it again a few minutes later, up to 10 times, never through Kubo Forms' own connection. After that it is marked as not sent, and "Send to Kubo CRM again" still works. Only "not available" from that plugin lets Kubo Forms use its own connection.

= 0.2.5 =
* Kubo CRM: one connection. With the Kubo CRM plugin 1.2.0 or later installed and connected, Kubo Forms hands each submission to it and needs no key: Settings says so, with a link to that plugin's settings, and each submission says "Sent by the Kubo CRM plugin" or "Switched off in Kubo CRM". A submission never goes through both. Without that plugin, or with an older version, Kubo Forms keeps its own connection as before, and what was already waiting in its queue still goes out through it.
* Kubo Forms account: a suspended account is shown as such in Settings, with where to see why. Notifications go out through WordPress in the meantime, as with any other error, and disconnecting or deleting the account still works.

= 0.2.4 =
* Kubo Forms account: Settings shows a recipient as paused when it bounced or marked a notification as spam. Kubo no longer sends to it, its notifications go out through WordPress, and adding it again sends a new confirmation link.
* Kubo Forms account: "Delete my Kubo Forms account" in Settings. Kubo Forms emails a link to the account email, and the account is deleted, with all its sites, recipients and notification log, only when it is confirmed there. Disconnecting a site still keeps the account.

= 0.2.3 =
* A newsletter checkbox added from the block inserter is now named "newsletter" in each submission, the CSV and conditional logic, as in the templates. Until now its name came from its label. Forms that already use it keep their previous submissions under the old name.

= 0.2.2 =
* Newsletter checkbox: with Kubo Mail 1.2.4 or later, each form can send it to a different Kubo Mail list, chosen in the checkbox's settings. If that list is no longer in Kubo Mail, subscriptions go to the list in Kubo Mail settings, and the editor says so.
* With Kubo Mail connected but without any list, the newsletter checkbox and Settings say so (create a list in Kubo Mail; until then, the answer is only saved with the submission), and each submission shows the Kubo Mail delivery as not sent, with the reason.
* A ticked newsletter checkbox in a form without a valid email address shows the Kubo Mail delivery as not sent, with the reason.
* With Kubo Mail connected, the newsletter checkbox comes first among the Kubo Forms blocks in the inserter, and its description says it fills your Kubo Mail list.

= 0.2.1 =
* Security: a form that comes back with errors (without JavaScript) no longer runs shortcodes written in its fields.
* Security: the CSV export doubles every quote, so a value can no longer break into a cell that starts a formula.
* Security: the REST API gives visitors only a form's ID and title, not its settings or content.
* The proof of consent saves the text of the right checkbox when a conditional field above it is hidden.
* Blocks from other plugins registered only in JavaScript show up again in the inserter of pages and posts. Kubo Forms' field blocks are still only offered in the form editor.
* The per-IP limit counts IPv6 addresses by their /64 network. Spam is saved shortened, with a cap per hour for the whole site.
* File uploads work on sites where WordPress writes files through FTP or SSH.
* The honeypot no longer uses names that the browser's autofill fills in. Forms on cached pages keep working.
* Conditional logic works without the mbstring PHP extension.
* Deleting the plugin with "Also delete all forms and submissions" also deletes forms in the trash, and on multisite it cleans up every site.
* The Kubo Forms menu shows the number of new submissions also when the menu is folded, and its icon no longer changes colour while an admin page loads: it is drawn by CSS like the other menu icons.
* The admin menu and the site's pages do less work on each load.
* Kubo CRM and Kubo Mail delivery errors are shown in the site's language.
* "More from Kubo" shows Kubo Analytics as installed only with the Kubo Analytics plugin.

= 0.2.0 =
* Kubo Forms account (optional, free): create it from Settings with an email you confirm, and form notifications go out through Kubo's mail server, 100 a month for free. If they run out, an address is not verified or Kubo Forms does not answer, they go out through WordPress as always, and the submission says why.
* Settings shows the account's status, this month's notifications, a switch to stop using it, its recipients (add more, each confirmed by email) and a button to disconnect.
* Automatic replies to visitors always go out through WordPress.

= 0.1.6 =
* Only administrators can create or edit forms (recipients, redirects and connections). Editors still pick a form in the block.
* Automatic deletion now also covers submissions of forms in the trash or deleted, with the default period.
* A submission with errors no longer counts towards the per-IP limit.
* A submission that looks like spam in the page (honeypot filled, sent too fast) no longer counts as a Kubo Analytics conversion nor fires `kubo-forms:sent`.
* On a cached page, the form asks for a fresh token when someone starts filling it in, so the minimum time counts from then.
* Delivery errors are shown in the site's language.
* `kubo_forms_loaded` fires on `plugins_loaded`, so themes and later plugins can hook it.
* Deactivating stops the Kubo CRM queue; uninstalling removes the plugin's capabilities.

= 0.1.5 =
* Kubo CRM: paste your connection key in Settings and each valid submission becomes a lead, with a queue that retries if Kubo CRM does not answer. Each form can stay out. Spam, files and the newsletter checkbox are not sent.
* Kubo Analytics: if its tracker is on the page, each accepted submission counts as the conversion "kubo_forms_submit". It can be turned off.

= 0.1.4 =
* File upload field: documents, images or spreadsheets, checked by their content (not by their name), with a maximum size. Files are saved with a random name in a protected folder, can only be downloaded from the admin, and are deleted with their submission. Never attached to the automatic reply.
* The Job application template asks for a CV.
* The notification email links to the submission in WordPress ({entry_url}).

= 0.1.3 =
* Conditional logic: show a field only when the answers above it say so (is, is not, contains, does not contain, filled in, empty; all or any). A hidden field is not sent and not required, with or without JavaScript.

= 0.1.2 =
* Emails with the form's values: the subject and text of the notification can use each field ({name}, {email}…) and {all_fields}.
* Optional automatic reply to whoever writes, to the address in the form's email field (never to spam, and at most three an hour to the same address).
* After sending: a message, a page of your site (a thank-you page) or another address, with or without JavaScript.

= 0.1.1 =
* The plugin's screens (Forms, Submissions and Settings) share a header with tabs, the submissions screen shows the figures of the last 30 days, and Settings is laid out in cards.
* "More from Kubo": Kubo CRM, Kubo Mail and Kubo Analytics, only on the plugin's own screens.
* Sending without reloading the page, the newsletter checkbox (with Kubo Mail if the site uses it), the basic data protection information block, and personal data export and erasure.

= 0.1.0 =
* First development version: the Forms post type, field blocks, the "Kubo Form" block and the [kubo_form] shortcode.
